<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Control;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Distinguish operation selection from data selection after resolving input aliases.
 *
 * @internal
 */
trait RecognizesModeParameters
{
    /**
     * A callback receives its arguments from a caller that can require a fixed signature.
     */
    private function isBooleanInput(Node\FunctionLike $callable, Node\Param $parameter): bool
    {
        return ($callable instanceof Stmt\ClassMethod || $callable instanceof Stmt\Function_)
            && $parameter->type instanceof Node\Identifier
            && $parameter->type->toLowerString() === 'bool';
    }

    /**
     * Keep each parameter's dispatch sites together, including direct aliases.
     */
    private function record(Node $node, array $origins): void
    {
        $dispatch = (new LiteralDispatch)->of($node);
        $parameters = $dispatch === null
            ? $this->booleanModes($node, $origins)
            : $this->literalModes($dispatch, $origins);

        foreach ($parameters as $parameter) {
            $lines = $this->findings[$parameter] ?? [];
            $lines[] = $node->getStartLine();
            $this->findings[$parameter] = $lines;
        }
    }

    /**
     * Require two distinct working operations, not just two different literal inputs.
     */
    private function literalModes(array $dispatch, array $origins): array
    {
        [$selector, $arms] = $dispatch;
        $values = [];
        $operations = [];
        foreach ($arms as [$value, $body]) {
            $literal = $value === null ? 'default' : (new LiteralDispatch)->literal($value);
            $operation = (new OperationSequence)->encode($body);
            if ($literal !== null && $operation !== null) {
                $values[$literal] = true;
                $operations[$operation] = true;
            }
        }

        return count($values) >= 2 && count($operations) >= 2 ? $this->origins($selector, $origins) : [];
    }

    /**
     * A direct flag can select between calls without spelling out true or false.
     */
    private function booleanModes(Node $node, array $origins): array
    {
        if ($this->booleanInputs === []) {
            return [];
        }

        if (! $node instanceof Expr\Ternary && ! $node instanceof Stmt\If_) {
            return [];
        }

        $selector = $node->cond instanceof Expr\BooleanNot ? $node->cond->expr : $node->cond;
        $flags = array_intersect($this->origins($selector, $origins), $this->booleanInputs);
        if ($flags === []) {
            return [];
        }

        [$left, $right] = $this->alternatives($node);

        return $left !== null && $right !== null && $left !== $right ? $flags : [];
    }

    /**
     * A one-sided guard or a block with additional work does not prove a two-way choice.
     */
    private function alternatives(Expr\Ternary|Stmt\If_ $node): array
    {
        if ($node instanceof Expr\Ternary) {
            return [$this->directOperation($node->if), $this->directOperation($node->else)];
        }

        if ($node->elseifs !== [] || count($node->stmts) !== 1 || count($node->else?->stmts ?? []) !== 1) {
            return [null, null];
        }

        return [$this->directOperation($node->stmts[0]), $this->directOperation($node->else->stmts[0])];
    }

    /**
     * A callable reference is data. Nested work and failure paths need separate review.
     */
    private function directOperation(?Node $node): ?string
    {
        $expression = $node instanceof Stmt\Expression || $node instanceof Stmt\Return_ ? $node->expr : $node;
        if (! $expression instanceof Expr\CallLike) {
            return null;
        }

        return (new OperationSequence)->encode([$expression]);
    }
}
