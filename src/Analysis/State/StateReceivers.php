<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\State;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\ClassFactsExtractor;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Tracks lexical receivers whose private slots belong to the class being analyzed.
 */
final class StateReceivers
{
    /**
     * Distinguish this and proven same-class aliases from unrelated objects with the same field name.
     *
     * @param array<string, bool> $receivers
     */
    public static function isReceiver(Expr $expression, string $owner, array $receivers): bool
    {
        $value = self::receiverValue($expression);
        if ($value instanceof Expr\Variable && is_string($value->name)) {
            return $receivers[$value->name] ?? false;
        }

        if (! $value instanceof Expr\StaticCall && ! $value instanceof Expr\New_) {
            return false;
        }

        $class = $value->class;
        $matches = $class instanceof Expr
            ? self::isReceiver($class, $owner, $receivers)
            : self::isOwnerType($class, $owner);

        return $matches && ($value instanceof Expr\New_ || self::isOwnerFactory($value, $owner));
    }

    /**
     * Cloning and simple local assignments preserve the class of their operand.
     */
    private static function receiverValue(Expr $expression): Expr
    {
        $value = $expression;
        while ($value instanceof Expr\Clone_ || ($value instanceof Expr\Assign && $value->var instanceof Expr\Variable && is_string($value->var->name))) {
            $value = $value->expr;
        }

        return $value;
    }

    /**
     * Only a declared return type can establish the receiver of a local factory call.
     */
    private static function isOwnerFactory(Expr\StaticCall $call, string $owner): bool
    {
        if (! CallableIdentity::isInvocation($call) || ! $call->name instanceof Node\Identifier) {
            return false;
        }

        $method = $call->name->toString();
        $type = $call;
        do {
            /** @var Node|null $type */
            $type = $type->getAttribute('parent');
        } while ($type !== null && ! $type instanceof Stmt\ClassLike);

        $result = $type?->getMethod($method)?->getReturnType();

        return $result instanceof Node && self::isOwnerType($result, $owner);
    }

    /**
     * Resolve lexical self/static and qualified owner types without executing application code.
     */
    public static function isOwnerType(Node $type, string $owner): bool
    {
        return in_array(ClassFactsExtractor::namedType($type), ['self', 'static', strtolower($owner)], true);
    }

    /**
     * Reset method locals and honor closure capture and parameter shadowing.
     *
     * @param array<string, bool> $outer
     *
     * @return array<string, bool>
     */
    public static function callableReceivers(Node\FunctionLike $callable, string $owner, array $outer): array
    {
        $scope = self::captures($callable, $outer);
        foreach ($callable->getParams() as $parameter) {
            $variable = $parameter->var;
            if (! $variable instanceof Expr\Variable || ! is_string($variable->name)) {
                continue;
            }

            $scope[$variable->name] = $parameter->type instanceof Node && self::isOwnerType($parameter->type, $owner);
        }

        return $scope;
    }

    /**
     * Closure capture starts from the outer receivers; method locals start with this alone.
     *
     * @param array<string, bool> $outer
     *
     * @return array<string, bool>
     */
    private static function captures(Node\FunctionLike $callable, array $outer): array
    {
        $static = $callable instanceof Stmt\ClassMethod ? $callable->isStatic() : (($callable instanceof Expr\Closure || $callable instanceof Expr\ArrowFunction) && $callable->static);
        $scope = ['this' => ! $static];
        if ($callable instanceof Expr\ArrowFunction) {
            $scope += $outer;
        }

        if ($callable instanceof Expr\Closure) {
            foreach ($callable->uses as $use) {
                if (is_string($use->var->name)) {
                    $scope[$use->var->name] = $outer[$use->var->name] ?? false;
                }
            }
        }

        return $scope;
    }
}
