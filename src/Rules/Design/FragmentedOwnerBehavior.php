<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Design;

use Cosmira\Soda\Analysis\Design\DesignEvidence;
use Cosmira\Soda\Analysis\Design\OwnerStateEvidence;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use InvalidArgumentException;

/**
 * Finds used stateless operation classes interpreting or changing the same local owner.
 *
 * @phpstan-import-type OwnerType from OwnerStateEvidence
 * @phpstan-import-type OwnerMethod from OwnerStateEvidence
 * @phpstan-import-type Accesses from OwnerStateEvidence
 *
 * @phpstan-type LocatedOwner OwnerType&array{file: string, ...}
 * @phpstan-type Operation array{name: string, file: string, line: int}
 */
#[Rule(
    label: 'Fragmented owner behavior:',
    advice: 'Keep operations with the owner of their state; a concern can organize related behavior without new operation classes.',
)]
final class FragmentedOwnerBehavior extends Check
{
    /**
     * Require multiple independently declared operation classes before suggesting consolidation.
     */
    public function __construct(
        /**
         * Minimum used operation classes over one owner.
         */
        private readonly int $minClasses = 3,
    ) {
        throw_if($minClasses < 2, InvalidArgumentException::class, 'minClasses must be at least 2.');
    }

    /**
     * Identify the optional fragmented owner behavior check.
     */
    public function id(): string
    {
        return 'fragmented_owner_behavior';
    }

    /**
     * Request local operation contracts and actual invocation evidence.
     */
    public function requiredAnalyses(): array
    {
        return ['ownerDesign'];
    }

    /**
     * Suggest owner methods for substantive operations rather than transparent forwarding.
     */
    public function checkProject(ProjectFacts $project): iterable
    {
        $types = DesignEvidence::types($project->files);
        $used = [];
        foreach ($project->files as $metrics) {
            $design = $metrics['ownerDesign'] ?? [];
            foreach ($design['invocations'] ?? [] as $call) {
                $used[$call['type'].':'.$call['method'].':'.$call['owner']] = true;
            }
        }

        $groups = [];
        foreach ($types as $type) {
            $operations = $this->operations($type, $types, $used);
            foreach ($operations as $owner => $rows) {
                $classes = $groups[$owner] ?? [];
                $classes[$type['name']] = $rows;
                $groups[$owner] = $classes;
            }
        }

        foreach ($groups as $owner => $classes) {
            if (count($classes) < $this->minClasses) {
                continue;
            }

            $rows = array_merge(...array_values($classes));
            $origin = $rows[0];
            yield new Violation(
                rule: $this->id(), file: $origin['file'], value: count($classes), threshold: $this->minClasses - 1,
                line: $origin['line'],
                message: 'Used stateless operations over '.$owner.' are spread across '.count($classes).' classes: '.DesignEvidence::locations($rows).'.'
                        .' Consider methods on '.$owner.' and a concern (trait) to organize the behavior. Keep separate policies when they have an independent contract or context.',
            );
        }
    }

    /**
     * Exclude classes with state, composition, additional context, or unknown member accesses.
     *
     * @param LocatedOwner                $type
     * @param array<string, LocatedOwner> $types
     * @param array<string, true>         $used
     *
     * @return array<string, non-empty-list<Operation>>
     */
    private function operations(array $type, array $types, array $used): array
    {
        if (! $type['eligible'] || ! $type['constructorEmpty'] || $type['properties'] !== [] || $type['methods'] === []) {
            return [];
        }

        $rows = [];
        foreach ($type['methods'] as $method) {
            $owner = $this->operationOwner($method, $types);
            if ($owner === null) {
                return [];
            }

            $callIdentity = strtolower($type['name'].':'.$method['name'].':'.$owner);
            if (! array_key_exists($callIdentity, $used)) {
                continue;
            }

            $operations = $rows[$owner] ?? [];
            $operations[] = ['name' => $type['name'].'::'.$method['name'].'()', 'file' => $type['file'], 'line' => $method['line']];
            $rows[$owner] = $operations;
        }

        return $rows;
    }

    /**
     * Group by the declared owner name only when all accesses target its public members.
     *
     * @param OwnerMethod                 $method
     * @param array<string, LocatedOwner> $types
     */
    private function operationOwner(array $method, array $types): ?string
    {
        $parameters = $method['params'];
        $parameter = array_key_first($parameters);
        $foreign = $method['foreign'];
        if ($parameter === null || $method['parameterCount'] !== 1 || count($foreign) !== 1) {
            return null;
        }

        $owner = $parameters[$parameter];
        $model = $types[$owner] ?? null;
        $accesses = $foreign[$parameter] ?? null;
        if ($model === null || ! $model['eligible'] || $accesses === null || ! $this->hasKnownAccesses($model, $accesses)) {
            return null;
        }

        return $this->isOwnerOperation($method) ? $model['name'] : null;
    }

    /**
     * Transparent forwarding and local delegation do not establish owner behavior.
     *
     * @param OwnerMethod $method
     */
    private function isOwnerOperation(array $method): bool
    {
        $publicInstance = $method['public'] && ! $method['static'] && ! $method['unknown'];
        $substantive = $method['meaningful'] || $method['foreignWrites'];

        return $publicInstance && $substantive && $method['calls'] === [];
    }

    /**
     * Confirm the target members exist and are public on the known owner.
     *
     * @param OwnerType $model
     * @param Accesses  $accesses
     */
    private function hasKnownAccesses(array $model, array $accesses): bool
    {
        foreach ($accesses as [$kind, $name]) {
            $properties = $model['properties'];
            $methods = $model['methods'];
            $member = $methods[strtolower($name)] ?? [];
            $known = $kind === 'property' ? ($properties[$name] ?? false) : ($member['public'] ?? false);
            if (! $known) {
                return false;
            }
        }

        return true;
    }
}
