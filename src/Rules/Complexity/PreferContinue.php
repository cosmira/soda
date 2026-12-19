<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\Complexity\StatementLists;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Else_;
use PhpParser\NodeFinder;

/**
 * Reports trailing loop conditions that add a level around nested control flow.
 */
#[Rule(
    label: 'Loops ending in a wrapped remainder:',
    advice: 'Flatten nested control flow behind a trailing condition; preserve preceding work and accept flat positive branches.',
)]
final class PreferContinue extends Check
{
    use ControlExits;

    /**
     * Return the stable rule identifier.
     */
    #[\Override]
    public function id(): string
    {
        return 'prefer_continue';
    }

    /**
     * Report trailing if statements whose negated guard can end the iteration early.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        /** @var list<Stmt\Foreach_|Stmt\For_|Stmt\While_|Stmt\Do_> $loops */
        $loops = (new NodeFinder)->find($file->nodes, static fn (Node $node): bool => in_array($node->getType(), [
            'Stmt_For', 'Stmt_Foreach', 'Stmt_While', 'Stmt_Do',
        ], true));
        foreach ($loops as $loop) {
            $statements = StatementLists::executable($loop->stmts);
            $last = end($statements);
            if (! $last instanceof Stmt\If_) {
                continue;
            }

            if ($last->else instanceof Else_ || $last->elseifs !== []) {
                continue;
            }

            if (StatementLists::doesEndWithExit($last->stmts) || ! $this->hasNestedControlFlow($last) || $this->doesEndWithTerminalSwitch($last)) {
                continue;
            }

            yield new Violation(
                rule: $this->id(),
                file: $file->path,
                value: 1,
                threshold: 0,
                line: $last->getStartLine(),
                message: sprintf(
                    'Negate the condition at line %d and continue; keep preceding statements in place and the remaining iteration path unindented.',
                    $last->getStartLine(),
                ),
            );
        }
    }

    /**
     * With a default, every entry reaches the last case unless it exits or jumps.
     */
    private function doesEndWithTerminalSwitch(Stmt\If_ $branch): bool
    {
        $body = StatementLists::executable($branch->stmts);
        $switch = end($body);
        if (! $switch instanceof Stmt\Switch_) {
            return false;
        }

        $cases = $switch->cases;
        if (! in_array(null, array_column($cases, 'cond'), true)) {
            return false;
        }

        /** @var non-empty-list<Stmt\Case_> $cases A default label guarantees at least one case. */
        $last = end($cases);
        if (! StatementLists::doesEndWithExit($last->stmts)) {
            return false;
        }

        /** @var list<Stmt\Break_|Stmt\Continue_> $jumps */
        $jumps = (new NodeFinder)->find($cases, self::isJump(...));
        $targets = array_map(self::jumpTarget(...), $jumps);

        return array_filter($targets, static fn (?Node $target): bool => in_array($target, [$switch, null], true)) === [];
    }

    /**
     * Flat work needs no guard; ambiguous jumps and finally blocks stay untouched.
     */
    private function hasNestedControlFlow(Stmt\If_ $branch): bool
    {
        $nested = false;
        $statements = array_merge($branch->stmts, ...(new StatementLists)->within($branch));
        foreach ($statements as $node) {
            if ($node instanceof Stmt\Goto_ || ($node instanceof Stmt\TryCatch && $node->finally instanceof Stmt\Finally_)) {
                return false;
            }

            $nested = $nested || in_array($node->getType(), [
                'Stmt_If', 'Stmt_For', 'Stmt_Foreach', 'Stmt_While', 'Stmt_Do', 'Stmt_Switch', 'Stmt_TryCatch',
            ], true);
        }

        return $nested;
    }
}
