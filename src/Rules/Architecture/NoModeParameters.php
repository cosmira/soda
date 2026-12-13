<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\Control\ParameterControlAnalysis;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node;
use PhpParser\NodeFinder;

/**
 * Rejects input selectors that dispatch multiple distinct operations.
 */
#[Rule(
    label: 'Mode parameters:',
    advice: 'Name the actions callers choose. Keep data-driven dispatch together.',
    severity: 'error',
)]
final class NoModeParameters extends Check
{
    /**
     * Report one finding per parameter and include every observed dispatch location.
     */
    public function checkFile(FileFacts $file): iterable
    {
        $callables = (new NodeFinder)->find($file->nodes, fn (Node $node): bool => $node instanceof Node\FunctionLike);
        foreach ($callables as $callable) {
            if (! $callable instanceof Node\FunctionLike) {
                continue;
            }

            foreach ((new ParameterControlAnalysis)->analyze($callable)['modes'] as $parameter => $lines) {
                yield new Violation(
                    rule: $this->id(), file: $file->path, value: 1, threshold: 0,
                    line: min($lines),
                    message: sprintf(
                        'Parameter $%s selects distinct operations at lines %s. Check the call sites. '
                        .'Give callers separate names for different actions. Keep a single entry point when input data determines the implementation.',
                        $parameter,
                        implode(', ', array_unique($lines)),
                    ),
                );
            }
        }
    }

    /**
     * Return the stable rule identifier.
     */
    public function id(): string
    {
        return 'no_mode_parameters';
    }
}
