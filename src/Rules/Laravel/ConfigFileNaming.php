<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Laravel;

use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Contracts\PathCheck;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;

/** Keep configuration filenames consistent with their config entry names. */
#[Rule(
    label: 'Config file naming:',
    advice: 'Use a snake_case configuration filename and update references to that configuration entry.',
)]
final class ConfigFileNaming extends Check implements PathCheck
{
    /**
     * Identify the config filename convention in quality reports.
     */
    public function id(): string
    {
        return 'config_file_naming';
    }

    /**
     * Check PHP files immediately inside a config directory.
     *
     * @return iterable<Violation>
     */
    public function checkPath(string $path): iterable
    {
        $normalized = str_replace('\\', '/', $path);
        if (preg_match('~(?:\A|/)config/([^/]*)\.php\z~', $normalized, $matches) !== 1) {
            return [];
        }

        if (preg_match('~\A[a-z0-9]+(?:_[a-z0-9]+)*\z~', $matches[1]) === 1) {
            return [];
        }

        return [new Violation(
            rule: $this->id(), file: $path, value: 1, threshold: 0, line: 1,
            message: 'Configuration filenames should use snake_case.',
        )];
    }
}
