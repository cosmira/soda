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
        $literals = new LiteralDispatch;
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, Stmt\If_::class) as $branch) {
            if ($branch->elseifs !== []) {
                continue;
            }

            $positive = $this->tryBooleanReturn($this->singleStatement($branch->stmts), $literals);
            if ($positive === null) {
                continue;
            }

            if ($this->tryFallbackValue($branch, $file, $literals) !== ! $positive) {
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
    private function tryBooleanReturn(mixed $statement, LiteralDispatch $literals): ?bool
    {
        return match ($statement instanceof Stmt\Return_ ? $literals->literal($statement->expr) : null) {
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
    private function singleStatement(array $statements): ?Stmt
    {
        $body = StatementLists::executable($statements);

        return count($body) === 1 ? $body[0] : null;
    }

    /**
     * An adjacent return must belong to the same statement list, never an enclosing scope.
     */
    private function tryFallbackValue(Stmt\If_ $branch, FileFacts $file, LiteralDispatch $literals): ?bool
    {
        if ($branch->else instanceof Stmt\Else_) {
            return $this->tryBooleanReturn($this->singleStatement($branch->else->stmts), $literals);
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

            return $this->tryBooleanReturn($statements[$next] ?? null, $literals);
        }

        return null;
    }
}
