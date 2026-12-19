<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\PrettyPrinter\Standard;

/**
 * Reports consecutive guard clauses that exit with the same statement.
 */
#[Rule(
    label: 'Split identical guards:',
    advice: 'Combine consecutive guards with || while preserving condition evaluation order; exits are compared by printed expression.',
)]
final class PreferCombinedGuards extends Check
{
    use ControlExits;

    /**
     * Return the stable rule identifier.
     */
    #[\Override]
    public function id(): string
    {
        return 'prefer_combined_guards';
    }

    /**
     * Inspect callable bodies and their nested control structures.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        foreach (self::callableBodies($file->nodes) as $body) {
            yield from $this->combinablePairs($body, $file);
        }
    }

    /**
     * Report each pair of adjacent guards with an identical single exit.
     *
     * @param Stmt[] $statements
     *
     * @return iterable<Violation>
     */
    private function combinablePairs(array $statements, FileFacts $facts): iterable
    {
        $printer = new Standard;
        $previous = null;
        $previousLine = null;
        foreach ($statements as $statement) {
            $current = $this->exitKey($statement, $printer);
            $line = $statement->getStartLine();
            if ($current !== null && $current === $previous) {
                yield new Violation(
                    rule: $this->id(),
                    file: $facts->path,
                    value: 1,
                    threshold: 0,
                    line: $line,
                    message: sprintf(
                        'Combine the consecutive guards at lines %d and %d with ||; condition evaluation order is preserved.',
                        $previousLine,
                        $line,
                    ),
                );
            }

            $previous = $current;
            $previousLine = $line;
        }
    }

    /**
     * Comparing exits is safe only when evaluating their values cannot write state.
     */
    private function exitKey(Stmt $statement, Standard $printer): ?string
    {
        if (! $statement instanceof Stmt\If_ || $statement->else instanceof Stmt\Else_ || $statement->elseifs !== []) {
            return null;
        }

        $exit = self::singleAction($statement->stmts);
        if (self::isJump($exit)) {
            return $exit->getType().':'.self::jumpLevel($exit);
        }

        if (! $exit instanceof Stmt\Return_ && ! $exit instanceof Expr\Throw_) {
            return null;
        }

        $value = $exit->expr;
        if ($value instanceof Expr && StateWriteSearch::hasStateWrite($value)) {
            return null;
        }

        return $exit->getType().':'.($value instanceof Expr ? $printer->prettyPrintExpr($value) : '(none)');
    }
}
