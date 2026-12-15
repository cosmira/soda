<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\Complexity\StatementLists;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

#[Rule(
    label: 'Loops that cannot repeat:',
    advice: 'Express a single pass directly, preserving the empty input case and side effects.',
)]
final class NoNonIteratingLoops extends Check
{
    /**
     * Identify the rule in configuration and reports.
     */
    public function id(): string
    {
        return 'no_non_iterating_loops';
    }

    /**
     * Loops that cannot repeat.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        $finder = new NodeFinder;
        /** @var list<Stmt\Foreach_|Stmt\For_|Stmt\While_|Stmt\Do_> $loops */
        $loops = $finder->find($file->nodes, static fn (Node $node): bool => in_array($node->getType(), [
            'Stmt_For', 'Stmt_Foreach', 'Stmt_While', 'Stmt_Do',
        ], true));
        foreach ($loops as $loop) {
            if ($loop instanceof Stmt\Do_ && $loop->cond instanceof Expr\ConstFetch && $loop->cond->name->toLowerString() === 'false') {
                continue;
            }

            if ($loop instanceof Stmt\Foreach_ && $this->isExistenceCheck($loop)) {
                continue;
            }

            if (! StatementLists::doesEndWithExit($loop->stmts)) {
                continue;
            }

            $jump = $finder->findFirst($loop->stmts, static fn (Node $node): bool => $node instanceof Stmt\Continue_ || $node instanceof Stmt\Goto_);
            if ($jump instanceof Node) {
                continue;
            }

            yield new Violation(
                rule: $this->id(), file: $file->path, value: 1, threshold: 0,
                line: $loop->getStartLine(),
                message: 'Every path exits on the first pass. Express the single operation directly and preserve the empty case.',
            );
        }
    }

    /**
     * Starting a lazy iterable can be the entire operation.
     */
    private function isExistenceCheck(Stmt\Foreach_ $loop): bool
    {
        if (count($loop->stmts) !== 1) {
            return false;
        }

        $statement = $loop->stmts[array_key_first($loop->stmts)];
        if ($statement instanceof Stmt\Break_) {
            return ! $statement->num instanceof Node;
        }

        return $statement instanceof Stmt\Return_ && $statement->expr instanceof Expr\ConstFetch
            && in_array($statement->expr->name->toLowerString(), ['true', 'false'], true);
    }
}
