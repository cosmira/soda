<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;

#[Rule(
    label: 'Symbol-table mutation:',
    advice: 'Map named input fields explicitly instead of manufacturing local variables.',
)]
final class NoSymbolTableMutation extends Check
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
            ['extract'],
            'Symbol-table mutation hides data flow. Read named fields or map input into a typed object explicitly.',
        );
    }

    /**
     * Return the stable identifier used in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_symbol_table_mutation';
    }
}
