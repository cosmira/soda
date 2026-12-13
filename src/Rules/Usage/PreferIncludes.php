<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;

/**
 * Reports strpos comparisons that ask the substring question.
 */
#[Rule(
    label: 'Position checks for substrings:',
    advice: 'Check whether position zero counts as a match before replacing a position test.',
)]
final class PreferIncludes extends Check
{
    /**
     * Return the stable rule identifier.
     */
    #[\Override]
    public function id(): string
    {
        return 'prefer_includes';
    }

    /**
     * Report comparisons of strpos results with false.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $facts): iterable
    {
        $comparisons = (new NodeFinder)->find($facts->nodes, static fn ($node): bool => $node instanceof BinaryOp\Identical
            || $node instanceof BinaryOp\NotIdentical
            || $node instanceof BinaryOp\Equal
            || $node instanceof BinaryOp\NotEqual);
        foreach ($comparisons as $comparison) {
            assert($comparison instanceof BinaryOp);
            if (! $this->isMembershipCheck($comparison)) {
                continue;
            }

            yield new Violation(
                rule: $this->id(),
                file: $facts->path,
                value: 1,
                threshold: 0,
                line: $comparison->getStartLine(),
                message: $this->advice($comparison),
            );
        }
    }

    /**
     * A loose comparison treats position zero as absence. An offset restricts the search.
     */
    private function isMembershipCheck(BinaryOp $comparison): bool
    {
        return ($this->isFalse($comparison->left) && $this->isFullSearch($comparison->right))
            || ($this->isFalse($comparison->right) && $this->isFullSearch($comparison->left));
    }

    /**
     * Report whether the expression is the false constant.
     */
    private function isFalse(Expr $expression): bool
    {
        return $expression instanceof ConstFetch && $expression->name->toLowerString() === 'false';
    }

    /**
     * Unpacking can supply an offset even when two arguments appear in the source.
     */
    private function isFullSearch(Expr $call): bool
    {
        if (! $call instanceof FuncCall || ! $call->name instanceof Name || $call->name->toLowerString() !== 'strpos') {
            return false;
        }

        if ($call->isFirstClassCallable()) {
            return false;
        }

        $args = $call->getArgs();

        return count($args) === 2 && ! $args[0]->unpack && ! $args[1]->unpack;
    }

    /**
     * Loose comparisons cannot be replaced without deciding how to handle position zero.
     */
    private function advice(BinaryOp $comparison): string
    {
        return match ($comparison->getOperatorSigil()) {
            '==='   => 'Use !str_contains() instead of comparing strpos() with false.',
            '!=='   => 'Use str_contains() instead of comparing strpos() with false.',
            default => 'A loose comparison treats position zero as false. Decide whether a match at the start counts and compare strpos() strictly.',
        };
    }
}
