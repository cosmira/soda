<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;

#[Rule(
    label: 'Unneeded string concatenations:',
    advice: 'Combine adjacent literals or include the suffix in the sprintf format. Preserve bytes and evaluation order.',
)]
final class NoUselessConcat extends Check
{
    /**
     * Preserve multiline text layout and expressions requiring evaluation or conversion.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, Concat::class) as $concat) {
            if ($concat->getStartLine() !== $concat->getEndLine()) {
                continue;
            }

            $message = $this->message($concat, $file);
            if ($message === null) {
                continue;
            }

            yield new Violation(
                rule: $this->id(), file: $file->path, value: 1, threshold: 0,
                line: $concat->getStartLine(),
                message: $message,
            );
        }
    }

    /**
     * A percent sign in a suffix is data and must stay outside the format string.
     */
    private function message(Concat $concat, FileFacts $file): ?string
    {
        if ($concat->left instanceof String_ && $concat->right instanceof String_) {
            return 'Combine these string literals into one literal, preserving their bytes and escaping.';
        }

        $call = $concat->left;
        if (! $call instanceof Expr\FuncCall || ! $this->isLiteralSuffix($concat->right)) {
            return null;
        }

        return $this->canAppendSprintfSuffix($call, $file)
            ? 'For native sprintf, pass the suffix as a final %s argument. Preserve evaluation order.'
            : null;
    }

    /**
     * Moving a call or property read into the argument list can trigger side effects earlier.
     */
    private function isLiteralSuffix(Expr $suffix): bool
    {
        if (! $suffix instanceof Expr\Ternary) {
            return $suffix instanceof String_;
        }

        return $suffix->cond instanceof Expr\Variable && is_string($suffix->cond->name)
            && $suffix->if instanceof String_ && $suffix->else instanceof String_;
    }

    /**
     * A same-file namespace function takes precedence over the native fallback.
     */
    private function canAppendSprintfSuffix(Expr\FuncCall $call, FileFacts $file): bool
    {
        if (! $call->name instanceof Node\Name || $call->name->toLowerString() !== 'sprintf') {
            return false;
        }

        /** @var Node\Name|null $local */
        $local = $call->name->getAttribute('namespacedName');
        if ($local instanceof Node\Name && array_key_exists($local->toLowerString(), array_change_key_case($file->metrics['methods']))) {
            return false;
        }

        return $this->hasSimpleFormat($call);
    }

    /**
     * Numbered slots, width arguments and unpacking require full format parsing.
     */
    private function hasSimpleFormat(Expr\FuncCall $call): bool
    {
        if (! CallableIdentity::isInvocation($call)) {
            return false;
        }

        $args = $call->getArgs();
        foreach ($args as $arg) {
            if ($arg->name !== null || $arg->unpack) {
                return false;
            }
        }

        $format = array_shift($args)?->value;
        if ($args === [] || ! $format instanceof String_) {
            return false;
        }

        $format = str_replace('%%', '', $format->value);

        return substr_count($format, '%') === count($args) && preg_match('/%(?![sd])/', $format) === 0;
    }

    /**
     * Return the stable identifier used in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_useless_concat';
    }
}
