<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Design;

use Cosmira\Soda\Analysis\ClassFactsExtractor;
use Cosmira\Soda\Analysis\Usage\ParameterWriteTargets;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Shares lexical traversal and structural encoding for design evidence.
 *
 * @internal
 */
trait DesignSyntax
{
    /**
     * These operators share name syntax while retaining distinct receiver semantics.
     */
    private const INSTANCE_MEMBER_TYPES = [
        'Expr_PropertyFetch', 'Expr_MethodCall', 'Expr_NullsafePropertyFetch', 'Expr_NullsafeMethodCall',
    ];

    /**
     * Walk only the current lexical body, leaving nested scopes independent.
     *
     * @param Node[] $nodes
     *
     * @return iterable<Node>
     */
    private function bodyNodes(array $nodes): iterable
    {
        foreach ($nodes as $node) {
            yield $node;
            if ($this->isScopeBoundary($node)) {
                continue;
            }

            yield from $this->bodyNodes($this->children($node));
        }
    }

    /**
     * Nested declarations own their statements even when they occur inside an expression.
     */
    private function isScopeBoundary(Node $node): bool
    {
        return $node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike;
    }

    /**
     * Nullsafe and static accesses have separate evaluation and binding rules.
     *
     * @phpstan-assert-if-true Expr\PropertyFetch|Expr\MethodCall $node
     */
    private function isMemberAccess(mixed $node): bool
    {
        return $node instanceof Expr\PropertyFetch || $node instanceof Expr\MethodCall;
    }

    /**
     * Return syntax children without traversing attributes or parent pointers.
     *
     * @return list<Node>
     */
    private function children(Node $node): array
    {
        $groups = array_map(
            static fn (mixed $value): array => array_filter(is_array($value) ? $value : [$value], static fn (mixed $child): bool => $child instanceof Node),
            $this->syntaxFields($node),
        );

        return array_values(array_merge(...array_values($groups)));
    }

    /**
     * Traversal needs original nodes. Fingerprints compare literal names unless marked for renaming.
     *
     * @param array<int, string>|null $slots
     *
     * @return array<array-key, mixed>
     */
    private function syntaxFields(Node $node, ?array $slots = null): array
    {
        $keys = array_fill_keys($node->getSubNodeNames(), null);
        $fields = array_replace($keys, array_intersect_key(get_object_vars($node), $keys));
        $member = in_array($node->getType(), self::INSTANCE_MEMBER_TYPES, true);
        if ($slots !== null && $member && ($fields['name'] ?? null) instanceof Node && ! array_key_exists(spl_object_id($fields['name']), $slots)) {
            $name = $fields['name'];
            $fields['name'] = $this->memberName($name) ?? $name;
        }

        return $fields;
    }

    /**
     * Encode structural syntax and variable roles without comments or source positions.
     *
     * @param array<string, int|string> $variables
     * @param array<int, string>        $slots     Syntax markers indexed by object ID.
     */
    private function syntax(mixed $value, array &$variables, array $slots = []): mixed
    {
        if ($value instanceof Expr\Variable && is_string($value->name)) {
            $variables[$value->name] ??= count($variables);

            return ['variable', $variables[$value->name]];
        }

        if ($value instanceof Node) {
            $slot = $slots[spl_object_id($value)] ?? null;
            if ($slot !== null) {
                return [$slot];
            }

            $node = $value instanceof Node\Name ? ClassFactsExtractor::resolvedName($value) : $value;
            $fields = array_map(
                function (mixed $part) use (&$variables, $slots): mixed {
                    return $this->syntax($part, $variables, $slots);
                },
                $this->syntaxFields($node, $slots),
            );

            return [$node->getType()] + $fields;
        }

        if (is_array($value)) {
            $parts = [];
            foreach ($value as $child) {
                if ($child instanceof Node && $child->getType() === 'Stmt_Nop') {
                    continue;
                }

                $parts[] = $this->syntax($child, $variables, $slots);
            }

            return $parts;
        }

        return $value;
    }

    /**
     * Resolve only exact named parameter types; unions and dynamic types stay unknown.
     *
     * @return array<string, string>
     */
    private function parameterTypes(Node\FunctionLike $callable): array
    {
        $types = [];
        foreach ($callable->getParams() as $parameter) {
            if ($parameter->byRef || $parameter->variadic) {
                continue;
            }

            if ($parameter->type instanceof Node\Name && $parameter->var instanceof Expr\Variable && is_string($parameter->var->name)) {
                $types[$parameter->var->name] = ClassFactsExtractor::resolvedName($parameter->type)->toLowerString();
            }
        }

        return $types;
    }

    /**
     * Resolve a direct property access on this instance.
     */
    private function ownField(Expr $expression): ?string
    {
        $isOwn = $expression instanceof Expr\PropertyFetch && $expression->var instanceof Expr\Variable;
        if (! $isOwn || $expression->var->name !== 'this') {
            return null;
        }

        return $this->memberName($expression->name);
    }

    /**
     * Only a literal PHP identifier can refer to a declared field or method.
     */
    private function memberName(Node $name): ?string
    {
        if ($name instanceof Node\Scalar\String_ && preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/D', $name->value)) {
            return $name->value;
        }

        $fields = get_object_vars($name);

        return $name->getType() === 'Identifier' && is_string($fields['name'] ?? null) ? $fields['name'] : null;
    }

    /**
     * Preserve computed variable names until the caller can reject an unknown write.
     *
     * @return iterable<Expr\Variable>
     */
    private function writtenVariables(Node $node): iterable
    {
        $targets = ParameterWriteTargets::from($node);
        if ($node instanceof Expr\AssignRef) {
            $targets[] = $node->expr;
        }

        if ($node instanceof Expr\Closure) {
            foreach ($node->uses as $use) {
                if (! $use->byRef) {
                    continue;
                }

                yield $use->var;
            }
        }

        while ($targets !== []) {
            $target = array_pop($targets);
            if ($target instanceof Expr\Variable) {
                yield $target;
            }

            if (! $target instanceof Expr\List_ && ! $target instanceof Expr\Array_) {
                continue;
            }

            foreach (array_filter($target->items) as $item) {
                $targets[] = $item->value;
            }
        }
    }
}
