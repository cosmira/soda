<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Usage;

use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\Variable;

/**
 * Detect writes to a local variable or its array elements.
 */
final readonly class VariableMutation
{
    /**
     * Reassigning a copy or any of its array elements changes the value independently of its source.
     */
    public static function isMutationOf(Node $node, string $variable): bool
    {
        foreach (ParameterWriteTargets::from($node) as $target) {
            if (self::isRootedIn($target, $variable)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Follow the written array container, keeping index expressions separate from write targets.
     */
    private static function isRootedIn(Node $target, string $variable): bool
    {
        $root = $target;
        while ($root instanceof ArrayDimFetch) {
            $root = $root->var;
        }

        if ($root instanceof List_ || $root instanceof Array_) {
            foreach ($root->items as $item) {
                if ($item !== null && self::isRootedIn($item->value, $variable)) {
                    return true;
                }
            }

            return false;
        }

        return $root instanceof Variable && $root->name === $variable;
    }
}
