<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\Usage\ParameterRead;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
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
     * Native byte search can be replaced by str_contains() when the offset is zero.
     */
    private const BYTE_SEARCH = 'strpos';

    /**
     * Native multibyte search must preserve its encoding even in a strict comparison.
     */
    private const MULTIBYTE_SEARCH = 'mb_strpos';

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
    public function checkFile(FileFacts $file): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, BinaryOp::class) as $comparison) {
            $message = $this->advice($comparison);
            if ($message === null) {
                continue;
            }

            yield new Violation(
                rule: $this->id(),
                file: $file->path,
                value: 1,
                threshold: 0,
                line: $comparison->getStartLine(),
                message: $message,
            );
        }
    }

    /**
     * The position call can appear on either side of the false sentinel.
     */
    private function searchFunction(BinaryOp $comparison): ?string
    {
        $call = match (true) {
            $this->isFalse($comparison->left)  => $comparison->right,
            $this->isFalse($comparison->right) => $comparison->left,
            default                            => null,
        };

        if (! $call instanceof FuncCall) {
            return null;
        }

        $target = ParameterRead::functionName($call);
        $name = $target instanceof Name ? $target->toLowerString() : null;

        return in_array($name, [self::BYTE_SEARCH, self::MULTIBYTE_SEARCH], true)
            && ! $call->hasAttribute('sodaConditionalFunction') && $this->hasZeroOffset($call) ? $name : null;
    }

    /**
     * Only a strict comparison on a full byte search can become str_contains().
     */
    private function advice(BinaryOp $comparison): ?string
    {
        return match ([$this->searchFunction($comparison), $comparison->getOperatorSigil()]) {
            [self::BYTE_SEARCH, '==='] => 'Use !str_contains() instead of comparing strpos() with false.',
            [self::BYTE_SEARCH, '!=='] => 'Use str_contains() instead of comparing strpos() with false.',
            [self::BYTE_SEARCH, '=='], [self::BYTE_SEARCH, '!='],
            [self::MULTIBYTE_SEARCH, '=='], [self::MULTIBYTE_SEARCH, '!='] => 'A loose comparison treats position zero as false. Decide whether a match at the start counts and compare the result strictly.',
            default                                                        => null,
        };
    }

    /**
     * An explicit offset can move the start of the search. Unpacking can supply one too.
     */
    private function hasZeroOffset(FuncCall $call): bool
    {
        $arguments = array_values($call->getArgs());
        if (array_filter($arguments, static fn (Arg $argument): bool => $argument->unpack) !== []) {
            return false;
        }

        foreach ($arguments as $index => $argument) {
            $key = $argument->name?->toString() ?? $index;
            if (in_array($key, ['offset', 2], true)) {
                return $argument->value instanceof Int_ && $argument->value->value === 0;
            }
        }

        return true;
    }

    /**
     * The sentinel must be the literal false, not another position or function result.
     */
    private function isFalse(Expr $expression): bool
    {
        return $expression instanceof ConstFetch && $expression->name->toLowerString() === 'false';
    }
}
