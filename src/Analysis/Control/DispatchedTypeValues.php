<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Control;

use Cosmira\Soda\Analysis\ClassFactsExtractor;
use Cosmira\Soda\Analysis\Usage\ParameterRead;
use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * Normalizes class selectors and literal discriminator values used by type dispatch.
 */
final class DispatchedTypeValues
{
    /**
     * Resolve get_class and object::class to the object whose runtime type is selected.
     */
    public static function subject(Expr $selector): ?Expr
    {
        $operand = self::classOperand($selector);
        if ($operand instanceof Expr) {
            return $operand;
        }

        if (! $selector instanceof Expr\FuncCall || $selector->hasAttribute('sodaConditionalFunction')) {
            return null;
        }

        $name = ParameterRead::functionName($selector);
        if (! $name instanceof Node\Name || $name->toLowerString() !== 'get_class' || count($selector->args) !== 1) {
            return null;
        }

        $argument = reset($selector->args);

        return $argument instanceof Node\Arg && ! $argument->unpack ? $argument->value : null;
    }

    /**
     * Only a named instanceof target contributes a statically identifiable type alternative.
     */
    public static function instanceClass(Expr\Instanceof_ $test): ?string
    {
        return $test->class instanceof Node\Name ? ClassFactsExtractor::resolvedName($test->class)->toLowerString() : null;
    }

    /**
     * Preserve qualified class identity without treating other constants as class-name arms.
     */
    public static function className(?Node $value): ?string
    {
        $operand = self::classOperand($value);

        return $operand instanceof Node\Name ? ClassFactsExtractor::resolvedName($operand)->toLowerString() : null;
    }

    /**
     * Only the class pseudo-constant represents the type of its operand.
     */
    private static function classOperand(?Node $value): Expr|Node\Name|null
    {
        return $value instanceof Expr\ClassConstFetch && $value->name instanceof Node\Identifier && $value->name->toLowerString() === 'class'
            ? $value->class : null;
    }

    /**
     * Preserve scalar type and constant identity for non-class discriminator selectors.
     */
    public static function discriminator(?Node $value): ?string
    {
        if ($value instanceof Node\Scalar\String_ || $value instanceof Node\Scalar\Int_) {
            return 'value:'.var_export($value->value, true);
        }

        $constant = $value instanceof Expr\ClassConstFetch ? (new LiteralDispatch)->literal($value) : null;

        return $constant === null ? null : 'value:'.$constant;
    }
}
