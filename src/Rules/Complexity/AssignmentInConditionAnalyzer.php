<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\Usage\AssignmentSyntax;
use PhpParser\Node;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\While_;

/**
 * Finds assignments hidden inside control-flow conditions.
 *
 * @phpstan-type AssignmentCondition array{line: positive-int}
 *
 * @internal
 */
final readonly class AssignmentInConditionAnalyzer
{
    /**
     * Locate assignments embedded in control-flow conditions throughout the syntax tree.
     *
     * @param Node[] $nodes
     *
     * @return list<AssignmentCondition>
     */
    public function analyze(array $nodes): array
    {
        $lines = [];
        $pending = array_map(static fn (Node $node): array => [$node, false], $nodes);
        while ($pending !== []) {
            [$node, $inside] = array_pop($pending);
            $line = $node->getStartLine();
            if ($inside && $line > 0 && AssignmentSyntax::isAssignment($node)) {
                $lines[$line] = ['line' => $line];
            }

            $inherited = $inside && ! $node instanceof Node\FunctionLike && ! $node instanceof Node\Stmt\ClassLike;
            foreach ($this->children($node) as $name => $child) {
                $pending[] = [$child, $inherited || ($name === 'cond' && $this->isConditionOwner($node))];
            }
        }

        ksort($lines, SORT_NUMERIC);

        return array_values($lines);
    }

    /**
     * Keep the field name so only the condition of a loop starts a test.
     *
     * @return iterable<string, Node>
     */
    private function children(Node $node): iterable
    {
        $properties = get_object_vars($node);
        foreach ($node->getSubNodeNames() as $name) {
            $value = $properties[$name];
            foreach (is_array($value) ? $value : [$value] as $child) {
                if ($child instanceof Node) {
                    yield $name => $child;
                }
            }
        }
    }

    /**
     * Switch and match selectors do not test a condition for truth.
     */
    private function isConditionOwner(Node $node): bool
    {
        return $node instanceof If_ || $node instanceof ElseIf_ || $node instanceof While_
            || $node instanceof Do_ || $node instanceof For_ || $node instanceof Ternary;
    }
}
