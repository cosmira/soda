<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\Usage\AssignmentSyntax;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node;
use PhpParser\NodeFinder;

/**
 * Rejects direct chains of ordinary, reference or compound assignment expressions.
 */
#[Rule(
    label: 'Chained assignments:',
    advice: 'Use separate assignments without duplicating evaluation or changing reference semantics.',
)]
final class NoChainedAssignments extends Check
{
    /**
     * Identify this assignment-chain policy in configuration and reports.
     */
    public function id(): string
    {
        return 'no_chained_assignments';
    }

    /**
     * Report the outermost assignment of each direct chain once.
     */
    public function checkFile(FileFacts $file): iterable
    {
        $nested = [];
        $roots = (new NodeFinder)->find($file->nodes, static function (Node $node) use (&$nested): bool {
            if (! AssignmentSyntax::isAssignment($node) || ! AssignmentSyntax::isAssignment($node->expr)) {
                return false;
            }

            $nested[spl_object_id($node->expr)] = true;

            return ! array_key_exists(spl_object_id($node), $nested);
        });

        foreach ($roots as $assignment) {
            yield new Violation(
                rule: $this->id(), file: $file->path, value: 1, threshold: 0,
                line: $assignment->getStartLine(),
                message: 'Chained assignments are forbidden. Write separate assignments, preserving right-to-left evaluation, single evaluation of the value and reference semantics.',
            );
        }
    }
}
