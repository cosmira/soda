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
     * Only a direct receiver read identifies the method selected through an alias.
     */
    private static function aliasMethod(Node $variable, Node $parent): ?string
    {
        $call = self::methodParts($parent);

        return $call !== null && $call[0] === $variable && $call[1]->name instanceof Node\Identifier
            ? $call[1]->name->toLowerString()
            : null;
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
     * Parameters shadow outer names even when the closure captures other receivers.
     *
     * @param array<string, string|null>       $bindings
     * @param array<string, list<string|null>> $reads
     * @param array<string, list<string|null>> $outer
     */
    private static function mergeCapturedReads(Node\FunctionLike $node, array $bindings, array $reads, array &$outer): void
    {
        $visible = $node instanceof Expr\Closure ? array_intersect_key($reads, $bindings) : $reads;
        foreach (array_diff_key($visible, self::parameters($node->getParams())) as $name => $methods) {
            $outer[$name] = [...($outer[$name] ?? []), ...$methods];
        }
    }

    /**
     * Only explicit captures cross a regular closure boundary.
     *
     * @param array<string, string|null>       $outer
     * @param array<string, list<string|null>> $reads
     *
     * @return array<string, string|null>
     */
    private static function scopeBindings(Node\FunctionLike $node, array $outer, array &$reads): array
    {
        $bindings = self::parameters($node->getParams());
        $static = property_exists($node, 'static') && $node->static === true;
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
                $reads[$name][] = null;
            }
        }

        return $bindings;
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
            if ($parameter->var instanceof Expr\Variable && is_string($parameter->var->name)) {
                $bindings[$parameter->var->name] = ClassFactsExtractor::namedType($parameter->type);
            }
        }

        return $bindings;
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
