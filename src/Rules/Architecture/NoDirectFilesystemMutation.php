<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;

#[Rule(
    label: 'Direct filesystem mutation:',
    advice: 'Move writes, deletes, moves, and provisioning behind an injected storage port.',
)]
final class NoDirectFilesystemMutation extends Check
{
    use ReportsFunctionCalls;

    /**
     * Report each matching PHP construct at its original source position.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        return $this->reportCalls(
            $file,
            ['file_put_contents', 'unlink', 'rename', 'mkdir'],
            'Direct filesystem mutation hides infrastructure effects. Inject an explicit storage boundary.',
        );
    }

    /**
     * Return the stable identifier used in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_direct_filesystem_mutation';
    }
}
