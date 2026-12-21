<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Structure;

use Cosmira\Soda\Analysis\Composition\ComposedClassMetrics;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;

/**
 * Limits class composition without rewarding movement into traits.
 */
#[Rule(
    label: 'Methods including traits:',
    advice: 'Keep the complete owning class within its method limit; trait extraction does not reduce this measurement.',
    severity: 'error',
    default: 40,
)]
final class MaxEffectiveMethodsPerClass extends Check
{
    /**
     * Set a positive limit for the composed class.
     *
     * @param int $limit Maximum accepted value of this metric.
     */
    public function __construct(private readonly int $limit = 40)
    {
        throw_if($limit < 1, \InvalidArgumentException::class, 'The effective class limit must be positive.');
    }

    /**
     * Evaluate the complete source set after all files have been collected.
     */
    public function checkProject(ProjectFacts $project): iterable
    {
        foreach ((new ComposedClassMetrics)->collect($project) as $class) {
            if ($class['methods'] <= $this->limit) {
                continue;
            }

            yield new Violation(
                rule: $this->id(), file: $class['file'],
                value: $class['methods'], threshold: $this->limit, class: $class['name'], line: $class['line'],
                message: $project->shouldMeasureBodyOnly($class['file'])
                    ? $class['methods'].' methods declared in the class body.'
                    : 'Effective methods including traits: '.$class['methods'].'. Keep the whole owning class within its limit.',
            );
        }
    }

    /**
     * Return the stable rule identifier.
     */
    public function id(): string
    {
        return 'max_effective_methods_per_class';
    }

    /**
     * Trait relationships and source sizes are structural facts.
     */
    public function requiredAnalyses(): array
    {
        return ['structure'];
    }
}
