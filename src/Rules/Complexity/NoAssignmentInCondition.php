<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\ConditionExtractor;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\Usage\AssignmentSyntax;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node;

/**
 * Forbids assignments inside control-flow conditions.
 *
 * @example soda.php: `new NoAssignmentInCondition()`
 */
#[Rule(
    label: 'Assignments inside conditions:',
    advice: 'Assign first, then make the condition a pure question with no hidden state change.',
    section: 'structural',
)]
final class NoAssignmentInCondition extends Check
{
    /**
     * Diagnostic text reported for every assignment found inside a condition.
     */
    private const MESSAGE = 'Assignment inside condition is forbidden. Assign first, then test the value.';

    /**
     * Return the stable rule identifier used in configuration and reports.
     */
    #[\Override]
    public function id(): string
    {
        return 'no_assignment_in_condition';
    }

    /**
     * Evaluate this rule using the already collected file facts.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        foreach ($this->assignmentLines($file->nodes) as $line) {
            yield new Violation(rule: $this->id(), file: $file->path, value: 1, threshold: 0, line: $line, message: self::MESSAGE);
        }
    }

    /**
     * Locate assignments embedded in control-flow conditions throughout the syntax tree.
     *
     * @param Node[] $nodes
     *
     * @return list<positive-int>
     */
    private function assignmentLines(array $nodes): array
    {
        $lines = [];
        foreach ($nodes as $node) {
            $this->collectLines($node, null, $lines);
        }

        ksort($lines, SORT_NUMERIC);

        return array_keys($lines);
    }

    /**
     * A nested callable has its own conditions even when declared inside a test.
     *
     * @param array<positive-int, true> $lines
     */
    private function collectLines(Node $node, ?Node\Expr $condition, array &$lines): void
    {
        if ($condition instanceof Node\Expr && AssignmentSyntax::isAssignment($node)) {
            $line = $node->getStartLine();
            if ($line > 0) {
                $lines[$line] = true;
            }
        }

        $outer = $node instanceof Node\FunctionLike || $node instanceof Node\Stmt\ClassLike ? null : $condition;
        $test = ConditionExtractor::extract($node);
        foreach ($this->children($node) as $child) {
            $this->collectLines($child, $child === $test ? $test : $outer, $lines);
        }
    }

    /**
     * Follow syntax edges only, excluding parent attributes and scalar fields.
     *
     * @return list<Node>
     */
    private function children(Node $node): array
    {
        $children = [];
        $properties = get_object_vars($node);
        foreach ($node->getSubNodeNames() as $key) {
            $value = $properties[$key];
            foreach (is_array($value) ? $value : [$value] as $child) {
                if (! $child instanceof Node || $this->isLeaf($child)) {
                    continue;
                }

                $children[] = $child;
            }
        }

        return $children;
    }

    /**
     * A variable variable can evaluate an assignment while resolving its name.
     */
    private function isLeaf(Node $node): bool
    {
        return $node instanceof Node\Identifier || $node instanceof Node\Name
            || ($node instanceof Node\Expr\Variable && is_string($node->name));
    }
}
