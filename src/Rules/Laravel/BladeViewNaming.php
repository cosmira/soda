<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Laravel;

use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Contracts\PathCheck;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;

/** Match Laravel view names to their Blade files and directories. */
#[Rule(
    label: 'Blade view naming:',
    advice: 'Use kebab-case for the Blade filename and each view directory, then update the view references.',
)]
final class BladeViewNaming extends Check implements PathCheck
{
    /**
     * Identify the Blade naming convention in quality reports.
     */
    public function id(): string
    {
        return 'blade_view_naming';
    }

    /**
     * Package overrides retain their original names, and Livewire may prefix a name with ⚡.
     *
     * @return iterable<Violation>
     */
    public function checkPath(string $path): iterable
    {
        $normalized = str_replace('\\', '/', $path);
        if (preg_match('~(?:\A|/)resources/views/(?!vendor/)(.*)\.blade\.php\z~s', $normalized, $matches) !== 1) {
            return [];
        }

        if (preg_match('~\A(?:⚡?[a-z0-9]+(?:-[a-z0-9]+)*/)*⚡?[a-z0-9]+(?:-[a-z0-9]+)*\z~u', $matches[1]) === 1) {
            return [];
        }

        return [new Violation(
            rule: $this->id(), file: $path, value: 1, threshold: 0, line: 1,
            message: 'Blade view names and directories should use kebab-case.',
        )];
    }
}
