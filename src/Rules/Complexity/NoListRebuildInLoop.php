<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\Complexity\StatementLists;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\Usage\LocalReturns;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Reports a growing list copied on each iteration to append entries.
 */
#[Rule(
    label: 'Lists rebuilt in loops:',
    advice: 'Use [] for a single value or array_push for a batch of list entries.',
)]
final class NoListRebuildInLoop extends Check
{
    use ControlExits;
    use LocalReturns;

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
        $owners = $finder->find($file->nodes, static fn (Node $node): bool => property_exists($node, 'stmts'));
        foreach ([$file->nodes, ...array_column($owners, 'stmts')] as $body) {
            if (! is_array($body)) {
                continue;
            }

            $previous = null;
            foreach (StatementLists::executable($body) as $statement) {
                if ($previous instanceof Stmt\Expression && in_array($statement->getType(), ['Stmt_For', 'Stmt_Foreach', 'Stmt_While', 'Stmt_Do'], true)) {
                    yield from $this->checkLoop($previous, $statement, $file);
                }

                $previous = $statement;
            }
        }
    }

    /**
     * Check the entire loop, including headers and writes after the copy.
     *
     * @return iterable<Violation>
     */
    private function checkLoop(Stmt\Expression $initial, Node $loop, FileFacts $file): iterable
    {
        $name = $this->listName($initial);
        if ($name === null) {
            return;
        }

        /** @var Stmt\For_|Stmt\Foreach_|Stmt\While_|Stmt\Do_ $loop */
        if ($this->isFalseCondition($loop)) {
            return;
        }

        $copies = $this->repeatedCopies($loop, $name);
        if ($copies === [] || $this->hasOtherUse($loop, $name, count($copies)) || $this->hasAlias($file, $initial, $name)) {
            return;
        }

        foreach ($copies as $copy) {
            yield new Violation($this->id(), $file->path, 1, 0, line: $copy->getStartLine(),
                message: sprintf('Append to $%s with [] for one value or array_push for a list instead of copying previous entries.', $name));
        }
    }

    /**
     * A continuation in a sibling branch cannot repeat a copy followed by a break.
     *
     * @param Stmt\For_|Stmt\Foreach_|Stmt\While_|Stmt\Do_ $loop
     *
     * @return list<Stmt>
     */
    private function repeatedCopies(Node $loop, string $name): array
    {
        $copies = [];
        $exits = self::doesExitLoop($loop, $loop->stmts);
        $bodies = [$loop->stmts, ...(new StatementLists)->within($loop)];
        $jumps = self::continuations($loop, array_merge(...$bodies));
        foreach ($bodies as $body) {
            $last = end($body);
            if (! $last instanceof Stmt) {
                continue;
            }

            $matches = array_filter($body, fn (Stmt $statement): bool => $this->isCopy($statement, $name));
            if ($matches === []) {
                continue;
            }

            if ($exits || self::doesExitLoop($loop, $body)) {
                $start = end($matches)->getEndFilePos();
                $end = $last->getEndFilePos();
                if ($jumps === null || array_filter($jumps, static fn (int $offset): bool => $offset > $start && $offset <= $end) === []) {
                    continue;
                }
            }

            array_push($copies, ...array_values($matches));
        }

        return $copies;
    }

    /**
     * Unpacking or explicit keys can change the next integer offset.
     */
    private function listName(Stmt\Expression $statement): ?string
    {
        $initial = $statement->expr;
        if (! $initial instanceof Expr\Assign || ! $initial->expr instanceof Expr\Array_) {
            return null;
        }

        foreach ($initial->expr->items as $item) {
            if ($item->key !== null || $item->unpack || $item->byRef) {
                return null;
            }
        }

        return self::localName($initial->var);
    }

    /**
     * Only a direct reassignment can be replaced by an append.
     */
    private function isCopy(Node $statement, string $name): bool
    {
        $copy = $statement instanceof Stmt\Expression ? $statement->expr : null;
        if (! $copy instanceof Expr\Assign || ! $copy->var instanceof Expr\Variable || $copy->var->name !== $name) {
            return false;
        }

        return $copy->expr instanceof Expr\Array_ && $this->isAppend($copy->expr, $name);
    }

    /**
     * The spread must consume the entire old list before the new element.
     */
    private function isAppend(Expr\Array_ $array, string $name): bool
    {
        if (count($array->items) !== 2) {
            return false;
        }

        $items = $array->items;
        $first = reset($items);
        $last = end($items);

        return $first->unpack && $first->value instanceof Expr\Variable && $first->value->name === $name
            && $last->key === null && ! $last->byRef && (! $last->unpack || self::isListCall($last->value));
    }

    /**
     * Resetting an array does not break an existing reference to its variable.
     */
    private function hasAlias(FileFacts $file, Node $initial, string $name): bool
    {
        $scope = self::enclosingScope($initial);
        $nodes = $scope instanceof Node ? get_object_vars($scope) : $file->nodes;
        foreach (self::localNodes($nodes) as $node) {
            if ($node->getStartFilePos() >= $initial->getStartFilePos()) {
                continue;
            }

            if (self::hasReference([$node], [$name]) || $this->isSharedBinding($node, $name)) {
                return true;
            }
        }

        return false;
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
        $uses = array_filter(self::localNodes([$loop]), static function (Node $node) use ($name): bool {
            $variable = self::capturedVariable($node) ?? $node;
            if ($variable instanceof Expr\Variable) {
                return ! is_string($variable->name) || $variable->name === $name || $variable->name === 'GLOBALS';
            }

            return self::isExtract($node) || in_array($node->getType(), ['Expr_Eval', 'Expr_Include', 'Stmt_Goto'], true);
        });

        return count($uses) !== 2 * $copies;
    }
}
