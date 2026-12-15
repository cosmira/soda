<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Rules\ExpressionCheck;

#[Rule(
    label: 'Control structure nesting:',
    advice: 'Return early for exceptional paths and extract the nested happy-path behavior into a named method.',
    severity: 'error',
    default: 3,
)]
final class MaxControlNesting extends ExpressionCheck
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
        return 'max_control_nesting';
    }

    /**
     * Keep the measured field and comparison visible next to this rule's constructor.
     */
    #[\Override]
    protected function expression(): string
    {
        return sprintf('method where nesting > %d', $this->limit);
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
     * Report a control-flow nesting depth exceeding the configured limit at its source location.
     *
     * @param array<string, mixed> $row
     */
    #[\Override]
    protected function violation(FileFacts $file, array $row): Violation
    {
        $owner = strstr((string) $row['name'], '::', true);

        return new Violation(
            rule: $this->id(),
            file: $file->path,
            value: (int) $row['nesting'],
            threshold: $this->limit,
            method: $row['name'],
            class: $owner === false ? null : $owner,
            line: $row['nesting_line'] ?? null,
        );
    }
}
