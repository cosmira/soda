<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\While_;

/**
 * @internal
 */
final class ConditionExtractor
{
    /**
     * Only the last expression in a for test determines whether the loop continues.
     */
    public static function extract(Node $node): ?Expr
    {
        return match (true) {
            $node instanceof If_, $node instanceof ElseIf_,
            $node instanceof While_, $node instanceof Do_,
            $node instanceof Expr\Ternary => $node->cond,
            $node instanceof For_         => $node->cond === [] ? null : $node->cond[array_key_last($node->cond)],
            default                       => null,
        };
    }
}
