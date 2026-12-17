<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\Complexity\StatementLists;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/** @internal */
trait ControlExits
{
    /**
     * An empty list proves no jump restarts the loop. Unknown or outward jumps prevent that conclusion.
     *
     * @param Node[] $statements
     *
     * @return list<int>|null Byte offsets in the current file.
     */
    private static function continuations(Node $loop, array $statements): ?array
    {
        $offsets = [];
        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\Goto_) {
                return null;
            }

            if (! $statement instanceof Stmt\Continue_) {
                continue;
            }

            $target = self::jumpTarget($statement);
            if (! $target instanceof Node || $target->getStartFilePos() < $loop->getStartFilePos()) {
                return null;
            }

            if ($target === $loop) {
                $offsets[] = $statement->getStartFilePos();
            }
        }

        return $offsets;
    }

    /**
     * A break targeting an inner loop still lets the outer loop advance.
     *
     * @param array<Stmt> $body
     */
    private static function doesExitLoop(Node $loop, array $body): bool
    {
        $statements = StatementLists::executable($body);
        $last = end($statements);
        if ($last instanceof Stmt\Break_ || $last instanceof Stmt\Continue_) {
            $target = self::jumpTarget($last);

            return ! $target instanceof Node || $target->getStartFilePos() <= $loop->getStartFilePos();
        }

        return StatementLists::doesEndWithExit($statements);
    }

    /**
     * PHP counts switch statements as levels for numbered jumps.
     */
    private static function jumpTarget(Stmt\Continue_|Stmt\Break_ $jump): ?Node
    {
        $levels = self::jumpLevel($jump);
        $parent = $jump->getAttribute('parent');
        while ($parent instanceof Node) {
            if (in_array($parent->getType(), ['Stmt_For', 'Stmt_Foreach', 'Stmt_While', 'Stmt_Do', 'Stmt_Switch'], true) && --$levels === 0) {
                return $parent;
            }

            $parent = $parent->getAttribute('parent');
        }

        return null;
    }

    /**
     * An omitted jump level means one.
     */
    private static function jumpLevel(Stmt\Continue_|Stmt\Break_ $jump): int
    {
        return $jump->num instanceof Node\Scalar\Int_ ? $jump->num->value : 1;
    }

    /**
     * A guard has a single exit without alternative branches.
     *
     * @return array{string, Expr|int|null}|null
     */
    private static function guardExit(Stmt $statement): ?array
    {
        if (! $statement instanceof Stmt\If_ || $statement->else instanceof Stmt\Else_ || $statement->elseifs !== []) {
            return null;
        }

        $body = StatementLists::executable($statement->stmts);
        if (count($body) !== 1) {
            return null;
        }

        $exit = $body[0] instanceof Stmt\Expression ? $body[0]->expr : $body[0];

        return match (true) {
            $exit instanceof Stmt\Break_, $exit instanceof Stmt\Continue_ => [$exit->getType(), self::jumpLevel($exit)],
            $exit instanceof Stmt\Return_, $exit instanceof Expr\Throw_   => [$exit->getType(), $exit->expr],
            default                                                       => null,
        };
    }
}
