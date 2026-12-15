<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\FileFacts;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;

/**
 * A trailing placeholder must consume the new argument, even when the format contains %%.
 *
 * @internal
 */
trait SimpleSprintfFormat
{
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
        if ($call->isFirstClassCallable()) {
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
}
