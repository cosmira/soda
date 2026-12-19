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
use PhpParser\NodeFinder;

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
        foreach ((new NodeFinder)->find($nodes, AssignmentSyntax::isAssignment(...)) as $assignment) {
            $line = $assignment->getStartLine();
            if ($line > 0 && $this->isInCondition($assignment)) {
                $lines[$line] = true;
            }
        }

        ksort($lines, SORT_NUMERIC);

        return array_keys($lines);
    }

    /**
     * A ternary branch can belong to an outer test, but a nested callable owns its body.
     */
    private function isInCondition(Node $assignment): bool
    {
        $node = $assignment;
        while (! $node instanceof Node\FunctionLike && ! $node instanceof Node\Stmt\ClassLike) {
            $attributes = $node->getAttributes();
            if (! (($attributes['parent'] ?? null) instanceof Node)) {
                return false;
            }

            $parent = $attributes['parent'];
            if (ConditionExtractor::extract($parent) === $node) {
                return true;
            }

            $node = $parent;
        }

        return false;
    }
}
