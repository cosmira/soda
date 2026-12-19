<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Usage;

use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * Recognizes PHP assignments without attributing nested callable bodies to an outer expression.
 *
 * @internal
 */
final class AssignmentSyntax
{
    /**
     * Include ordinary, reference and compound assignments, excluding increments and decrements.
     *
     * @phpstan-assert-if-true Expr\Assign|Expr\AssignRef|Expr\AssignOp $node
     */
    public static function isAssignment(Node $node): bool
    {
        return $node instanceof Expr\Assign || $node instanceof Expr\AssignRef || $node instanceof Expr\AssignOp;
    }

    /**
     * A nullsafe call may skip its arguments. Ordinary calls evaluate the arguments in sequence.
     */
    public static function hasSequentialChildren(Node $node): bool
    {
        return $node instanceof Node\Stmt\Expression || $node instanceof Node\Arg
            || ($node instanceof Expr\CallLike && ! $node instanceof Expr\NullsafeMethodCall);
    }

    /**
     * Incrementing a counter or combining it with another value breaks a direct alias.
     * A coalescing assignment can leave the original binding intact.
     */
    public static function computedTarget(?Expr $node): ?string
    {
        if (! $node instanceof Expr || $node instanceof Expr\AssignOp\Coalesce || $node instanceof Expr\AssignRef || $node instanceof Expr\Assign) {
            return null;
        }

        $target = ParameterWriteTargets::from($node)[0] ?? null;
        $name = $target instanceof Expr\Variable ? array_key_first(ParameterWriteTargets::bindings($target)) : null;

        return is_string($name) ? $name : null;
    }

    /**
     * A literal assignment cannot invoke a class autoloader or evaluate an expression.
     */
    public static function assignedScalar(?Expr $expression, string $name): ?Node\Scalar
    {
        if (! $expression instanceof Expr\Assign || ! $expression->var instanceof Expr\Variable || ! array_key_exists($name, ParameterWriteTargets::bindings($expression->var))) {
            return null;
        }

        return $expression->expr instanceof Node\Scalar ? $expression->expr : null;
    }

    /**
     * Find assignments evaluated by an expression without entering deferred callable bodies.
     */
    public static function hasAssignment(Node $node): bool
    {
        if ($node instanceof Node\FunctionLike || $node instanceof Node\Stmt\ClassLike) {
            return false;
        }

        if (self::isAssignment($node)) {
            return true;
        }

        $keys = array_flip($node->getSubNodeNames());
        $fields = array_intersect_key(get_object_vars($node), $keys);
        $groups = array_map(
            static fn (mixed $value): array => array_filter(is_array($value) ? $value : [$value], static fn (mixed $child): bool => $child instanceof Node),
            $fields,
        );

        foreach (array_merge(...array_values($groups)) as $child) {
            if (self::hasAssignment($child)) {
                return true;
            }
        }

        return false;
    }
}
