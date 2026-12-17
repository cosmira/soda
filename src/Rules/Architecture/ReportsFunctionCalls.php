<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\ClassFactsExtractor;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;

/**
 * Report direct calls at their source location without treating callable references as effects.
 */
trait ReportsFunctionCalls
{
    /**
     * Attribute each call to the rule that selected the function.
     */
    abstract private function id(): string;

    /**
     * Match resolved function names case-insensitively, including imported aliases.
     *
     * @param list<string> $functions
     *
     * @return iterable<Violation>
     */
    private function reportCalls(FileFacts $file, array $functions, string $message): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, FuncCall::class) as $call) {
            if (! CallableIdentity::isInvocation($call) || ! $call->name instanceof Name) {
                continue;
            }

            if (! in_array(ClassFactsExtractor::resolvedName($call->name)->toLowerString(), $functions, true)) {
                continue;
            }

            yield new Violation(
                rule: $this->id(),
                file: $file->path,
                value: 1,
                threshold: 0,
                line: $call->getStartLine(),
                message: $message,
            );
        }
    }
}
