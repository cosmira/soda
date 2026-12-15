<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Structure;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Rules\ExpressionCheck;

#[Rule(
    label: 'Method length:',
    advice: 'Name a distinct step with a private method when it clarifies the scenario; keep the operation with its owner.',
    severity: 'error',
    default: 100,
)]
final class MaxMethodLength extends ExpressionCheck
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
        return 'max_method_length';
    }

    /**
     * Keep the measured field and comparison visible next to this rule's constructor.
     */
    #[\Override]
    protected function expression(): string
    {
        return sprintf('method where loc > %d', $this->limit);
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
     * Report a method source length exceeding the configured limit at its source location.
     *
     * @param array{line?: int, ...<string, mixed>} $row
     */
    #[\Override]
    protected function violation(FileFacts $file, array $row): Violation
    {
        $owner = strstr((string) $row['name'], '::', true);

        return new Violation(
            rule: $this->id(),
            file: $file->path,
            value: (int) $row['loc'],
            threshold: $this->limit,
            method: $row['name'],
            class: $owner === false ? null : $owner,
            line: $row['line'] ?? null,
        );
    }
}
