<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\Complexity\StatementLists;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;

/**
 * Reports consecutive guard clauses that exit with the same statement.
 */
#[Rule(
    label: 'Split identical guards:',
    advice: 'Combine consecutive guards with || while preserving condition evaluation order; exits are compared by printed expression.',
)]
final class PreferCombinedGuards extends Check
{
    /**
     * Return the stable rule identifier.
     */
    #[\Override]
    public function id(): string
    {
        return 'prefer_combined_guards';
    }

    /**
     * Inspect callable bodies and their nested control structures.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        $finder = new NodeFinder;
        $lists = new StatementLists;
        foreach ($finder->findInstanceOf($file->nodes, FunctionLike::class) as $scope) {
            $statements = $scope->getStmts();
            if ($statements === null || $statements === []) {
                continue;
            }

            foreach ([$statements, ...$lists->within($scope)] as $list) {
                yield from $this->combinablePairs($list, $file);
            }
        }
    }

    /**
     * Report each pair of adjacent guards with an identical single exit.
     *
     * @param Stmt[] $statements
     *
     * @return iterable<Violation>
     */
    private function combinablePairs(array $statements, FileFacts $facts): iterable
    {
        $exitKey = new GuardExitKey(new Standard);
        $previous = null;
        $previousLine = null;
        foreach ($statements as $statement) {
            $current = $exitKey->of($statement);
            $line = $statement->getStartLine();
            if ($current !== null && $current === $previous) {
                yield new Violation(
                    rule: $this->id(),
                    file: $facts->path,
                    value: 1,
                    threshold: 0,
                    line: $line,
                    message: sprintf(
                        'Combine the consecutive guards at lines %d and %d with ||; condition evaluation order is preserved.',
                        $previousLine,
                        $line,
                    ),
                );
            }

            $previous = $current;
            $previousLine = $line;
        }
    }
}
