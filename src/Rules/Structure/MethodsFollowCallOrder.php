<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Structure;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;

#[Rule(
    label: 'Methods out of call order:',
    advice: 'Review the declaration order of private helpers used exclusively by one direct local sequence. Preserve public API grouping, shared helpers and extension points.',
)]
final class MethodsFollowCallOrder extends Check
{
    /**
     * Identify this rule in reports.
     */
    public function id(): string
    {
        return 'methods_follow_call_order';
    }

    /**
     * Check declaration order using the parsed file.
     *
     * @return iterable<Violation>
     */
    public function checkFile(FileFacts $file): iterable
    {
        $scanner = new MethodOrderNodeScanner();
        foreach ($scanner->scan($file) as $class) {
            yield from $this->violationsForClass($file->path, $class);
        }
    }

    /**
     * Collect declaration-order diagnostics for all callers in one class.
     *
     * @return list<Violation>
     */
    private function violationsForClass(string $file, MethodOrderClassAnalysis $class): array
    {
        $violations = [];
        $byName = $class->methodsByName();
        foreach ($class->methods as $caller) {
            $previous = null;
            foreach ($caller->calls as $call) {
                $current = $byName[$call] ?? throw new \LogicException("Unknown helper {$call} in {$class->name}.");
                if ($previous !== null && $class->isOutOfOrder($previous->normalizedName, $call)) {
                    $violations[] = $this->violation($file, $class, $caller, $previous, $current);
                }

                $previous = $current;
            }
        }

        return $violations;
    }

    /**
     * Construct a diagnostic with the applicable limits and source context.
     */
    private function violation(
        string $file,
        MethodOrderClassAnalysis $class,
        MethodOrderMethod $caller,
        MethodOrderMethod $current,
        MethodOrderMethod $previous,
    ): Violation {
        return new Violation(rule: $this->id(), file: $file, value: $current->line, threshold: $previous->line, method: $current->name, class: $class->name, line: $current->line, message: sprintf(
            'Consider declaring private helper %s() before %s(): their sole direct caller %s() uses that order',
            $current->name,
            $previous->name,
            $caller->name,
        ));
    }
}
