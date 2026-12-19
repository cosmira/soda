<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Usage;

use Cosmira\Soda\Analysis\ClassFactsExtractor;
use PhpParser\Node;
use PhpParser\Node\Expr;

/** Recognize explicit receivers and preserve uncertainty in computed fluent receivers. */
trait UnusedMethodReceivers
{
    /**
     * Nested assignments can expose their result beyond the named alias.
     *
     * @phpstan-assert-if-true string $receiver
     */
    private static function isLocalAlias(?string $receiver, ?Node $parent): bool
    {
        return $receiver !== null && ! str_ends_with($receiver, '?') && $parent?->getType() === 'Stmt_Expression';
    }

    /**
     * Braced string literals identify one method just like bare identifiers.
     */
    private static function methodName(Node $name): ?string
    {
        return match (true) {
            $name instanceof Node\Identifier     => $name->toLowerString(),
            $name instanceof Node\Scalar\String_ => strtolower($name->value),
            default                              => null,
        };
    }

    /**
     * Only a named local can be followed across statements.
     */
    private static function aliasName(Node $node): ?string
    {
        return $node instanceof Expr\Variable && is_string($node->name) ? $node->name : null;
    }

    /**
     * Resolve lexical forms and explicit type receivers without guessing variable types.
     *
     * @param array<string, string|null> $bindings
     */
    private static function receiver(Node $node, array $bindings): ?string
    {
        if ($node instanceof Node\Name) {
            return ClassFactsExtractor::resolvedName($node)->toLowerString();
        }

        $name = self::aliasName($node);
        if ($name !== null) {
            return $bindings[$name] ?? null;
        }

        $isClassName = $node instanceof Expr\ClassConstFetch && $node->name instanceof Node\Identifier;
        if ($isClassName && $node->name->toLowerString() === 'class') {
            return self::receiver($node->class, $bindings);
        }

        return self::computedReceiver($node, $bindings);
    }

    /**
     * Fluent results can preserve this or a known static factory type; keep uncertainty local.
     *
     * @param array<string, string|null> $bindings
     */
    private static function computedReceiver(Node $node, array $bindings): ?string
    {
        if ($node instanceof Expr\Clone_) {
            return self::receiver($node->expr, $bindings);
        }

        if ($node instanceof Expr\New_ && $node->class instanceof Node\Name) {
            return self::receiver($node->class, $bindings);
        }

        $call = self::methodParts($node);
        $receiver = $call === null ? null : self::receiver($call[0], $bindings);
        if ($receiver !== null) {
            return $receiver.'?';
        }

        return $node instanceof Node\Scalar\String_ ? strtolower(ltrim($node->value, '\\')) : self::factoryReceiver($node);
    }

    /**
     * Direct calls and fluent receivers share the same target and method syntax.
     *
     * @return array{Node, Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall}|null
     */
    private static function methodParts(Node $node): ?array
    {
        return match (true) {
            $node instanceof Expr\MethodCall, $node instanceof Expr\NullsafeMethodCall => [$node->var, $node],
            $node instanceof Expr\StaticCall                                           => [$node->class, $node],
            default                                                                    => null,
        };
    }

    /**
     * Parameter declarations establish known receivers; an untyped shadow clears a capture.
     *
     * @param Node\Param[] $params
     *
     * @return array<string, string|null>
     */
    public static function parameters(array $params): array
    {
        $bindings = [];
        foreach ($params as $parameter) {
            $variable = $parameter->var;
            if (! $variable instanceof Expr\Variable || ! is_string($variable->name)) {
                continue;
            }

            $bindings[$variable->name] = ClassFactsExtractor::namedType($parameter->type);
        }

        return $bindings;
    }

    /**
     * Literal callbacks can name a class and method in one string.
     *
     * @return array{receiver: string, method: string}|null
     */
    private static function stringCallback(Node $node): ?array
    {
        if (! $node instanceof Expr\FuncCall || ! $node->name instanceof Node\Name) {
            return null;
        }

        $callbacks = ['call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array'];
        $name = ClassFactsExtractor::resolvedName($node->name)->toLowerString();
        if (! in_array($name, $callbacks, true)) {
            return null;
        }

        $value = self::callbackArgument($node);
        $parts = $value !== null ? explode('::', $value, 2) : [];
        [$receiver, $method] = array_pad($parts, 2, null);

        return $receiver !== null && $method !== null ? ['receiver' => strtolower(ltrim($receiver, '\\')), 'method' => strtolower($method)] : null;
    }

    /**
     * Named payload arguments can precede the callback and contain method names.
     */
    private static function callbackArgument(Expr\FuncCall $call): ?string
    {
        foreach (array_values($call->getRawArgs()) as $position => $argument) {
            if (! $argument instanceof Node\Arg || $argument->unpack) {
                continue;
            }

            $name = $argument->name?->toString();
            if ($name === 'callback' || ($name === null && $position === 0)) {
                return $argument->value instanceof Node\Scalar\String_ ? $argument->value->value : null;
            }
        }

        return null;
    }

    /**
     * A factory receiving a class literal may produce that type; record uncertainty, not inference.
     */
    private static function factoryReceiver(Node $node): ?string
    {
        if (! $node instanceof Expr\CallLike) {
            return null;
        }

        foreach ($node->getRawArgs() as $argument) {
            if (! $argument instanceof Node\Arg) {
                continue;
            }

            $value = $argument->value;
            $isClassName = $value instanceof Expr\ClassConstFetch && $value->class instanceof Node\Name && $value->name instanceof Node\Identifier;
            if ($isClassName && $value->name->toLowerString() === 'class') {
                return ClassFactsExtractor::resolvedName($value->class)->toLowerString().'?';
            }
        }

        return null;
    }
}
