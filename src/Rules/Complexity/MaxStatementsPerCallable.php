<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\AnonymousClassBoundary;
use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\Complexity\StatementLists;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use InvalidArgumentException;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\PropertyHook;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Limits executable statements per lexical callable independently of source formatting.
 */
#[Rule(
    label: 'Executable statements per callable:',
    advice: 'Name a cohesive step when it clarifies the operation; do not extract forwarding methods solely to lower the count.',
    default: 20,
)]
final class MaxStatementsPerCallable extends Check
{
    /**
     * Set the maximum statement count; zero accepts only empty callable bodies.
     */
    public function __construct(
        /**
         * Maximum number of executable statements accepted within one callable.
         */
        private readonly int $limit = 20,
    ) {
        throw_if($limit < 0, InvalidArgumentException::class, 'Statement limit must be non-negative.');
    }

    /**
     * Identify this metric in diagnostics and configuration.
     */
    public function id(): string
    {
        return 'max_statements_per_callable';
    }

    /**
     * Evaluate methods, named functions, closures and arrow functions separately.
     */
    public function checkFile(FileFacts $file): iterable
    {
        $lists = new StatementLists;
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, FunctionLike::class) as $callable) {
            $statements = $callable instanceof PropertyHook ? $callable->body : $callable->getStmts();
            if ($statements === null) {
                continue;
            }

            $count = is_array($statements) ? $this->statementCount($statements) : 1;
            foreach ($lists->within($callable) as $body) {
                $count += $this->statementCount($body);
            }

            if ($count <= $this->limit) {
                continue;
            }

            $name = $this->callableName($callable);
            $owner = strstr($name, '::', true);

            yield new Violation(
                rule: $this->id(), file: $file->path, value: $count, threshold: $this->limit,
                method: $name, class: $owner === false ? null : $owner,
                line: $callable->getStartLine(),
                message: 'Callable contains too many executable statements. Name a cohesive step when it clarifies the operation; formatting does not reduce this count.',
            );
        }
    }

    /**
     * Bare blocks group statements and labels mark jump targets. Neither adds an instruction.
     *
     * @param Stmt[] $statements
     */
    private function statementCount(array $statements): int
    {
        return count(array_filter($statements, static fn (Stmt $statement): bool => ! $statement instanceof FunctionLike
            && ! $statement instanceof Stmt\ClassLike
            && ! in_array($statement->getType(), ['Stmt_Nop', 'Stmt_Block', 'Stmt_Label'], true)));
    }

    /**
     * Preserve resolved names and use source locations to distinguish anonymous callables.
     */
    private function callableName(FunctionLike $node): string
    {
        if ($node instanceof Stmt\ClassMethod && (! $node->getAttribute('parent') instanceof Stmt\ClassLike || AnonymousClassBoundary::isDirectMember($node))) {
            return '{anonymous-class}::'.$node->name->toString();
        }

        if ($node instanceof Stmt\Function_ || $node instanceof Stmt\ClassMethod) {
            return CallableIdentity::name($node);
        }

        $kind = $node instanceof PropertyHook ? $node->name->toLowerString() : 'closure';

        return '{'.$kind.'@'.$node->getStartLine().'}';
    }
}
