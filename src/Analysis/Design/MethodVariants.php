<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Design;

use Cosmira\Soda\Analysis\ClassFactsExtractor;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Identify model-specific names before encoding shared syntax.
 *
 * @internal
 */
trait MethodVariants
{
    /**
     * Only literal member names can identify adaptable fields.
     */
    abstract private function memberName(Node $name): ?string;

    /**
     * Both operators expose a receiver. The syntax key keeps them distinct.
     *
     * @phpstan-assert-if-true Expr\MethodCall|Expr\NullsafeMethodCall $node
     */
    private function isInstanceCall(Node $node): bool
    {
        return $node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall;
    }

    /**
     * The same operation may work on a different model or fetch a different relation.
     *
     * @param Node[] $nodes
     *
     * @return array<int, string>
     */
    private function adaptableNames(array $nodes): array
    {
        $names = [];
        $sources = [];
        foreach ($nodes as $node) {
            if ($node instanceof Node\Name) {
                $names += $this->typeSlot($node);
            }

            if ($node instanceof Expr\Assign && $node->getAttribute('parent') instanceof Stmt\Expression) {
                $name = $this->localName($node->var);
                if ($name !== null) {
                    $sources[$name][] = $node->expr;
                }
            }

            if (! $this->isInstanceCall($node)) {
                continue;
            }

            $names += $this->fieldNames($node);
            $names += $this->relationName($node, $sources);
        }

        return $names;
    }

    /**
     * Index the original node even when the resolver keeps its target in an attribute.
     *
     * @return array<int, string>
     */
    private function typeSlot(Node\Name $name): array
    {
        $resolved = ClassFactsExtractor::resolvedName($name);
        $attributes = $name->getAttributes();
        if (! $resolved instanceof Node\Name\FullyQualified || ! ($attributes['parent'] ?? null) instanceof Node) {
            return [];
        }

        $parent = $attributes['parent'];
        $slot = match ($parent->getType()) {
            'Param', 'Stmt_ClassMethod', 'Expr_Closure' => $name,
            'NullableType', 'UnionType'                 => ClassFactsExtractor::namedType($parent) === null ? null : $parent,
            default                                     => null,
        };

        return $slot instanceof Node ? [spl_object_id($slot) => $resolved->toString()] : [];
    }

    /**
     * Only plain local variables have a stable binding in the source index.
     */
    private function localName(Expr $expression): ?string
    {
        return $expression instanceof Expr\Variable && is_string($expression->name) ? $expression->name : null;
    }

    /**
     * The parser visits an assignment before its right-hand side. Calls inside
     * that expression still read the previous value of the receiver.
     *
     * @param array<string, list<Expr>> $sources
     *
     * @return array<int, string>
     */
    private function relationName(Expr\MethodCall|Expr\NullsafeMethodCall $call, array $sources): array
    {
        $name = $this->localName($call->var);
        if ($name === null) {
            return [];
        }

        $values = $sources[$name] ?? [];
        for ($index = count($values) - 1; array_key_exists($index, $values); $index--) {
            $source = $values[$index];
            if ($source->getEndFilePos() >= $call->getStartFilePos()) {
                continue;
            }

            if (! $this->isInstanceCall($source)) {
                return [];
            }

            $relation = $this->memberName($source->name);

            return $relation === null ? [] : [spl_object_id($source->name) => $relation];
        }

        return [];
    }

    /**
     * Preserve literals except a column key passed alongside its matching property.
     *
     * @return array<int, string>
     */
    private function fieldNames(Expr\MethodCall|Expr\NullsafeMethodCall $call): array
    {
        $names = [];
        $arguments = array_values($call->args);
        foreach ($arguments as $index => $argument) {
            $value = $argument instanceof Node\Arg ? $argument->value : null;
            if (! $value instanceof Expr\PropertyFetch && ! $value instanceof Expr\NullsafePropertyFetch) {
                continue;
            }

            $property = $this->memberName($value->name);
            if ($property === null) {
                continue;
            }

            $names[spl_object_id($value->name)] = $property;
            $previous = $arguments[$index - 1] ?? null;
            $key = $previous instanceof Node\Arg ? $previous->value : null;
            if ($key instanceof Node\Scalar\String_ && $key->value === $property) {
                $names[spl_object_id($key)] = $property;
            }
        }

        return $names;
    }
}
