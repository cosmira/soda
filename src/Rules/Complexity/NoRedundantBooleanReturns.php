<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\Complexity\StatementLists;
use Cosmira\Soda\Analysis\Control\LiteralDispatch;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

#[Rule(
    label: 'Redundant boolean return branches:',
    advice: 'Return the condition as bool or its negation once; preserve branch effects and lexical boundaries.',
)]
final class NoRedundantBooleanReturns extends Check
{
    /**
     * Collapse opposite literal returns only when neither branch performs additional work.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, Stmt\If_::class) as $branch) {
            if ($branch->elseifs !== []) {
                continue;
            }

            $positive = $this->tryBooleanReturn($this->singleReturn($branch->stmts));
            if ($positive === null) {
                continue;
            }

            $negative = $this->tryBooleanReturn($this->fallback($branch, $file));
            if ($negative === null || $positive === $negative) {
                continue;
            }

            $replacement = $positive ? 'return (bool) (condition)' : 'return ! (condition)';
            yield new Violation(
                rule: $this->id(), file: $file->path, value: 1, threshold: 0,
                line: $branch->getStartLine(),
                message: 'Boolean return branches restate the condition. Use '.$replacement.'; evaluate the condition once and keep boolean conversion unless its result is known to be bool.',
            );
        }
    }

    /**
     * Return the stable identifier used in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_redundant_boolean_returns';
    }

    /**
     * PHP boolean literals are case insensitive; qualified application constants are distinct.
     */
    private function tryBooleanReturn(?Stmt\Return_ $return): ?bool
    {
        $expression = $return?->expr;
        if (! $expression instanceof Expr\ConstFetch) {
            return null;
        }

        return match ((new LiteralDispatch)->literal($expression)) {
            'true'  => true,
            'false' => false,
            default => null,
        };
    }

    /**
     * Any additional statement prevents treating the branch as just a boolean result.
     *
     * @param Stmt[] $statements
     */
    private function singleReturn(array $statements): ?Stmt\Return_
    {
        $body = StatementLists::executable($statements);

        return count($body) === 1 && $body[0] instanceof Stmt\Return_ ? $body[0] : null;
    }

    /**
     * An adjacent return must belong to the same statement list, never an enclosing scope.
     */
    private function fallback(Stmt\If_ $branch, FileFacts $file): ?Stmt\Return_
    {
        if ($branch->else instanceof Stmt\Else_) {
            return $this->singleReturn($branch->else->stmts);
        }

        $attributes = $branch->getAttributes();
        $lists = ($attributes['parent'] ?? null) instanceof Node ? get_object_vars($attributes['parent']) : [$file->nodes];
        foreach (array_filter($lists, is_array(...)) as $statements) {
            $statements = array_values($statements);
            $position = array_search($branch, $statements, true);
            if (! is_int($position)) {
                continue;
            }

            $next = $position + 1;
            while (($statements[$next] ?? null) instanceof Stmt\Nop) {
                $next++;
            }

            return ($statements[$next] ?? null) instanceof Stmt\Return_ ? $statements[$next] : null;
        }

        return null;
    }
}
