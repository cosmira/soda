<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Complexity;

use Cosmira\Soda\Analysis\ConditionExtractor;
use Cosmira\Soda\Analysis\Usage\ParameterWriteTargets;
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
        foreach (array_filter($entries, static fn (?Node $node): bool => $node?->getType() !== 'Stmt_Nop') as $node) {
            $next = [];
            $assignment = $node instanceof Stmt\Expression ? $node->expr : null;
            if ($assignment instanceof Expr\Assign && $assignment->var instanceof Expr\Variable) {
                $name = array_key_first(ParameterWriteTargets::bindings($assignment->var));
                if ($name !== null) {
                    $node = $assignment->expr;
                    $next = [$name => ConditionSnapshot::normalize($node, $aliases)];
                }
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
     * A snapshot must still describe the test after loop preparation and between iterations.
     *
     * @param array<array-key, Expr> $aliases
     *
     * @return array<array-key, Expr>
     */
    private function conditionAliases(Node $node, array $aliases): array
    {
        return match (true) {
            $node instanceof Stmt\Do_    => StatementLists::executable($node->stmts) === [] ? $aliases : [],
            $node instanceof Stmt\For_   => $node->init === [] && count($node->cond) === 1 && $this->canReuseSnapshot($node) ? $aliases : [],
            $node instanceof Stmt\While_ => $this->canReuseSnapshot($node) ? $aliases : [],
            default                      => $aliases,
        };
    }

    /**
     * Empty iterations preserve state; a direct break or return skips the next test entirely.
     */
    private function canReuseSnapshot(Stmt\While_|Stmt\For_ $loop): bool
    {
        $body = StatementLists::executable($loop->stmts);
        if ($body === []) {
            return ! $loop instanceof Stmt\For_ || $loop->loop === [];
        }

        return count($body) === 1 && in_array($body[0]->getType(), ['Stmt_Break', 'Stmt_Return'], true);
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
