<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Design;

use Cosmira\Soda\Analysis\Design\ConfigurationEvidence;
use Cosmira\Soda\Analysis\Design\DesignEvidence;
use Cosmira\Soda\Analysis\Design\OwnerStateEvidence;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use InvalidArgumentException;

/**
 * Finds repeated fresh-object setup and suggests a scenario-oriented fluent API.
 *
 * @phpstan-import-type Sequence from ConfigurationEvidence
 * @phpstan-import-type SetupCall from ConfigurationEvidence
 * @phpstan-import-type OwnerMethod from OwnerStateEvidence
 * @phpstan-import-type OwnerType from OwnerStateEvidence
 *
 * @phpstan-type Scenario array{name: string, file: string, line: int, owner: string, steps: list<string>, returnsObject: bool}
 */
#[Rule(
    label: 'Repeated object configuration:',
    advice: 'Consider a fluent object or named construction for repeated setup; keep execution and evaluation order explicit.',
)]
final class RepeatedConfigurationSequence extends Check
{
    /**
     * Require repeated scenarios with several proved state-only configuration steps.
     */
    public function __construct(
        /**
         * Minimum consumers repeating a setup scenario.
         */
        private readonly int $minOccurrences = 3,
        /**
         * Minimum state-only setup calls before execution.
         */
        private readonly int $minConfigurationCalls = 2,
    ) {
        throw_if($minOccurrences < 2 || $minConfigurationCalls < 2, InvalidArgumentException::class, 'Both thresholds must be at least 2.');
    }

    /**
     * Identify the optional fluent API review signal.
     */
    public function id(): string
    {
        return 'repeated_configuration_sequence';
    }

    /**
     * Request fresh-object setup sequences and declared method bodies.
     */
    public function requiredAnalyses(): array
    {
        return ['ownerDesign'];
    }

    /**
     * Group complete setup scenarios ending in execution or returning the configured object.
     */
    public function checkProject(ProjectFacts $project): iterable
    {
        foreach ($this->scenariosBySequence($project) as $scenarios) {
            if (count($scenarios) < $this->minOccurrences) {
                continue;
            }

            yield $this->violation($scenarios);
        }
    }

    /**
     * Keep the first occurrence in each callable, in project order.
     *
     * @return array<string, non-empty-list<Scenario>>
     */
    private function scenariosBySequence(ProjectFacts $project): array
    {
        $types = DesignEvidence::types($project->files);
        $groups = [];
        foreach ($project->files as $file => $metrics) {
            $seen = [];
            $design = $metrics['ownerDesign'] ?? [];
            foreach ($design['sequences'] ?? [] as $sequence) {
                $type = $types[$sequence['type']] ?? null;
                if ($type === null) {
                    continue;
                }

                $steps = $this->steps($type, $sequence);
                if ($steps === null) {
                    continue;
                }

                $key = $sequence['type'].':'.implode(':', $steps);
                $identity = $key."\0".$sequence['name'];
                if (! array_key_exists($identity, $seen)) {
                    $seen[$identity] = true;
                    $groups[$key][] = [
                        'name'  => $sequence['name'], 'file' => $file, 'line' => $sequence['line'],
                        'owner' => $type['name'], 'steps' => $steps, 'returnsObject' => $sequence['returnsObject'],
                    ];
                }
            }
        }

        return $groups;
    }

    /**
     * Include the execution boundary and all participating consumers in one finding.
     *
     * @param non-empty-list<Scenario> $rows
     */
    private function violation(array $rows): Violation
    {
        $first = $rows[0];

        return new Violation(
            rule: $this->id(), file: $first['file'], value: count($rows), threshold: $this->minOccurrences - 1,
            line: $first['line'],
            message: 'Fresh '.$first['owner'].' setup repeats '.implode(' -> ', $first['steps']).' in '.count($rows).' consumers: '.DesignEvidence::locations($rows).'.'
                    .' Consider a fluent object or named construction that expresses this scenario.'
                    .($first['returnsObject'] ? ' Keep construction on the owner instead of multiplying setup-only factory classes.' : '')
                    .' Preserve argument evaluation order and make the execution boundary explicit.',
        );
    }

    /**
     * Require state-only setup ending in a known operation or the configured object itself.
     *
     * @param OwnerType $type
     * @param Sequence  $sequence
     *
     * @return list<string>|null
     */
    private function steps(array $type, array $sequence): ?array
    {
        $calls = $sequence['calls'];
        $execution = $sequence['returnsObject'] ? null : array_pop($calls);
        if (! $type['eligible'] || count($calls) < $this->minConfigurationCalls) {
            return null;
        }

        $steps = [];
        foreach ($calls as $call) {
            $method = $this->calledMethod($type, $call);
            if ($method === null || ! $method['configuration'] || $method['unknown']) {
                return null;
            }

            $steps[] = $method['name'].'()';
        }

        $last = $this->executionStep($type, $execution);

        return $last === null ? null : [...$steps, $last];
    }

    /**
     * A returned receiver completes construction. A getter or another setter does not.
     *
     * @param OwnerType      $type
     * @param SetupCall|null $execution
     */
    private function executionStep(array $type, ?array $execution): ?string
    {
        if ($execution === null) {
            return 'return object';
        }

        $method = $this->calledMethod($type, $execution);
        if ($method === null || $method['configuration'] || $method['getter'] !== null) {
            return null;
        }

        return $method['name'].'()';
    }

    /**
     * Both setup and execution require a public instance method with matching arity.
     *
     * @param OwnerType $type
     * @param SetupCall $call
     *
     * @return OwnerMethod|null
     */
    private function calledMethod(array $type, array $call): ?array
    {
        $methods = $type['methods'];
        $method = $methods[$call['method']] ?? null;
        if ($method === null || ! $method['public'] || $method['static']) {
            return null;
        }

        return $call['arguments'] === $method['parameterCount'] ? $method : null;
    }
}
