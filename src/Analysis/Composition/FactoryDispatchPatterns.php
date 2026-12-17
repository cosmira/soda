<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Composition;

use Cosmira\Soda\Analysis\CallableIdentity;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Recognizes native name bounds for observed dispatch on the declaring receiver.
 *
 * @internal
 */
trait FactoryDispatchPatterns
{
    /**
     * A selector assignment must reach the invocation on every path.
     */
    abstract private static function doesAssignmentDominate(Expr\Assign $assignment, Node $call): bool;

    /**
     * PHP reserves this variable name for the current instance.
     */
    private const THIS_VARIABLE = 'this';

    /**
     * Lexical owners and captures are linked through parser parent attributes.
     */
    private const PARENT_ATTRIBUTE = 'parent';

    /**
     * PHP method names ignore case and must match through the selector's final byte.
     */
    private const PATTERN_END = '$/iD';

    /**
     * A nested callable owns independent local variables and receiver bindings.
     */
    private static function isOwnedBy(Node $node, Stmt\ClassMethod $method): bool
    {
        return self::bindingOwner($node) === $method;
    }

    /**
     * Closures can relay a reference through multiple enclosing scopes.
     */
    private static function bindingOwner(Node $node): ?Node
    {
        $owner = $node->getAttribute(self::PARENT_ATTRIBUTE);
        while ($owner instanceof Node && ! $owner instanceof Node\FunctionLike) {
            $owner = $owner->getAttribute(self::PARENT_ATTRIBUTE);
        }

        return $owner instanceof Node ? $owner : null;
    }

    /**
     * Native strings constrain names even when an embedded formatter's behavior is unknown.
     */
    private static function boundedSelector(Expr $expression, Stmt\ClassMethod $method): ?string
    {
        $pattern = self::selectorPattern($expression, $method);
        if ($pattern === null || ! str_contains($pattern, '.*') || str_replace('.*', '', $pattern) === '') {
            return null;
        }

        return '/^'.$pattern.self::PATTERN_END;
    }

    /**
     * Closed literal inputs cannot donate positions to every matching sibling name.
     */
    private static function selectorPattern(Expr $expression, ?Stmt\ClassMethod $method): ?string
    {
        if ($expression instanceof String_) {
            return preg_quote($expression->value, '/');
        }

        if ($method instanceof Stmt\ClassMethod && self::doesBlockSelectorInput($expression, $method, [])) {
            return null;
        }

        if ($expression instanceof Expr\BinaryOp\Concat) {
            $left = self::selectorPattern($expression->left, $method);
            $right = self::selectorPattern($expression->right, $method);

            return $left === null || $right === null ? null : $left.$right;
        }

        if ($expression instanceof InterpolatedString) {
            return self::interpolatedPattern($expression, $method);
        }

        return ! $method instanceof Stmt\ClassMethod || self::isOpenSelector($expression) ? '.*' : null;
    }

    /**
     * Lookups and actual calls leave a name segment open without interpreting their values.
     */
    private static function isOpenSelector(Expr $expression): bool
    {
        if ($expression instanceof Expr\CallLike) {
            return CallableIdentity::isInvocation($expression);
        }

        return $expression instanceof Expr\Variable || $expression instanceof Expr\PropertyFetch || $expression instanceof Expr\ArrayDimFetch;
    }

    /**
     * Finite or unsupported local selections cannot donate positions to matching sibling names.
     *
     * @param array<string, true> $seen
     */
    private static function doesBlockSelectorInput(Node $variable, Stmt\ClassMethod $method, array $seen): bool
    {
        if (! $variable instanceof Expr\Variable) {
            return self::doesBlockNativeSelector($variable, $method, $seen);
        }

        if (! is_string($variable->name) || isset($seen[$variable->name])) {
            return false;
        }

        $seen[$variable->name] = true;
        $assignments = (new NodeFinder)->findInstanceOf($method->stmts ?? [], Expr\Assign::class);
        $matches = array_filter($assignments, static fn (Expr\Assign $assignment): bool => self::isPriorSelectorAssignment($assignment, $variable, $method));
        $last = array_pop($matches);

        return $last !== null && self::doesAssignmentDominate($last, $variable) && self::doesBlockSelectorInput($last->expr, $method, $seen);
    }

    /**
     * Only preceding writes in this callable can close the interpolated input.
     */
    private static function isPriorSelectorAssignment(Expr\Assign $assignment, Expr\Variable $variable, Stmt\ClassMethod $method): bool
    {
        $target = $assignment->var;

        return $target instanceof Expr\Variable && $target->name === $variable->name && $assignment->getEndFilePos() < $variable->getStartFilePos() && self::isOwnedBy($assignment, $method);
    }

    /**
     * Native segments retain finite selections and unsupported operators through local aliases.
     *
     * @param array<string, true> $seen
     */
    private static function doesBlockNativeSelector(Node $expression, Stmt\ClassMethod $method, array $seen): bool
    {
        if ($expression instanceof Expr\BinaryOp\Concat) {
            return self::doesBlockSelectorInput($expression->left, $method, $seen) && self::doesBlockSelectorInput($expression->right, $method, $seen);
        }

        if (! $expression instanceof InterpolatedString) {
            return ! $expression instanceof Expr || ! self::isOpenSelector($expression);
        }

        foreach ($expression->parts as $part) {
            if ($part instanceof Expr && ! self::doesBlockSelectorInput($part, $method, $seen)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Each native interpolation segment keeps its bound or rejects a closed selector.
     */
    private static function interpolatedPattern(InterpolatedString $expression, ?Stmt\ClassMethod $method): ?string
    {
        $pattern = '';
        foreach ($expression->parts as $part) {
            $segment = $part instanceof Expr ? self::selectorPattern($part, $method) : preg_quote($part->value, '/');
            if ($segment === null) {
                return null;
            }

            $pattern .= $segment;
        }

        return $pattern;
    }

    /**
     * compact() selects variables by value, including names nested in arrays.
     */
    private static function canSelectReceiver(Expr $name): bool
    {
        if ($name instanceof String_) {
            return $name->value === self::THIS_VARIABLE;
        }

        if (! $name instanceof Expr\Array_) {
            return true;
        }

        foreach ($name->items as $item) {
            if (self::canSelectReceiver($item->value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Only explicit string values establish a finite method list; keys never select targets.
     *
     * @return list<string>
     */
    private static function literalTasks(Node $expression): array
    {
        if (! $expression instanceof Expr\Array_) {
            return [];
        }

        $names = [];
        foreach ($expression->items as $item) {
            if ($item->key !== null || $item->unpack || $item->byRef || ! $item->value instanceof String_) {
                return [];
            }

            $names[] = strtolower($item->value->value);
        }

        return count(array_unique($names)) > 1 ? $names : [];
    }

    /**
     * An indexed storage access inherits writes and reference escapes from the complete array target.
     */
    private static function storageReference(Node $property): Node
    {
        $reference = $property;
        $parent = $reference->getAttribute(self::PARENT_ATTRIBUTE);
        while ($parent instanceof Expr\ArrayDimFetch && $parent->var === $reference) {
            $reference = $parent;
            $parent = $reference->getAttribute(self::PARENT_ATTRIBUTE);
        }

        return $reference;
    }

    /**
     * Native terminal operands cannot establish a later observed dispatch; deferred bodies are separate.
     */
    private static function hasEagerTaskExit(Node $expression, Stmt\ClassMethod $method): bool
    {
        return (new NodeFinder)->findFirst($expression, static fn (Node $node): bool => match ($node->getType()) {
            'Expr_Exit', 'Expr_Throw' => self::isOwnedBy($node, $method),
            default                   => false,
        }) instanceof Node;
    }
}
