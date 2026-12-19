<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Complexity;

use PhpParser\Node\Expr;

/**
 * Substitutes immediately preceding value snapshots in the supported condition vocabulary.
 */
final class ConditionSnapshot
{
    /**
     * Substitute local snapshots without mutating the parsed syntax or changing source evidence.
     *
     * @param array<array-key, Expr> $aliases
     */
    public static function normalize(Expr $expression, array $aliases): Expr
    {
        if ($aliases === []) {
            return $expression;
        }

        $snapshot = $expression instanceof Expr\Variable && is_string($expression->name)
            ? ($aliases[$expression->name] ?? null)
            : null;
        if ($snapshot === null) {
            return self::normalizeChildren($expression, $aliases);
        }

        $copy = clone $snapshot;
        $copy->setAttributes($expression->getAttributes());

        return $copy;
    }

    /**
     * Rewrite the traversed operands on a copy so stored snapshots remain reusable.
     *
     * @param array<array-key, Expr> $aliases
     */
    private static function normalizeChildren(Expr $expression, array $aliases): Expr
    {
        $copy = clone $expression;
        if ($copy instanceof Expr\BinaryOp) {
            $copy->left = self::normalize($copy->left, $aliases);
            $copy->right = self::normalize($copy->right, $aliases);
        }

        if ($copy instanceof Expr\BooleanNot || $copy instanceof Expr\UnaryMinus || $copy instanceof Expr\UnaryPlus) {
            $copy->expr = self::normalize($copy->expr, $aliases);
        }

        if ($copy instanceof Expr\PropertyFetch) {
            $copy->var = self::normalize($copy->var, $aliases);
            $name = $copy->name;
            if ($name instanceof Expr\Variable) {
                $copy->name = self::normalize($name, $aliases);
            }
        }

        return $copy;
    }
}
