<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Complexity;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Collects control-structure statement lists without crossing closure boundaries.
 */
final class StatementLists
{
    /**
     * PHP-Parser attaches trailing comments to empty statements. Keep source nodes intact.
     *
     * @internal
     *
     * @param array<array-key, Stmt> $statements
     *
     * @return list<Stmt>
     */
    public static function executable(array $statements): array
    {
        return array_values(array_filter($statements, static fn (Stmt $statement): bool => ! $statement instanceof Stmt\Nop));
    }

    /**
     * List every non-empty control-structure body nested inside the given subtree.
     *
     * @return list<list<Stmt>>
     */
    public function within(Node $root): array
    {
        $bodies = [];
        foreach ($this->children($root) as $node) {
            if ($node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
                continue;
            }

            /** @var Stmt[] $statements */
            $statements = get_object_vars($node)['stmts'] ?? [];
            if ($statements !== []) {
                $bodies[] = array_values($statements);
            }

            array_push($bodies, ...$this->within($node));
        }

        return $bodies;
    }

    /**
     * Expressions cannot contain statements in the current execution scope.
     *
     * @return iterable<Stmt>
     */
    private function children(Node $node): iterable
    {
        foreach (get_object_vars($node) as $child) {
            foreach (is_array($child) ? $child : [$child] as $value) {
                if (! $value instanceof Stmt) {
                    continue;
                }

                yield $value;
            }
        }
    }

    /**
     * Report whether the last executable statement ends the enclosing path.
     *
     * @param array<array-key, Stmt> $statements
     */
    public static function doesEndWithExit(array $statements): bool
    {
        while ($statements !== []) {
            $last = array_pop($statements);
            if (! $last instanceof Stmt\Nop) {
                return self::isExit($last);
            }
        }

        return false;
    }

    /**
     * Report whether the statement terminates return, throw, break, or continue paths.
     */
    public static function isExit(Node $node): bool
    {
        if ($node instanceof Stmt\Expression) {
            return $node->expr instanceof Expr\Throw_ || $node->expr instanceof Expr\Exit_;
        }

        if ($node instanceof Stmt\If_) {
            return $node->else instanceof Stmt\Else_
                && self::doesEveryBranchExit([$node, ...$node->elseifs, $node->else]);
        }

        if ($node instanceof Stmt\TryCatch) {
            return self::doesEveryBranchExit([$node, ...$node->catches]);
        }

        return $node instanceof Stmt\Return_
            || $node instanceof Stmt\Break_
            || $node instanceof Stmt\Continue_;
    }

    /**
     * A single fallthrough path can reach the following statement.
     *
     * @param list<Stmt\If_|Stmt\ElseIf_|Stmt\Else_|Stmt\TryCatch|Stmt\Catch_> $branches
     */
    private static function doesEveryBranchExit(array $branches): bool
    {
        foreach ($branches as $branch) {
            if (! self::doesEndWithExit($branch->stmts)) {
                return false;
            }
        }

        return true;
    }
}
