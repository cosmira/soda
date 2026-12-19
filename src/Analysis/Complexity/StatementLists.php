<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Complexity;

use Cosmira\Soda\Analysis\Usage\AssignmentSyntax;
use Cosmira\Soda\Analysis\Usage\ParameterRead;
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
     * @template T of Node
     *
     * @param array<array-key, T> $statements
     *
     * @return list<T>
     */
    public static function executable(array $statements): array
    {
        return array_values(array_filter($statements, static fn (Node $statement): bool => $statement->getType() !== 'Stmt_Nop'));
    }

    /**
     * List every non-empty control-structure body nested inside the given subtree.
     *
     * @return list<list<Stmt>>
     */
    public function within(Node $root): array
    {
        $bodies = [];
        $this->collect($root, $bodies);

        return $bodies;
    }

    /**
     * Append each body once in traversal order, regardless of nesting depth.
     *
     * @param list<list<Stmt>> $bodies
     */
    private function collect(Node $root, array &$bodies): void
    {
        foreach (self::children($root) as $node) {
            if ($node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
                continue;
            }

            if (in_array('stmts', $node->getSubNodeNames(), true)) {
                /** @var Stmt[] $statements */
                $statements = get_object_vars($node)['stmts'] ?? [];
                if ($statements !== []) {
                    $bodies[] = array_values($statements);
                }
            }

            $this->collect($node, $bodies);
        }
    }

    /**
     * Expressions cannot contain statements in the current execution scope.
     *
     * @return iterable<Stmt>
     */
    private static function children(Node $node): iterable
    {
        $keys = array_fill_keys($node->getSubNodeNames(), null);
        $fields = array_replace($keys, array_intersect_key(get_object_vars($node), $keys));
        $groups = array_map(
            static fn (mixed $value): array => array_filter(is_array($value) ? $value : [$value], static fn (mixed $child): bool => $child instanceof Stmt),
            $fields,
        );

        foreach ($groups as $statements) {
            yield from $statements;
        }
    }

    /**
     * Only a jump to a later label can make statements after an exit reachable.
     *
     * @param array<array-key, Stmt> $statements
     */
    public static function doesEndWithExit(array $statements): bool
    {
        $last = array_key_last($statements);
        if ($last !== null && self::isExit($statements[$last])) {
            return true;
        }

        $exited = false;
        foreach ($statements as $key => $statement) {
            if ($exited && self::hasLabel($statement)) {
                return false;
            }

            $exited = $exited || ($key !== $last && self::isExit($statement));
        }

        return $exited;
    }

    /**
     * A label in a nested conditional can also be the target of an earlier goto.
     */
    private static function hasLabel(Stmt $statement): bool
    {
        if ($statement instanceof Stmt\Label) {
            return true;
        }

        foreach (self::children($statement) as $child) {
            if (self::hasLabel($child)) {
                return true;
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
            return self::doesExpressionExit($node->expr);
        }

        if ($node instanceof Expr) {
            return self::doesExpressionExit($node);
        }

        if ($node instanceof Stmt\If_) {
            return $node->else instanceof Stmt\Else_
                && self::doesEveryBranchExit([$node, ...$node->elseifs, $node->else]);
        }

        if ($node instanceof Stmt\TryCatch) {
            return self::doesEndWithExit($node->finally->stmts ?? [])
                || self::doesEveryBranchExit([$node, ...$node->catches]);
        }

        return in_array($node->getType(), ['Stmt_Return', 'Stmt_Break', 'Stmt_Continue'], true);
    }

    /**
     * A selection expression evaluates its input before entering a branch.
     */
    private static function doesExpressionExit(Expr $expression): bool
    {
        if (AssignmentSyntax::isAssignment($expression) && $expression->getType() !== 'Expr_AssignOp_Coalesce') {
            return self::doesExpressionExit($expression->expr);
        }

        if ($expression instanceof Expr\Ternary) {
            return self::doesExpressionExit($expression->cond)
                || ($expression->if instanceof Expr && self::doesExpressionExit($expression->if) && self::doesExpressionExit($expression->else));
        }

        if ($expression instanceof Expr\FuncCall) {
            $name = ParameterRead::functionName($expression);

            return ! $name instanceof Expr && in_array($name?->toLowerString(), ['exit', 'die'], true);
        }

        return $expression instanceof Expr\Match_
            ? self::doesMatchExit($expression)
            : in_array($expression->getType(), ['Expr_Throw', 'Expr_Exit'], true);
    }

    /**
     * An unmatched subject throws UnhandledMatchError, even with no arms.
     */
    private static function doesMatchExit(Expr\Match_ $expression): bool
    {
        if (self::doesExpressionExit($expression->cond)) {
            return true;
        }

        foreach ($expression->arms as $arm) {
            if (! self::doesExpressionExit($arm->body)) {
                return false;
            }
        }

        return true;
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
