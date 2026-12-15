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
        $loops = $finder->find($file->nodes, static fn (Node $node): bool => $node instanceof Stmt\Foreach_
            || $node instanceof Stmt\For_ || $node instanceof Stmt\While_ || $node instanceof Stmt\Do_);
        foreach ($loops as $loop) {
            if ($loop instanceof Stmt\Do_ && $loop->cond instanceof Expr\ConstFetch && $loop->cond->name->toLowerString() === 'false') {
                continue;
            }

            $body = get_object_vars($loop)['stmts'];
            if (! StatementLists::doesEndWithExit($body)) {
                continue;
            }

            $jump = $finder->findFirst($body, static fn (Node $node): bool => $node instanceof Stmt\Continue_ || $node instanceof Stmt\Goto_);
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
}
