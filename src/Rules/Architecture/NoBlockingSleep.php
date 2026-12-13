<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;

#[Rule(
    label: 'Blocking sleeps:',
    advice: 'Inject time and retry coordination rather than blocking inside application behavior.',
)]
final class NoBlockingSleep extends Check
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
            ['sleep', 'usleep', 'time_nanosleep', 'time_sleep_until'],
            'Blocking sleep hides timing coordination. Inject a scheduler, clock, retry policy, or backoff port.',
        );
    }

    /**
     * Return the stable identifier used in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_blocking_sleep';
    }
}
