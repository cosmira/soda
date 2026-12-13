<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;

#[Rule(
    label: 'Runtime type aliases:',
    advice: 'Migrate callers explicitly or introduce a visible adapter type.',
)]
final class NoRuntimeTypeAliases extends Check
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
            ['class_alias'],
            'Runtime type aliases hide the real contract. Migrate callers or declare an explicit adapter.',
        );
    }

    /**
     * Return the stable identifier used in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_runtime_type_aliases';
    }
}
