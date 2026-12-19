<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Usage;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Collect lexical receivers without keeping syntax nodes in project facts.
 *
 * @internal
 *
 * @phpstan-type MethodRead array{method: ?string, instance?: bool}
 * @phpstan-type MethodCall array{receiver: string, method: ?string, instance?: bool}
 */
final class UnusedMethodCalls
{
    use UnusedMethodReceivers;

    /**
     * Closures inherit scope; nested classes and named functions have their own scope.
     *
     * @param array<string, string|null> $implicitBindings
     *
     * @return list<MethodCall>
     */
    public static function collect(Stmt\ClassMethod|Node\PropertyHook $scope, array $implicitBindings = []): array
    {
        $nodes = [$scope];
        $bindings = ['this' => 'this'] + $implicitBindings;
        if ($scope instanceof Stmt\ClassMethod) {
            $nodes = $scope->stmts ?? [];
            $bindings = self::parameters($scope->params);
            $bindings['this'] = $scope->isStatic() ? null : 'this';
        }

        $methods = [];

        return self::scopedCalls($nodes, $bindings, $methods);
    }

    /**
     * Resolve assignments against reads in the same lexical scope.
     *
     * @param Node[]                          $nodes
     * @param array<string, string|null>      $bindings
     * @param array<string, list<MethodRead>> $methods
     *
     * @return list<MethodCall>
     */
    private static function scopedCalls(array $nodes, array $bindings, array &$methods): array
    {
        $receivers = [];
        $calls = self::calls($nodes, $bindings, $receivers, $methods);
        foreach ($receivers as $name => $targets) {
            foreach (array_unique($targets) as $receiver) {
                foreach ($methods[$name] ?? [['method' => null]] as $read) {
                    $calls[] = ['receiver' => $receiver] + $read;
                }
            }
        }

        return $calls;
    }

    /**
     * Nested functions inherit only the bindings visible at their declaration.
     *
     * @param Node[]                          $nodes
     * @param array<string, string|null>      $bindings
     * @param array<string, list<string>>     $receivers
     * @param array<string, list<MethodRead>> $methods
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

            return self::reference(self::receiver($target, $bindings), self::methodRead($method->name, $method));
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

        return self::reference(self::receiver($slots[0], $bindings), [
            'method'   => self::methodName($slots[1]),
            'instance' => in_array($slots[0]->getType(), ['Expr_Variable', 'Expr_New', 'Expr_Clone'], true),
        ]);
    }

    /**
     * Only keys that PHP stores as integer zero or one can form a callback.
     */
    private static function callbackOffset(Expr $key): ?int
    {
        $value = match (true) {
            $key instanceof Node\Scalar\Int_, $key instanceof Node\Scalar\String_                               => $key->value,
            $key instanceof Node\Scalar\Float_                                                                  => (int) $key->value,
            $key instanceof Expr\ConstFetch && ! $key->name->isRelative()                                       => match ($key->name->toLowerString()) {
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
            || ($method instanceof Expr\ConstFetch && ! $method->name->isRelative() && in_array($method->name->toLowerString(), ['true', 'false', 'null'], true));
    }

    /**
     * A dynamic name affects its known receiver only; foreign unknown objects are not this.
     *
     * @param MethodRead $read
     *
     * @return MethodCall|null
     */
    private static function reference(?string $receiver, array $read): ?array
    {
        if ($receiver === null) {
            return null;
        }

        if (str_ends_with($receiver, '?')) {
            return ['receiver' => rtrim($receiver, '?'), 'method' => null];
        }

        return ['receiver' => $receiver] + $read;
    }

    /**
     * Only object calls can select a private method in the caller's lexical scope.
     *
     * @return MethodRead
     */
    private static function methodRead(Node $name, Node $call): array
    {
        return ['method' => self::methodName($name), 'instance' => $call->getType() !== 'Expr_StaticCall'];
    }

    /**
     * Parameters shadow outer names even when the closure captures other receivers.
     *
     * @param array<string, string|null>      $bindings
     * @param array<string, list<MethodRead>> $reads
     * @param array<string, list<MethodRead>> $outer
     */
    private static function mergeCapturedReads(Node\FunctionLike $node, array $bindings, array $reads, array &$outer): void
    {
        $visible = $node instanceof Expr\Closure ? array_intersect_key($reads, $bindings) : $reads;
        foreach (array_diff_key($visible, self::parameters($node->getParams())) as $name => $methods) {
            foreach ($methods as $method) {
                $outer[$name][] = $method;
            }
        }
    }

    /**
     * Only explicit captures cross a regular closure boundary.
     *
     * @param array<string, string|null>      $outer
     * @param array<string, list<MethodRead>> $reads
     *
     * @return array<string, string|null>
     */
    private static function scopeBindings(Node\FunctionLike $node, array $outer, array &$reads): array
    {
        $bindings = self::parameters($node->getParams());
        $static = ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) && $node->static;
        $bindings['this'] = $static ? null : ($outer['this'] ?? null);
        if (! $node instanceof Expr\Closure) {
            return $bindings + $outer;
        }

        foreach ($node->uses as $use) {
            $name = $use->var->name;
            if (! is_string($name)) {
                continue;
            }

            $bindings[$name] = $outer[$name] ?? null;
            if ($use->byRef) {
                $reads[$name][] = ['method' => null];
            }
        }

        return $bindings;
    }

    /**
     * Only a direct receiver read identifies the method selected through an alias.
     *
     * @return MethodRead
     */
    private static function aliasMethod(Node $variable, Node $parent): array
    {
        $call = self::methodParts($parent);

        return $call !== null && $call[0] === $variable ? self::methodRead($call[1]->name, $parent) : ['method' => null];
    }

    /**
     * Traverse syntax children only; parent attributes must never retain or recurse the AST.
     *
     * @param array<string, list<MethodRead>> $methods
     *
     * @return list<Node>
     */
    private static function children(Node $node, array &$methods): array
    {
        $children = [];
        $keys = array_fill_keys($node->getSubNodeNames(), null);
        $fields = array_replace($keys, array_intersect_key(get_object_vars($node), $keys));
        $groups = array_map(
            static fn (mixed $value): array => array_filter(is_array($value) ? $value : [$value], static fn (mixed $child): bool => $child instanceof Node),
            $fields,
        );

        foreach ($groups as $name => $group) {
            foreach ($group as $child) {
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
