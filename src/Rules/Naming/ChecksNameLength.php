<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Naming;

use Cosmira\Soda\Reporting\Violation;

/**
 * Apply each naming rule's inclusive byte limits and report the bound it crossed.
 */
trait ChecksNameLength
{
    /**
     * Superglobal names excluded from the length measurement.
     */
    private const SUPERGLOBALS = [
        'GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE',
        '_SESSION', '_REQUEST', '_ENV',
    ];

    /**
     * Compare the declared name directly with its inclusive bounds.
     *
     * @return iterable<Violation>
     */
    private function violationsForName(string $file, string $name, int $line): iterable
    {
        $isBuiltinName = $name === 'this' || in_array($name, self::SUPERGLOBALS, true);
        if ($isBuiltinName) {
            return;
        }

        $length = strlen($name);
        $withinBounds = $length >= $this->min && $length <= $this->max;
        if ($withinBounds) {
            return;
        }

        yield new Violation(
            rule: $this->id(),
            file: $file,
            value: $length,
            threshold: $length < $this->min ? $this->min : $this->max,
            line: $line,
            message: sprintf('Name "%s" has length %d.', $name, $length),
        );
    }
}
