<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Complexity;

use Cosmira\Soda\Analysis\ConditionExtractor;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Identifies declared state and control conditions belonging to one class method.
 */
final class CompoundConditionScope
{
    /**
     * Exclude unknown composition and property interception.
     *
     * @return array<string, true>
     */
    public function properties(Stmt\Class_ $class): array
    {
        $properties = [];
        foreach ($class->getProperties() as $property) {
            if (($property->hooks ?? []) !== [] || $property->isStatic()) {
                continue;
            }

            foreach ($property->props as $item) {
                $properties[$item->name->toString()] = true;
            }
        }

        $promoted = $this->promotedProperties($class);

        return $properties + $promoted;
    }

    /**
     * Collect promoted properties, rejecting hooked parameters.
     *
     * @return array<string, true>
     */
    private function promotedProperties(Stmt\Class_ $class): array
    {
        $properties = [];
        foreach ($class->getMethod('__construct')->params ?? [] as $parameter) {
            if (($parameter->hooks ?? []) !== []) {
                continue;
            }

            $name = $parameter->var instanceof Expr\Variable ? $parameter->var->name : null;
            if ($parameter->isPromoted() && is_string($name)) {
                $properties[$name] = true;
            }
        }

        return $properties;
    }

    /**
     * Traverse the current method, excluding nested callable and class scopes.
     *
     * @param array<array-key, mixed> $nodes
     *
     * @return iterable<Expr>
     */
    public function conditions(array $nodes): iterable
    {
        $aliases = [];
        $entries = array_map(static fn (mixed $node): ?Node => $node instanceof Node ? $node : null, $nodes);
        foreach (array_filter($entries, static fn (?Node $node): bool => ! $node instanceof Stmt\Nop) as $node) {
            $next = [];
            $assignment = $node instanceof Stmt\Expression ? $node->expr : null;
            if ($assignment instanceof Expr\Assign && $assignment->var instanceof Expr\Variable && is_string($assignment->var->name)) {
                $node = $assignment->expr;
                $next = [$assignment->var->name => ConditionSnapshot::normalize($node, $aliases)];
            }

            if (! $node instanceof Node || $node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
                $aliases = [];

                continue;
            }

            $condition = ConditionExtractor::extract($node);
            if ($condition instanceof Expr) {
                yield ConditionSnapshot::normalize($condition, $this->conditionAliases($node, $aliases));
            }

            $aliases = $next;
            yield from $this->nestedConditions($node);
        }
    }

    /**
     * A loop body or preparatory expression can replace an earlier snapshot before the first test.
     *
     * @param array<array-key, Expr> $aliases
     *
     * @return array<array-key, Expr>
     */
    private function conditionAliases(Node $node, array $aliases): array
    {
        return match (true) {
            $node instanceof Stmt\Do_ && StatementLists::executable($node->stmts) !== [],
            $node instanceof Stmt\For_ && ($node->init !== [] || count($node->cond) > 1) => [],
            default                                                                      => $aliases,
        };
    }

    /**
     * Descend into nested expressions after the immediate snapshot scope has ended.
     *
     * @return iterable<Expr>
     */
    private function nestedConditions(Node $node): iterable
    {
        $keys = array_fill_keys($node->getSubNodeNames(), null);
        $fields = array_replace($keys, array_intersect_key(get_object_vars($node), $keys));
        $groups = array_map(static fn (mixed $value): array => is_array($value) ? $value : [$value], $fields);

        foreach ($groups as $children) {
            yield from $this->conditions($children);
        }
    }
}
