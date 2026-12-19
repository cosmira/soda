<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Complexity;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Scores branches, jumps and boolean runs within the owning cognitive calculation.
 */
trait CognitiveControlFlow
{
    /**
     * Resume traversal at the nesting level selected by the enclosing branch.
     */
    abstract private function scan(Node $node, int $depth): void;

    /**
     * Attribute each increment to the callable currently being measured.
     */
    abstract private function record(Node $node, int $increment, string $reason): void;

    /**
     * Reading a detached setter expression directly avoids synthesizing a write to an unknown property.
     */
    private function scanBody(Node\FunctionLike $callable): void
    {
        if ($callable instanceof Node\PropertyHook && $callable->body instanceof Expr) {
            $this->scan($callable->body, 0);

            return;
        }

        foreach ($callable->getStmts() ?? [] as $statement) {
            $this->scan($statement, 0);
        }
    }

    /**
     * Discount coalescing and shorthand ternaries; switch/match count once, not per arm.
     */
    private function structuralIncrement(Node $node, int $depth): int
    {
        $isShortTernary = $node instanceof Expr\Ternary && ! $node->if instanceof Expr;
        if ($isShortTernary) {
            return 0;
        }

        return match ($node->getType()) {
            'Stmt_For', 'Stmt_Foreach', 'Stmt_While', 'Stmt_Do', 'Stmt_Catch',
            'Stmt_Switch', 'Expr_Match', 'Expr_Ternary' => 1 + $depth,
            default                                     => 0,
        };
    }

    /**
     * Elseif and else add a flat point; their bodies share the original if's nesting.
     */
    private function scanIf(Stmt\If_ $node, int $depth): void
    {
        $this->record($node, 1 + $depth, 'if');
        $this->scan($node->cond, $depth);
        foreach ($node->stmts as $statement) {
            $this->scan($statement, $depth + 1);
        }

        foreach ([...$node->elseifs, ...($node->else instanceof Stmt\Else_ ? [$node->else] : [])] as $branch) {
            $this->record($branch, 1, 'else/elseif');
            if ($branch instanceof Stmt\ElseIf_) {
                $this->scan($branch->cond, $depth);
            }

            foreach ($branch->stmts as $statement) {
                $this->scan($statement, $depth + 1);
            }
        }
    }

    /**
     * Count operator changes in source order, independently of left/right tree grouping.
     */
    private function scanBoolean(Node $node, int $depth): void
    {
        $pending = [];
        $leaves = [];
        $previous = null;
        for ($cursor = $node; ; $cursor = $operator->right) {
            while ($cursor instanceof Expr\BinaryOp) {
                $kind = $this->operator($cursor);
                if ($kind === null) {
                    break;
                }

                $pending[] = [$cursor, $kind];
                $cursor = $cursor->left;
            }

            $leaves[] = $cursor;
            if ($pending === []) {
                break;
            }

            [$operator, $kind] = array_pop($pending);
            if ($kind !== $previous) {
                $this->record($operator, 1, 'boolean '.$kind.' sequence');
                $previous = $kind;
            }
        }

        foreach ($leaves as $leaf) {
            $this->scan($leaf, $depth);
        }
    }

    /**
     * Treat word and symbolic operators as the same operation after PHP parsing.
     */
    private function operator(Node $node): ?string
    {
        return match ($node->getType()) {
            'Expr_BinaryOp_BooleanAnd', 'Expr_BinaryOp_LogicalAnd' => 'and',
            'Expr_BinaryOp_BooleanOr', 'Expr_BinaryOp_LogicalOr'   => 'or',
            'Expr_BinaryOp_LogicalXor'                             => 'xor',
            default                                                => null,
        };
    }

    /**
     * Only goto and explicitly multilevel loop jumps add a point; guards do not.
     */
    private function recordJump(Node $node): void
    {
        $isLoopJump = $node instanceof Stmt\Break_ || $node instanceof Stmt\Continue_;
        $isMultilevel = $isLoopJump && $node->num instanceof Node\Scalar\Int_ && $node->num->value > 1;
        $isJump = $node instanceof Stmt\Goto_ || $isMultilevel;
        if ($isJump) {
            $this->record($node, 1, 'multilevel jump');
        }
    }
}
