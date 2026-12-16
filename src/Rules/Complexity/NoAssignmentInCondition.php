<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\Usage\AssignmentSyntax;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\While_;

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
        $pending = array_map(static fn (Node $node): array => [$node, false], $nodes);
        while ($pending !== []) {
            [$node, $inside] = array_pop($pending);
            $line = $node->getStartLine();
            if ($inside && $line > 0 && AssignmentSyntax::isAssignment($node)) {
                $lines[$line] = true;
            }

            $inherited = $inside && ! $node instanceof Node\FunctionLike && ! $node instanceof Node\Stmt\ClassLike;
            foreach ($this->children($node) as $name => $child) {
                $pending[] = [$child, $inherited || ($name === 'cond' && $this->isConditionOwner($node))];
            }
        }

        ksort($lines, SORT_NUMERIC);

        return array_keys($lines);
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
