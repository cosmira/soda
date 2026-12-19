<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Complexity;

use Cosmira\Soda\Analysis\ClassFactsExtractor;
use Cosmira\Soda\Analysis\Control\LiteralDispatch;
use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * Encodes only the closed expression vocabulary supported by repetition checks.
 */
final class CompoundConditionFingerprint
{
    /**
     * Preserve structural and literal identity while ignoring formatting.
     *
     * @param array<string, true> $properties
     */
    public function encode(Expr $expression, array $properties): ?string
    {
        $keys = [];

        return $this->key($expression, $properties, $keys);
    }

    /**
     * Multiple reads of a snapshot share its operands. Expand each operand once per condition.
     *
     * @param array<string, true>     $properties
     * @param array<int, string|null> $keys
     */
    private function key(Expr $expression, array $properties, array &$keys): ?string
    {
        $id = spl_object_id($expression);
        if (array_key_exists($id, $keys)) {
            return $keys[$id];
        }

        $key = match (true) {
            $expression instanceof Expr\PropertyFetch   => $this->property($expression, $properties),
            $expression instanceof Node\Scalar\Float_   => serialize([$expression->getType(), $expression->value]),
            $expression instanceof Expr\ClassConstFetch => $this->classConstant($expression),
            $expression instanceof Expr\BooleanNot,
            $expression instanceof Expr\UnaryMinus,
            $expression instanceof Expr\UnaryPlus => $this->unary($expression, $properties, $keys),
            $expression instanceof Expr\BinaryOp  => $this->binary($expression, $properties, $keys),
            default                               => (new LiteralDispatch)->literal($expression),
        };
        $keys[$id] = $key;

        return $key;
    }

    /**
     * Require a direct read of a declared instance property.
     *
     * @param array<string, true> $properties
     */
    private function property(Expr\PropertyFetch $expression, array $properties): ?string
    {
        $isOwner = $expression->var instanceof Expr\Variable && $expression->var->name === 'this';
        if (! $isOwner || ! $expression->name instanceof Node\Identifier) {
            return null;
        }

        $name = $expression->name->toString();

        return isset($properties[$name]) ? serialize(['property', $name]) : null;
    }

    /**
     * Keep named class constants explicit; never evaluate them or reorder operands.
     */
    private function classConstant(Expr\ClassConstFetch $expression): ?string
    {
        if (! $expression->class instanceof Node\Name || ! $expression->name instanceof Node\Identifier) {
            return null;
        }

        return serialize(['class_constant', ClassFactsExtractor::resolvedName($expression->class)->toLowerString(), $expression->name->toString()]);
    }

    /**
     * Allow logical negation and signed numeric literals only.
     *
     * @param array<string, true>     $properties
     * @param array<int, string|null> $keys
     */
    private function unary(Expr\BooleanNot|Expr\UnaryMinus|Expr\UnaryPlus $expression, array $properties, array &$keys): ?string
    {
        $isNumber = $expression->expr instanceof Node\Scalar\Int_ || $expression->expr instanceof Node\Scalar\Float_;
        if (! $expression instanceof Expr\BooleanNot && ! $isNumber) {
            return null;
        }

        $operand = $this->key($expression->expr, $properties, $keys);

        return $operand === null ? null : hash('sha256', serialize([$expression->getType(), $operand]));
    }

    /**
     * Keep only boolean combinations and strict comparisons, preserving operand order.
     *
     * @param array<string, true>     $properties
     * @param array<int, string|null> $keys
     */
    private function binary(Expr\BinaryOp $expression, array $properties, array &$keys): ?string
    {
        $supported = in_array($expression->getType(), [
            'Expr_BinaryOp_BooleanAnd', 'Expr_BinaryOp_BooleanOr',
            'Expr_BinaryOp_Identical', 'Expr_BinaryOp_NotIdentical',
        ], true);
        if (! $supported) {
            return null;
        }

        $left = $this->key($expression->left, $properties, $keys);
        $right = $this->key($expression->right, $properties, $keys);

        return $left === null || $right === null ? null : hash('sha256', serialize([$expression->getType(), $left, $right]));
    }

    /**
     * Ensure a fingerprint represents a compound boolean decision.
     */
    public function hasBooleanOperator(Expr $expression): bool
    {
        $seen = [];

        return $this->hasBooleanBranch($expression, $seen);
    }

    /**
     * A shared branch without a boolean operator need only be searched once.
     *
     * @param array<int, true> $seen
     */
    private function hasBooleanBranch(Expr $expression, array &$seen): bool
    {
        $id = spl_object_id($expression);
        if (array_key_exists($id, $seen)) {
            return false;
        }

        $seen[$id] = true;

        return match (true) {
            in_array($expression->getType(), ['Expr_BinaryOp_BooleanAnd', 'Expr_BinaryOp_BooleanOr'], true) => true,
            $expression instanceof Expr\BooleanNot                                                          => $this->hasBooleanBranch($expression->expr, $seen),
            $expression instanceof Expr\BinaryOp                                                            => $this->hasBooleanBranch($expression->left, $seen) || $this->hasBooleanBranch($expression->right, $seen),
            default                                                                                         => false,
        };
    }
}
