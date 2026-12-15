<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Design;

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
     * The same operation may work on a different model or fetch a different relation.
     *
     * @param list<Node> $nodes
     *
     * @return array<int, string>
     */
    private function adaptableNames(array $nodes): array
    {
        $names = [];
        $sources = [];
        foreach ($nodes as $node) {
            $parent = $node->getAttribute('parent');
            if ($node instanceof Node\Name\FullyQualified && ($parent instanceof Node\Param || $parent instanceof Node\FunctionLike)) {
                $names[spl_object_id($node)] = $node->toString();
            }

            if ($node instanceof Expr\Assign && $parent instanceof Stmt\Expression && $node->var instanceof Expr\Variable) {
                $sources[$node->var->name] = $node->expr;
            }

            if (! $node instanceof Expr\MethodCall) {
                continue;
            }

            $names += $this->fieldNames($node->args);
            $source = $this->receiverSource($node, $sources);
            if ($source instanceof Node\Identifier) {
                $names[spl_object_id($source)] = $source->toString();
            }
        }

        return $names;
    }

    /**
     * A call producing a receiver can vary. A result used only as a boolean cannot.
     */
    private function receiverSource(Expr\MethodCall $call, array $sources): ?Node\Identifier
    {
        $source = $call->var instanceof Expr\Variable ? ($sources[$call->var->name] ?? null) : null;

        return $source instanceof Expr\MethodCall && $source->name instanceof Node\Identifier ? $source->name : null;
    }

    /**
     * Preserve literals except a column key passed alongside its matching property.
     *
     * @return array<int, string>
     */
    private function fieldNames(array $arguments): array
    {
        $names = [];
        foreach ($arguments as $index => $argument) {
            $value = $argument->value ?? null;
            if (! $value instanceof Expr\PropertyFetch || ! $value->name instanceof Node\Identifier) {
                continue;
            }

            $property = $value->name->toString();
            $names[spl_object_id($value->name)] = $property;
            $previous = $arguments[$index - 1] ?? null;
            $key = $previous->value ?? null;
            if ($key instanceof Node\Scalar\String_ && $key->value === $property) {
                $names[spl_object_id($key)] = $property;
            }
        }

        return $names;
    }
}
