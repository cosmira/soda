<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\Complexity\StatementLists;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Break_;
use PhpParser\Node\Stmt\Continue_;
use PhpParser\Node\Stmt\Else_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\PrettyPrinter\Standard;

/**
 * Keys guards by their single return, throw, break, or continue statement.
 *
 * @internal
 */
final readonly class GuardExitKey
{
    /**
     * Placeholder for exits that carry no value.
     */
    private const NO_VALUE = '(none)';

    /**
     * Initialize the pretty printer used to compare exit values.
     */
    public function __construct(
        /**
         * Printer rendering exit values for key comparison.
         */
        private Standard $printer,
    ) {}

    /**
     * Return the key when the statement is a single-exit guard, otherwise null.
     */
    public function of(Stmt $statement): ?string
    {
        $exit = $this->exit($statement);
        if ($exit === null) {
            return null;
        }

        return match (true) {
            $exit instanceof Return_     => $this->key('return', $exit->expr),
            $exit instanceof Expr\Throw_ => $this->key('throw', $exit->expr),
            $exit instanceof Continue_   => $this->key('continue', $exit->num),
            $exit instanceof Break_      => $this->key('break', $exit->num),
            default                      => null,
        };
    }

    /**
     * Return the exit expression when the statement is a guard without alternative branches.
     */
    private function exit(Stmt $statement): Stmt|Expr|null
    {
        if (! $statement instanceof If_ || $statement->else instanceof Else_ || $statement->elseifs !== []) {
            return null;
        }

        $body = StatementLists::executable($statement->stmts);
        if (count($body) !== 1) {
            return null;
        }

        $only = reset($body);

        return $only instanceof Expression ? $only->expr : $only;
    }

    /**
     * Comparing exits is safe only when evaluating their values cannot write state.
     */
    private function key(string $kind, ?Expr $value): ?string
    {
        if ($value instanceof Expr && StateWriteSearch::hasStateWrite($value)) {
            return null;
        }

        return $kind.':'.($value instanceof Expr ? $this->printer->prettyPrintExpr($value) : self::NO_VALUE);
    }
}
