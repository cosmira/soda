<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Usage;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Collect lexical receivers without keeping syntax nodes in project facts.
 *
 * @phpstan-type MethodCall array{receiver: string, method: string|null}
 */
final class UnusedMethodCalls
{
    use UnusedMethodReceivers;

    /**
     * Closures inherit scope; nested classes and named functions have their own scope.
     *
     * @param Node[]                     $nodes
     * @param array<string, string|null> $bindings
     *
     * @return list<MethodCall>
     */
    public static function collect(array $nodes, bool $hasThis = true, array $bindings = []): array
    {
        $bindings['this'] = $hasThis ? 'this' : null;

        $methods = [];

        return self::scopedCalls($nodes, $bindings, $methods);
    }

    /**
     * Resolve assignments against reads in the same lexical scope.
     *
     * @param Node[]                           $nodes
     * @param array<string, string|null>       $bindings
     * @param array<string, list<string|null>> $methods
     *
     * @return list<MethodCall>
     */
    private static function scopedCalls(array $nodes, array $bindings, array &$methods): array
    {
        $receivers = [];
        $calls = self::calls($nodes, $bindings, $receivers, $methods);
        foreach ($receivers as $name => $targets) {
            foreach (array_unique($targets) as $receiver) {
                foreach ($methods[$name] ?? [null] as $method) {
                    $calls[] = ['receiver' => $receiver, 'method' => $method];
                }
            }
        }

        return $calls;
    }

    /**
     * Nested functions inherit only the bindings visible at their declaration.
     *
     * @param Node[]                           $nodes
     * @param array<string, string|null>       $bindings
     * @param array<string, list<string>>      $receivers
     * @param array<string, list<string|null>> $methods
     *
     * @return list<MethodCall>
     */
    private static function calls(array $nodes, array $bindings, array &$receivers, array &$methods, ?Node $parent = null): array
    {
        $calls = [];
        foreach ($nodes as $node) {
            $isSeparate = $node instanceof Stmt\ClassLike || in_array($node->getType(), ['Stmt_Function', 'ClosureUse'], true);
            if ($isSeparate) {
                continue;
            }

            if ($node instanceof Node\FunctionLike) {
                $reads = [];
                $nested = self::scopeBindings($node, $bindings, $reads);
                $children = self::children($node, $reads);
                array_push($calls, ...self::scopedCalls($children, $nested, $reads));
                self::mergeCapturedReads($node, $nested, $reads, $methods);

                continue;
            }

            $call = self::call($node, $bindings, $receivers, $parent);
            if ($call !== null) {
                $calls[] = $call;
            }

            array_push($calls, ...self::calls(self::children($node, $methods), $bindings, $receivers, $methods, $node));
        }

        return $calls;
    }

    /**
     * Direct and first-class calls share the same syntax; callback arrays preserve receivers.
     *
     * @param array<string, string|null>  $bindings
     * @param array<string, list<string>> $receivers
     *
     * @return MethodCall|null
     */
    private static function call(Node $node, array $bindings, array &$receivers, ?Node $parent): ?array
    {
        if (AssignmentSyntax::isAssignment($node) && in_array($node->getType(), ['Expr_Assign', 'Expr_AssignRef', 'Expr_AssignOp_Coalesce'], true)) {
            $receiver = self::receiver($node->expr, $bindings);

            $name = self::aliasName($node->var);
            if ($name !== null && self::isLocalAlias($receiver, $parent)) {
                $receivers[$name][] = $receiver;

                return null;
            }

            return $receiver === null ? null : ['receiver' => rtrim($receiver, '?'), 'method' => null];
        }

        $call = self::methodParts($node);
        if ($call !== null) {
            [$target, $method] = $call;

            return self::reference(self::receiver($target, $bindings), $method->name);
        }

        if ($node instanceof Expr\Array_ && count($node->items) >= 2) {
            return self::callback($node, $bindings);
        }

        return self::stringCallback($node);
    }

    /**
     * PHP appends after the highest integer key, even when key zero is still free.
     *
     * @param array<string, string|null> $bindings
     *
     * @return MethodCall|null
     */
    private static function callback(Expr\Array_ $array, array $bindings): ?array
    {
        $slots = [];
        foreach ($array->items as $item) {
            $key = $item->key;
            $offset = $key === null ? count($slots) : self::callbackOffset($key);
            if ($item->unpack || $offset === null || ($key === null && array_key_exists(1, $slots))) {
                return null;
            }

            $slots[$offset] = $item->value;
        }

        if (! array_key_exists(0, $slots) || ! array_key_exists(1, $slots) || self::isNonStringLiteral($slots[1])) {
            return null;
        }

        return self::reference(self::receiver($slots[0], $bindings), $slots[1]);
    }

    /**
     * Only keys that PHP stores as integer zero or one can form a callback.
     */
    private static function callbackOffset(Expr $key): ?int
    {
        $value = match (true) {
            $key instanceof Node\Scalar\Int_, $key instanceof Node\Scalar\String_ => $key->value,
            $key instanceof Node\Scalar\Float_                                    => (int) $key->value,
            $key instanceof Expr\ConstFetch                                       => match ($key->name->toLowerString()) {
                'true'  => 1,
                'false' => 0,
                default => null,
            },
            default => null,
        };

        return in_array($value, [0, 1, '0', '1'], true) ? (int) $value : null;
    }

    /**
     * A computed string can select any method, but a non-string literal cannot.
     */
    private static function isNonStringLiteral(Expr $method): bool
    {
        return $method instanceof Node\Scalar\Int_ || $method instanceof Node\Scalar\Float_ || $method instanceof Expr\Array_
            || ($method instanceof Expr\ConstFetch && in_array($method->name->toLowerString(), ['true', 'false', 'null'], true));
    }

    /**
     * A dynamic name affects its known receiver only; foreign unknown objects are not this.
     *
     * @return MethodCall|null
     */
    private static function reference(?string $receiver, Node $method): ?array
    {
        if ($receiver === null) {
            return null;
        }

        $name = match (true) {
            $method instanceof Node\Identifier     => $method->toString(),
            $method instanceof Node\Scalar\String_ => $method->value,
            default                                => null,
        };

        $uncertain = str_ends_with($receiver, '?');

        return ['receiver' => rtrim($receiver, '?'), 'method' => $name === null || $uncertain ? null : strtolower($name)];
    }

    /**
     * Literal callbacks can name a class and method in one string.
     *
     * @return MethodCall|null
     */
    private static function stringCallback(Node $node): ?array
    {
        if (! $node instanceof Expr\FuncCall || ! $node->name instanceof Node\Name) {
            return null;
        }

        $callbacks = ['call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array'];
        $name = $node->name->toLowerString();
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
     * Traverse syntax children only; parent attributes must never retain or recurse the AST.
     *
     * @param array<string, list<string|null>> $methods
     *
     * @return list<Node>
     */
    private static function children(Node $node, array &$methods): array
    {
        $children = [];
        $properties = get_object_vars($node);
        foreach ($node->getSubNodeNames() as $name) {
            $value = $properties[$name];
            foreach (is_array($value) ? $value : [$value] as $child) {
                if (! $child instanceof Node) {
                    continue;
                }

                $children[] = $child;
                $alias = self::aliasName($child);
                if ($alias !== null && ($name !== 'var' || ! AssignmentSyntax::isAssignment($node))) {
                    $methods[$alias][] = self::aliasMethod($child, $node);
                }
            }
        }

        return $children;
    }
}
