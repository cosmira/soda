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
            $parent = $node->getAttribute('parent');
            if ($node instanceof Node\Name\FullyQualified && $parent instanceof Node) {
                $names += $this->typeSlot($node, $parent);
            }

            if ($node instanceof Expr\Assign && $parent instanceof Stmt\Expression) {
                $name = $this->localName($node->var);
                if ($name !== null) {
                    $sources[$name][] = $node->expr;
                }
            }

            if (! $this->isInstanceCall($node)) {
                continue;
            }

            $names += $this->fieldNames($node);
            $source = $this->receiverSource($node, $sources);
            if ($source instanceof Node\Identifier) {
                $names[spl_object_id($source)] = $source->toString();
            }
        }

        return $names;
    }

    /**
     * Keep the original spelling, but compare a nullable declaration as a single slot.
     *
     * @return array<int, string>
     */
    private function typeSlot(Node\Name\FullyQualified $name, Node $parent): array
    {
        $slot = match ($parent->getType()) {
            'Param', 'Stmt_ClassMethod', 'Expr_Closure' => $name,
            'NullableType', 'UnionType'                 => ClassFactsExtractor::namedType($parent) === null ? null : $parent,
            default                                     => null,
        };

        return $slot instanceof Node ? [spl_object_id($slot) => $name->toString()] : [];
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
     */
    private function receiverSource(Expr\MethodCall|Expr\NullsafeMethodCall $call, array $sources): ?Node\Identifier
    {
        $name = $this->localName($call->var);
        if ($name === null) {
            return null;
        }

        $values = $sources[$name] ?? [];
        for ($index = count($values) - 1; array_key_exists($index, $values); $index--) {
            $source = $values[$index];
            if ($source->getEndFilePos() < $call->getStartFilePos()) {
                return $this->isInstanceCall($source) && $source->name instanceof Node\Identifier ? $source->name : null;
            }
        }

        return null;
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
            if ((! $value instanceof Expr\PropertyFetch && ! $value instanceof Expr\NullsafePropertyFetch) || ! $value->name instanceof Node\Identifier) {
                continue;
            }

            $property = $value->name->toString();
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
