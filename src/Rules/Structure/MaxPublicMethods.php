<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Structure;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Rules\ExpressionCheck;

#[Rule(
    label: 'Public methods:',
    advice: 'Review which operations callers need. Supporting behavior can remain private on its owner; preserve useful fluent operations and framework contracts.',
    default: 20,
)]
final class MaxPublicMethods extends ExpressionCheck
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
        return 'max_public_methods';
    }

    /**
     * Keep the measured field and comparison visible next to this rule's constructor.
     */
    #[\Override]
    protected function expression(): string
    {
        return sprintf('class where public_methods > %d', $this->limit);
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
     * Report a public method count exceeding the configured limit at its source location.
     */
    #[\Override]
    protected function violation(FileFacts $file, array $row): Violation
    {
        $message = null;
        $names = $row['public_method_names'] ?? null;
        if ($names !== null) {
            $local = count($names);
            $total = $row['public_methods'] ?? throw new \LogicException('Missing public method count.');
            $message = sprintf('%d public methods (max %d). Declared here: %d. Added by parents and traits: %d.', $total, $this->limit, $local, $total - $local);
        }

        return $this->metricViolation($file, $row, 'public_methods', $this->limit, $message);
    }
}
