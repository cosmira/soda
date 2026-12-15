<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Design;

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
        $children = [];
        $properties = get_object_vars($node);
        foreach ($node->getSubNodeNames() as $key) {
            $value = $properties[$key];
            $values = is_array($value) ? $value : [$value];
            foreach ($values as $child) {
                if ($child instanceof Node) {
                    $children[] = $child;
                }
            }
        }

        return $children;
    }

    /**
     * Encode structural syntax and variable roles without comments or source positions.
     *
     * @param array<string, int|string> $variables
     * @param array<int, string>        $slots     Object IDs of leaves compared separately by the caller.
     */
    private function syntax(mixed $value, array &$variables, array $slots = []): mixed
    {
        if ($value instanceof Expr\Variable && is_string($value->name)) {
            $variables[$value->name] ??= count($variables);

            return ['variable', $variables[$value->name]];
        }

        if ($value instanceof Node) {
            if (isset($slots[spl_object_id($value)])) {
                return [$value->getType()];
            }

            $parts = [$value->getType()];
            $properties = get_object_vars($value);
            foreach ($value->getSubNodeNames() as $key) {
                $parts[$key] = $this->syntax($properties[$key], $variables, $slots);
            }

            return $parts;
        }

        if (is_array($value)) {
            $parts = [];
            foreach ($value as $key => $child) {
                if ($child instanceof Stmt\Nop) {
                    continue;
                }

                $parts[$key] = $this->syntax($child, $variables, $slots);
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
                $types[$parameter->var->name] = strtolower($parameter->type->toString());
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
        if (! $isOwn || $expression->var->name !== 'this' || ! $expression->name instanceof Node\Identifier) {
            return null;
        }

        return $expression->name->toString();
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
