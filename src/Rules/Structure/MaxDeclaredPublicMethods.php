<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Structure;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;

#[Rule(
    label: 'Declared public methods:',
    advice: 'Review which methods callers need and keep implementation details private.',
    default: 20,
)]
final class MaxDeclaredPublicMethods extends Check
{
    /**
     * Set the public method limit for each class or trait.
     *
     * @param int $limit Maximum number of declarations. A non-positive value disables the check.
     */
    public function __construct(private readonly int $limit) {}

    /**
     * Return the stable identifier used in diagnostics.
     */
    #[\Override]
    public function id(): string
    {
        return 'max_declared_public_methods';
    }

    /**
     * File facts contain declarations before Soda resolves inheritance and trait imports.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        if ($this->limit <= 0) {
            return;
        }

        foreach ($file->metrics['classes'] as $name => $class) {
            $count = $class['public_methods'];
            if ($count > $this->limit) {
                yield new Violation($this->id(), $file->path, $count, $this->limit, class: $name, line: $class['line']);
            }
        }
    }
}
