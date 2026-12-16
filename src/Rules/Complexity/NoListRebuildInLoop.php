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

/**
 * Reports a growing list copied on each iteration to append one item.
 */
#[Rule(
    label: 'Lists rebuilt in loops:',
    advice: 'Append one value with [] instead of copying the accumulated list.',
)]
final class NoListRebuildInLoop extends Check
{
    /**
     * Identify repeated list copies in reports.
     */
    public function id(): string
    {
        return 'no_list_rebuild_in_loop';
    }

    /**
     * Only adjacent initialization and iteration establish the initial keys.
     *
     * @return iterable<Violation>
     */
    public function checkFile(FileFacts $file): iterable
    {
        $finder = new NodeFinder;
        $references = $this->references($file);
        $owners = $finder->find($file->nodes, static fn (Node $node): bool => property_exists($node, 'stmts'));
        foreach ([$file->nodes, ...array_column($owners, 'stmts')] as $body) {
            if (! is_array($body)) {
                continue;
            }

            $previous = null;
            foreach (StatementLists::executable($body) as $statement) {
                if ($previous instanceof Stmt\Expression && in_array($statement->getType(), ['Stmt_For', 'Stmt_Foreach', 'Stmt_While', 'Stmt_Do'], true)) {
                    yield from $this->checkLoop($previous, $statement, $file->path, $references);
                }

                $previous = $statement;
            }
        }
    }

    /**
     * Check the entire loop, including headers and writes after the copy.
     *
     * @param array<string, int> $references
     *
     * @return iterable<Violation>
     */
    private function checkLoop(Stmt\Expression $initial, Node $loop, string $path, array $references): iterable
    {
        $name = $this->listName($initial);
        if ($name === null || ($references[$name] ?? PHP_INT_MAX) < $initial->getStartFilePos()) {
            return;
        }

        /** @var Stmt\For_|Stmt\Foreach_|Stmt\While_|Stmt\Do_ $loop */
        $body = StatementLists::executable($loop->stmts);
        $last = end($body);
        $continues = $last instanceof Stmt\Continue_ && ! $last->num instanceof Node;
        if ($this->isFalseCondition($loop) || (! $continues && StatementLists::doesEndWithExit($body))) {
            return;
        }

        $statements = array_merge($loop->stmts, ...(new StatementLists)->within($loop));
        $copies = array_filter($statements, fn (Node $statement): bool => $this->isCopy($statement, $name));
        if ($copies === [] || $this->hasOtherUse($loop, $name, count($copies))) {
            return;
        }

        foreach ($copies as $copy) {
            yield new Violation($this->id(), $path, 1, 0, line: $copy->getStartLine(),
                message: sprintf('Append with $%s[] to avoid copying the growing list on every iteration.', $name));
        }
    }

    /**
     * Unpacking or explicit keys can change the next integer offset.
     */
    private function listName(Stmt\Expression $statement): ?string
    {
        $initial = $statement->expr;
        if (! $initial instanceof Expr\Assign || ! $initial->var instanceof Expr\Variable || ! $initial->expr instanceof Expr\Array_) {
            return null;
        }

        foreach ($initial->expr->items as $item) {
            if ($item->key !== null || $item->unpack || $item->byRef) {
                return null;
            }
        }

        return is_string($initial->var->name) ? $initial->var->name : null;
    }

    /**
     * A keyed element or a second spread is not a single append.
     */
    private function isCopy(Node $statement, string $name): bool
    {
        $copy = $statement instanceof Stmt\Expression ? $statement->expr : null;
        if (! $copy instanceof Expr\Assign || ! $copy->var instanceof Expr\Variable || $copy->var->name !== $name) {
            return false;
        }

        return $copy->expr instanceof Expr\Array_ && $this->isSingleAppend($copy->expr, $name);
    }

    /**
     * The spread must consume the entire old list before the new element.
     */
    private function isSingleAppend(Expr\Array_ $array, string $name): bool
    {
        if (count($array->items) !== 2) {
            return false;
        }

        [$first, $last] = array_values($array->items);

        return $first->unpack && $first->value instanceof Expr\Variable && $first->value->name === $name
            && $last->key === null && ! $last->unpack && ! $last->byRef;
    }

    /**
     * Resetting an array does not break an existing reference to its variable.
     *
     * @return array<string, int>
     */
    private function references(FileFacts $file): array
    {
        $finder = new NodeFinder;
        $sources = $finder->find($file->nodes, static fn (Node $node): bool => $node->getType() === 'Expr_AssignRef'
            || (get_object_vars($node)['byRef'] ?? false) === true);
        $references = [];
        foreach ($finder->findInstanceOf($sources, Expr\Variable::class) as $variable) {
            if (is_string($variable->name)) {
                $references[$variable->name] ??= $variable->getStartFilePos();
            }
        }

        return $references;
    }

    /**
     * A false continuation test admits at most one pass.
     */
    private function isFalseCondition(Node $loop): bool
    {
        if ($loop->getType() === 'Stmt_Foreach') {
            return false;
        }

        /** @var Stmt\For_|Stmt\While_|Stmt\Do_ $loop */
        $condition = $loop->cond;
        if (is_array($condition)) {
            $condition = end($condition);
        }

        return $condition instanceof Expr\ConstFetch && $condition->name->toLowerString() === 'false';
    }

    /**
     * Every matched statement accounts for exactly two occurrences, the target and spread.
     */
    private function hasOtherUse(Node $loop, string $name, int $copies): bool
    {
        $uses = (new NodeFinder)->find($loop, static function (Node $node) use ($name): bool {
            if ($node instanceof Expr\Variable) {
                return ! is_string($node->name) || $node->name === $name || $node->name === 'GLOBALS';
            }

            if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
                return $node->name->toLowerString() === 'extract';
            }

            return in_array($node->getType(), ['Expr_Eval', 'Expr_Include', 'Stmt_Goto'], true);
        });

        return count($uses) !== 2 * $copies;
    }
}
