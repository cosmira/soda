<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Design;

use Cosmira\Soda\Analysis\CallableIdentity;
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
     * Creating a callable cannot inspect or overwrite local variables.
     */
    private function doesExposeLocalNames(Expr\FuncCall $call): bool
    {
        return CallableIdentity::isInvocation($call)
            && (! $call->name instanceof Node\Name || in_array($call->name->toLowerString(), ['compact', 'extract', 'get_defined_vars'], true));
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
            if ($node instanceof Node\Name\FullyQualified && ($parent instanceof Node\Param || $parent instanceof Node\FunctionLike)) {
                $names[spl_object_id($node)] = $node->toString();
            }

            if ($node instanceof Expr\Assign && $parent instanceof Stmt\Expression) {
                $name = $this->localName($node->var);
                if ($name !== null) {
                    $sources[$name][] = $node->expr;
                }
            }

            if (! $node instanceof Expr\MethodCall) {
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
    private function receiverSource(Expr\MethodCall $call, array $sources): ?Node\Identifier
    {
        $name = $this->localName($call->var);
        if ($name === null) {
            return null;
        }

        $values = $sources[$name] ?? [];
        for ($index = count($values) - 1; $index >= 0; $index--) {
            $source = $values[$index];
            if ($source->getEndFilePos() < $call->getStartFilePos()) {
                return $source instanceof Expr\MethodCall && $source->name instanceof Node\Identifier ? $source->name : null;
            }
        }

        return null;
    }

    /**
     * Preserve literals except a column key passed alongside its matching property.
     *
     * @return array<int, string>
     */
    private function fieldNames(Expr\MethodCall $call): array
    {
        $names = [];
        $arguments = array_values($call->args);
        foreach ($arguments as $index => $argument) {
            $value = $argument instanceof Node\Arg ? $argument->value : null;
            if (! $value instanceof Expr\PropertyFetch || ! $value->name instanceof Node\Identifier) {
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
