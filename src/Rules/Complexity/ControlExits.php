<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\Complexity\StatementLists;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/** @internal */
trait ControlExits
{
    /**
     * Inspect each statement list independently of its enclosing blocks.
     *
     * @param Node[] $nodes
     *
     * @return iterable<list<Stmt>>
     */
    private static function callableBodies(array $nodes): iterable
    {
        foreach (self::callableBlocks($nodes) as $blocks) {
            yield from $blocks;
        }
    }

    /**
     * Expression hooks have no statement list and need no synthetic assignment.
     *
     * @param Node[] $nodes
     *
     * @return iterable<list<list<Stmt>>>
     */
    private static function callableBlocks(array $nodes): iterable
    {
        $lists = new StatementLists;
        foreach ((new NodeFinder)->findInstanceOf($nodes, Node\FunctionLike::class) as $scope) {
            $body = $scope instanceof Node\PropertyHook ? $scope->body : $scope->getStmts();
            if (! is_array($body) || $body === []) {
                continue;
            }

            yield [array_values($body), ...$lists->within($scope)];
        }
    }

    /**
     * An unpacked item can supply more than one iteration.
     *
     * @param Stmt\For_|Stmt\Foreach_|Stmt\While_|Stmt\Do_ $loop
     */
    private static function isSinglePass(Node $loop): bool
    {
        if ($loop instanceof Stmt\Foreach_) {
            $source = $loop->expr;

            if (! $source instanceof Expr\Array_ || count($source->items) > 1) {
                return false;
            }

            $items = $source->items;
            $item = reset($items);

            return $item === false || ! $item->unpack;
        }

        $condition = $loop->cond;
        if (is_array($condition)) {
            $condition = end($condition);
        }

        return $condition instanceof Expr && self::isFalsyLiteral($condition);
    }

    /**
     * A literal such as "0" ends a loop, while "false" does not.
     */
    private static function isFalsyLiteral(Expr $condition): bool
    {
        return match (true) {
            $condition instanceof Expr\ConstFetch                                     => ! $condition->name->isRelative() && in_array($condition->name->toLowerString(), ['false', 'null'], true),
            $condition instanceof Expr\Array_                                         => $condition->items === [],
            $condition instanceof Node\Scalar && property_exists($condition, 'value') => in_array($condition->value, [0, 0.0, '', '0'], true),
            default                                                                   => false,
        };
    }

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
        if ($last !== false && self::isJump($last)) {
            $target = self::jumpTarget($last);

            return ! $target instanceof Node || $target->getStartFilePos() <= $loop->getStartFilePos();
        }

        return StatementLists::doesEndWithExit($statements);
    }

    /**
     * Only these exits select an enclosing loop or switch by level.
     *
     * @phpstan-assert-if-true Stmt\Break_|Stmt\Continue_ $node
     */
    private static function isJump(?Node $node): bool
    {
        return $node instanceof Stmt\Break_ || $node instanceof Stmt\Continue_;
    }

    /**
     * PHP counts switch statements as levels for numbered jumps.
     */
    private static function jumpTarget(Stmt\Continue_|Stmt\Break_ $jump): ?Node
    {
        $levels = self::jumpLevel($jump);
        $node = $jump;
        while (true) {
            $attributes = $node->getAttributes();
            if (! (($attributes['parent'] ?? null) instanceof Node)) {
                break;
            }

            $node = $attributes['parent'];
            if (in_array($node->getType(), ['Stmt_For', 'Stmt_Foreach', 'Stmt_While', 'Stmt_Do', 'Stmt_Switch'], true) && --$levels === 0) {
                return $node;
            }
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
     * An expression statement wraps a throw, but not a return or jump.
     *
     * @param Stmt[] $statements
     */
    private static function singleAction(array $statements): ?Node
    {
        $body = StatementLists::executable($statements);
        if (count($body) !== 1) {
            return null;
        }

        return $body[0] instanceof Stmt\Expression ? $body[0]->expr : $body[0];
    }
}
