<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Structure;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Rules\ExpressionCheck;

/**
 * @phpstan-import-type ExpressionRow from FileFacts
 */
#[Rule(
    label: 'Methods per class:',
    advice: 'Review the public scenario and unrelated responsibilities. A cohesive concern may stay on the owner as a trait; a new object needs a distinct purpose.',
    default: 40,
)]
final class MaxMethodsPerClass extends ExpressionCheck
{
    /**
     * Set the maximum accepted value; non-positive limits preserve the disabled policy.
     *
     * @param int $limit Maximum accepted value of this metric.
     */
    public function __construct(private readonly int $limit) {}

    /**
     * Return the stable identifier used in diagnostics.
     */
    #[\Override]
    public function id(): string
    {
        return 'max_methods_per_class';
    }

    /**
     * Keep the measured field and comparison visible next to this rule's constructor.
     */
    #[\Override]
    protected function expression(): string
    {
        return sprintf('class where methods > %d', $this->limit);
    }

    /**
     * Non-positive metric limits disable this threshold check.
     */
    #[\Override]
    protected function isEnabled(): bool
    {
        return $this->limit > 0;
    }

    /**
     * Abstract requirements count as declarations even though they have no callable body.
     *
     * @return iterable<ExpressionRow>
     */
    #[\Override]
    protected function rows(FileFacts $file): iterable
    {
        foreach ($file->metrics['classes'] as $name => $class) {
            yield [
                'name'    => $name,
                'line'    => $class['line'],
                'methods' => $class['methods'] + count($class['abstract_method_names'] ?? []),
            ];
        }
    }

    /**
     * Report a declared method count exceeding the configured limit at its source location.
     */
    #[\Override]
    protected function violation(FileFacts $file, array $row): Violation
    {
        return $this->metricViolation($file, $row, 'methods', $this->limit);
    }
}
