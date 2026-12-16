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
     * Attribute the finding to the rule that selected the name.
     */
    abstract private function id(): string;

    /**
     * Compare the declared name directly with its inclusive bounds.
     *
     * @return iterable<Violation>
     */
    private function violationsForName(string $file, string $name, int $line, int $min, int $max): iterable
    {
        $length = strlen($name);
        $withinBounds = $length >= $min && $length <= $max;
        if ($withinBounds) {
            return;
        }

        yield new Violation(
            rule: $this->id(),
            file: $file,
            value: $length,
            threshold: $length < $min ? $min : $max,
            line: $line,
            message: sprintf('Name "%s" has length %d.', $name, $length),
        );
    }
}
