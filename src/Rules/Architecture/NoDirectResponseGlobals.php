<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;

#[Rule(
    label: 'Direct response globals:',
    advice: 'Return an explicit response and isolate headers, cookies, and sessions in adapters.',
)]
final class NoDirectResponseGlobals extends Check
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
            ['header', 'setcookie', 'setrawcookie', 'session_start'],
            'Direct response and session globals hide output effects. Return an explicit response or use a boundary adapter.',
        );
    }

    /**
     * Return the stable identifier used in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_direct_response_globals';
    }
}
