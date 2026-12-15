<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Rules\ExpressionCheck;

#[Rule(
    label: 'Return statements:',
    advice: 'This counts all returns, including guards. Review the whole scenario alongside nesting; do not add intermediary classes solely to move exits elsewhere.',
    default: 4,
)]
final class MaxReturnStatements extends ExpressionCheck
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
        return 'max_return_statements';
    }

    /**
     * Keep the measured field and comparison visible next to this rule's constructor.
     */
    #[\Override]
    protected function expression(): string
    {
        return sprintf('method where returns > %d', $this->limit);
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
     * Report a return statement count exceeding the configured limit at its source location.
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
            value: (int) $row['returns'],
            threshold: $this->limit,
            method: $row['name'],
            class: $owner === false ? null : $owner,
            line: $row['line'] ?? null,
        );
    }
}
