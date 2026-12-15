<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\LNumber;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;

/**
 * Reports substr comparisons that ask the prefix or suffix question.
 */
#[Rule(
    label: 'Substring checks for prefixes and suffixes:',
    advice: 'Ask str_starts_with() and str_ends_with() instead of comparing substr() with a literal of the same length.',
)]
final class PreferStringStartsEndsWith extends Check
{
    /**
     * Return the stable rule identifier.
     */
    #[\Override]
    public function id(): string
    {
        return 'prefer_string_starts_ends_with';
    }

    /**
     * Report comparisons of substr results with string literals.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, BinaryOp::class) as $comparison) {
            if (! in_array($comparison->getOperatorSigil(), ['===', '!==', '==', '!='], true)) {
                continue;
            }

            [$call, $literal] = $this->substrSide($comparison, $file);
            if (! $call instanceof FuncCall || ! $literal instanceof String_) {
                continue;
            }

            $replacement = $this->replacement($call, $literal);
            if ($replacement === null) {
                continue;
            }

            $negated = in_array($comparison->getOperatorSigil(), ['!==', '!='], true);
            yield new Violation(
                rule: $this->id(),
                file: $file->path,
                value: 1,
                threshold: 0,
                line: $comparison->getStartLine(),
                message: sprintf('Use %s%s() for this %s check.', $negated ? '!' : '', $replacement, $replacement === 'str_starts_with' ? 'prefix' : 'suffix'),
            );
        }
    }

    /**
     * Accept one side holding a substr call and the other a string literal.
     *
     * @return array{FuncCall|null, String_|null}
     */
    private function substrSide(BinaryOp $comparison, FileFacts $facts): array
    {
        foreach ([$comparison->left, $comparison->right] as $side) {
            $other = $comparison->left === $side ? $comparison->right : $comparison->left;
            if (! $side instanceof FuncCall || ! $other instanceof String_ || ! CallableIdentity::isInvocation($side)) {
                continue;
            }

            if (! $this->isNativeSubstr($side, $facts)) {
                continue;
            }

            if (is_numeric($other->value) && in_array($comparison->getOperatorSigil(), ['==', '!='], true)) {
                continue;
            }

            return [$side, $other];
        }

        return [null, null];
    }

    /**
     * A same-file namespace function takes precedence over PHP's fallback.
     */
    private function isNativeSubstr(FuncCall $call, FileFacts $facts): bool
    {
        if (! $call->name instanceof Name || $call->name->toLowerString() !== 'substr') {
            return false;
        }

        /** @var Name|null $local */
        $local = $call->name->getAttribute('namespacedName');

        return ! $local instanceof Name || ! array_key_exists($local->toLowerString(), array_change_key_case($facts->metrics['methods']));
    }

    /**
     * A suffix must start exactly one literal width from the end and reach the final byte.
     */
    private function replacement(FuncCall $call, String_ $literal): ?string
    {
        $args = array_values($call->getArgs());
        if (! $this->hasPositionalSlice($args)) {
            return null;
        }

        $width = strlen($literal->value);
        $offset = $args[1]->value;
        $length = $args[2]->value ?? null;
        if ($length !== null && (! $length instanceof LNumber || $length->value !== $width)) {
            return null;
        }

        if ($offset instanceof LNumber && $offset->value === 0 && $length instanceof LNumber) {
            return 'str_starts_with';
        }

        return $this->isSuffixOffset($offset, $width) ? 'str_ends_with' : null;
    }

    /**
     * Named or unpacked arguments can place the offset in a different position.
     *
     * @param array<Arg> $args
     */
    private function hasPositionalSlice(array $args): bool
    {
        if (count($args) < 2 || count($args) > 3) {
            return false;
        }

        foreach ($args as $argument) {
            if ($argument->unpack || $argument->name !== null) {
                return false;
            }
        }

        return true;
    }

    /**
     * Negative zero starts at the beginning of the string.
     */
    private function isSuffixOffset(Expr $offset, int $width): bool
    {
        return $width > 0 && $offset instanceof Expr\UnaryMinus
            && $offset->expr instanceof LNumber && $offset->expr->value === $width;
    }
}
