<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Complexity;

use Cosmira\Soda\Analysis\FactVisitor;
use PhpParser\Node;
use PhpParser\Node\Stmt\Else_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\If_;

/**
 * Collects alternatives that follow a proven unconditional exit.
 *
 * @phpstan-type ElseBranch array{line: int, kind: 'else'|'elseif'}
 *
 * @internal
 */
final class ElseBranchVisitor extends FactVisitor
{
    /**
     * Source locations of else branches found during traversal.
     *
     * @var list<ElseBranch>
     */
    private array $occurrences = [];

    /**
     * Each nested if tracks whether all preceding branches exit.
     *
     * @var list<bool>
     */
    private array $exits = [];

    /**
     * The first fallthrough makes every later alternative in this chain necessary.
     */
    #[\Override]
    protected function doEnterNode(Node $node): void
    {
        if ($node instanceof If_) {
            $hasAlternative = $node->elseifs !== [] || $node->else instanceof Else_;
            $this->exits[] = $hasAlternative && StatementLists::doesEndWithExit($node->stmts);

            return;
        }

        if ((! $node instanceof Else_ && ! $node instanceof ElseIf_) || ! end($this->exits)) {
            return;
        }

        if ($node instanceof ElseIf_) {
            array_pop($this->exits);
            $this->exits[] = StatementLists::doesEndWithExit($node->stmts);
        }

        $this->occurrences[] = ['line' => $node->getStartLine(), 'kind' => $node instanceof ElseIf_ ? 'elseif' : 'else'];
    }

    /**
     * Nested conditions must leave the enclosing chain’s exit status intact.
     */
    #[\Override]
    protected function doLeaveNode(Node $node): void
    {
        if ($node instanceof If_) {
            array_pop($this->exits);
        }
    }

    /**
     * Return recorded else branches with their source locations.
     *
     * @return list<ElseBranch>
     */
    public function occurrences(): array
    {
        return $this->occurrences;
    }
}
