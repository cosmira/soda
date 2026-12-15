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
    advice: 'Check whether the loop should repeat. Preserve lazy iteration, the empty case and side effects.',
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

            $statements = array_merge($loop->stmts, ...(new StatementLists)->within($loop));
            if ($this->hasJump($statements)) {
                continue;
            }

            yield new Violation(
                rule: $this->id(), file: $file->path, value: 1, threshold: 0,
                line: $loop->getStartLine(),
                message: $this->advice($loop),
            );
        }
    }

    /**
     * Only a counted loop can have an unreachable update expression.
     */
    private function advice(Node $loop): string
    {
        return match ($loop->getType()) {
            'Stmt_For'     => 'Every path exits on the first pass. Any update expression is unreachable. Check whether the loop should retry.',
            'Stmt_Foreach' => 'Every path exits on the first pass. Keep foreach if reading just one item from a lazy iterable is intentional.',
            default        => 'Every path exits on the first pass. Express the single operation directly and preserve the empty case.',
        };
    }

    /**
     * A jump in a nested callable cannot change the enclosing iteration.
     *
     * @param Node[] $statements
     */
    private function hasJump(array $statements): bool
    {
        foreach ($statements as $statement) {
            if ($statement instanceof Stmt\Continue_ || $statement instanceof Stmt\Goto_) {
                return true;
            }
        }

        return false;
    }

    /**
     * Starting a lazy iterable can be the entire operation.
     */
    private function isExistenceCheck(Stmt\Foreach_ $loop): bool
    {
        $statements = StatementLists::executable($loop->stmts);
        if (count($statements) !== 1) {
            return false;
        }

        $statement = reset($statements);
        if ($statement instanceof Stmt\Break_) {
            return ! $statement->num instanceof Node;
        }

        return $statement instanceof Stmt\Return_ && $statement->expr instanceof Expr\ConstFetch
            && in_array($statement->expr->name->toLowerString(), ['true', 'false'], true);
    }
}
