<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\Usage\AssignmentSyntax;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;

/**
 * Detects observable writes and reevaluation inside an expression subtree.
 *
 * @internal
 */
final readonly class StateWriteSearch
{
    /**
     * Parser ownership links delimit local bindings and ordinary fields.
     */
    private const PARENT = 'parent';

    /**
     * Literal selectors cannot invoke conversion.
     */
    private const LITERAL_KEYS = ['Scalar_String', 'Scalar_Int'];

    /**
     * Report whether the subtree assigns, by value or by reference.
     */
    public static function hasStateWrite(Node $node): bool
    {
        return (new NodeFinder)->findFirst($node, AssignmentSyntax::isAssignment(...)) instanceof Node;
    }

    /**
     * Skipped writes and reevaluated targets must have no observable accessors.
     */
    public static function hasStateWriteOrCall(Node $node): bool
    {
        return match (true) {
            $node instanceof Expr\Variable            => ! is_string($node->name),
            $node instanceof Expr\PropertyFetch       => ! self::isPlainProperty($node),
            $node instanceof Expr\ArrayDimFetch       => ! self::isInertArrayTarget($node),
            $node instanceof Expr\StaticPropertyFetch => $node->name instanceof Expr
                || ($node->class instanceof Expr && (! $node->class instanceof Expr\Variable || ! is_string($node->class->name))),
            default => true,
        };
    }

    /**
     * Literal selectors and inert fallbacks still require a separate native array binding proof.
     */
    private static function isInertArrayTarget(Expr\ArrayDimFetch $target): bool
    {
        if (! $target->var instanceof Expr\Variable || ! is_string($target->var->name) || ! in_array($target->dim?->getType(), self::LITERAL_KEYS, true)) {
            return false;
        }

        $assignment = self::parent($target);

        return $assignment instanceof Expr\Assign && $assignment->expr instanceof Expr\BinaryOp\Coalesce
            && self::isPureValue($assignment->expr->right);
    }

    /**
     * Calls, magic reads, suspension and reference payloads stay outside this bounded proof.
     */
    private static function isPureValue(Node $value): bool
    {
        if ($value instanceof Expr\Variable) {
            return is_string($value->name);
        }

        if (in_array($value->getType(), self::LITERAL_KEYS, true)) {
            return true;
        }

        if ($value instanceof Expr\ConstFetch) {
            return ! $value->name->isRelative() && in_array($value->name->toLowerString(), ['true', 'false', 'null'], true);
        }

        if (! $value instanceof Expr\Array_) {
            return false;
        }

        return self::isPureArray($value);
    }

    /**
     * Literal arrays must preserve both their keys and values without reference effects.
     */
    private static function isPureArray(Expr\Array_ $value): bool
    {
        foreach ($value->items as $item) {
            if ($item->byRef || $item->unpack || ! self::isPureValue($item->value)) {
                return false;
            }

            if ($item->key !== null && ! self::isPureValue($item->key)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Only an owned field with no hooks or possible magic setter proves an ordinary write.
     */
    private static function isPlainProperty(Expr\PropertyFetch $target): bool
    {
        $name = $target->name;
        if ($name instanceof Expr) {
            return false;
        }

        $class = self::propertyOwner($target);
        if (! $class instanceof Node || ! self::hasPlainWrites($class)) {
            return false;
        }

        $property = $class->getProperty($name->toString());
        if ($property instanceof Node) {
            return ! $property->isStatic() && ! $property->isReadonly() && ($property->hooks ?? []) === [];
        }

        return self::isMutablePromotion($class, $name->toString());
    }

    /**
     * Constructor promotion declares a field without a separate property statement.
     */
    private static function isMutablePromotion(Class_ $class, string $name): bool
    {
        foreach ($class->getMethod('__construct')->params ?? [] as $parameter) {
            if ($parameter->var instanceof Expr\Variable && $parameter->var->name === $name) {
                return $parameter->isPromoted() && ! $parameter->isReadonly() && ($parameter->hooks ?? []) === [];
            }
        }

        return false;
    }

    /**
     * Rebound closures and unrelated receivers do not inherit the declaring method's property proof.
     */
    private static function propertyOwner(Expr\PropertyFetch $target): ?Class_
    {
        if (! $target->var instanceof Expr\Variable || $target->var->name !== 'this') {
            return null;
        }

        $scope = self::parent($target);
        while ($scope instanceof Node && ! $scope instanceof FunctionLike) {
            $scope = self::parent($scope);
        }

        if (! $scope instanceof ClassMethod || $scope->isStatic()) {
            return null;
        }

        $class = self::parent($scope);

        return $class instanceof Class_ ? $class : null;
    }

    /**
     * AST roots have no parent or enclosing method.
     */
    private static function parent(Node $node): ?Node
    {
        $attributes = $node->getAttributes();

        return ($attributes[self::PARENT] ?? null) instanceof Node ? $attributes[self::PARENT] : null;
    }

    /**
     * Parent classes, traits and subclasses can introduce accessors outside this declaration.
     */
    private static function hasPlainWrites(Class_ $class): bool
    {
        if (! $class->isFinal() || $class->isReadonly() || $class->extends instanceof Node || $class->getTraitUses() !== []) {
            return false;
        }

        foreach (['__get', '__set', '__isset'] as $method) {
            if ($class->getMethod($method) instanceof Node) {
                return false;
            }
        }

        return true;
    }
}
