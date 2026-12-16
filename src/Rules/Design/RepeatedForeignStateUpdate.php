<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Design;

use Cosmira\Soda\Analysis\Design\DesignEvidence;
use Cosmira\Soda\Analysis\Design\ForeignUpdateEvidence;
use Cosmira\Soda\Analysis\Design\OwnerStateEvidence;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use InvalidArgumentException;

/**
 * Finds copied arithmetic updates of one owner's numeric state in independent consumers.
 *
 * @phpstan-import-type OwnerType from OwnerStateEvidence
 * @phpstan-import-type OwnerMethod from OwnerStateEvidence
 * @phpstan-import-type Update from ForeignUpdateEvidence
 */
#[Rule(
    label: 'Repeated foreign state updates:',
    advice: 'Give repeated arithmetic over owner state a named owner operation; preserve deliberate record APIs and do not infer atomicity.',
)]
final class RepeatedForeignStateUpdate extends Check
{
    /**
     * Require independent consumers before suggesting a named owner operation.
     */
    public function __construct(
        /**
         * Minimum consumers repeating the same state update.
         */
        private readonly int $minConsumers = 3,
    ) {
        throw_if($minConsumers < 2, InvalidArgumentException::class, 'minConsumers must be at least 2.');
    }

    /**
     * Identify the optional external-update review signal.
     */
    public function id(): string
    {
        return 'repeated_foreign_state_update';
    }

    /**
     * Reuse scalar owner declarations and arithmetic call-site evidence.
     */
    public function requiredAnalyses(): array
    {
        return ['ownerDesign'];
    }

    /**
     * Resolve getter/setter field identity before grouping distinct consumers.
     */
    public function checkProject(ProjectFacts $project): iterable
    {
        foreach ($this->updatesByField($project) as $consumers) {
            if (count($consumers) < $this->minConsumers) {
                continue;
            }

            $first = $consumers[0];
            yield new Violation(
                rule: $this->id(), file: $first['file'], value: count($consumers), threshold: $this->minConsumers - 1,
                line: $first['line'],
                message: 'The same arithmetic update of '.$first['owner'].'::$'.$first['field'].' is computed outside its owner in '.count($consumers)
                    .' consumers: '.DesignEvidence::locations($consumers).'. Expression: '.$first['expression'].'.'
                    .' If these express one domain operation, introduce a named method on '.$first['owner'].' (for example, debit($amount) for a balance subtraction).'
                    .' A concern can organize related owner behavior. Transport records and generic numeric structures may intentionally expose this API; review the contract. No atomicity is inferred.',
            );
        }
    }

    /**
     * Keep the first occurrence in each callable, in project order.
     *
     * @return array<string, non-empty-list<array{name: string, file: string, line: int, owner: string, field: string, expression: string}>>
     */
    private function updatesByField(ProjectFacts $project): array
    {
        $types = DesignEvidence::types($project->files);
        $groups = [];
        foreach ($project->files as $file => $metrics) {
            $seen = [];
            $design = $metrics['ownerDesign'] ?? [];
            foreach ($design['updates'] ?? [] as $update) {
                $owner = $types[$update['type']] ?? null;
                if ($owner === null) {
                    continue;
                }

                $field = $this->updatedField($owner, $update);
                if ($field === null) {
                    continue;
                }

                $key = $update['type'].':'.$field.':'.$update['key'];
                $identity = $key."\0".$update['name'];
                if (! array_key_exists($identity, $seen)) {
                    $seen[$identity] = true;
                    $groups[$key][] = [
                        'name'  => $update['name'], 'file' => $file, 'line' => $update['line'],
                        'owner' => $owner['name'], 'field' => $field, 'expression' => $update['expression'],
                    ];
                }
            }
        }

        return $groups;
    }

    /**
     * Prove that all reads and the sole write target one mutable numeric field.
     *
     * @param OwnerType $owner
     * @param Update    $update
     */
    private function updatedField(array $owner, array $update): ?string
    {
        $methods = $owner['methods'];
        $setter = $methods[$update['setter']] ?? null;
        $contract = $setter['setter'] ?? null;
        if (! $owner['eligible'] || $setter === null || $contract === null) {
            return null;
        }

        $argumentMatches = $update['argument'] === null || $update['argument'] === $contract['parameter'];
        $final = $owner['final'] || $setter['final'];
        if (! $argumentMatches || ! $final) {
            return null;
        }

        $field = $contract['field'];
        foreach ($update['getters'] as $name) {
            if (! $this->isMatchingUpdateGetter($methods[$name] ?? null, $field, $owner['final'])) {
                return null;
            }
        }

        return $field;
    }

    /**
     * Resolve the getter to the written field and exclude possible runtime overrides.
     *
     * @param OwnerMethod|null $getter
     */
    private function isMatchingUpdateGetter(?array $getter, string $field, bool $finalOwner): bool
    {
        return $getter !== null && $getter['numericGetter'] && $getter['getter'] === $field
            && ($finalOwner || $getter['final']);
    }
}
