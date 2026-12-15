<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Control;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Distinguish operation selection from data selection after resolving input aliases.
 *
 * @phpstan-import-type Dispatch from LiteralDispatch
 * @phpstan-import-type Origins from ParameterControlAnalysis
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
            && ! $parameter->variadic
            && $parameter->type instanceof Node\Identifier
            && $parameter->type->toLowerString() === 'bool';
    }

    /**
     * PHPUnit supplies the scenario values. A helper called by the test still has its own API.
     */
    private function isParameterizedTest(Node\FunctionLike $callable): bool
    {
        if (! $callable instanceof Stmt\ClassMethod || ! $callable->isPublic()) {
            return false;
        }

        $attributes = [];
        foreach ($callable->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                $attributes[] = $attribute->name->toLowerString();
            }
        }

        $test = str_starts_with($callable->name->toString(), 'test') || in_array('phpunit\framework\attributes\test', $attributes, true);

        return $test && array_intersect($attributes, [
            'phpunit\framework\attributes\dataprovider',
            'phpunit\framework\attributes\dataproviderexternal',
            'phpunit\framework\attributes\testwith',
            'phpunit\framework\attributes\testwithjson',
        ]) !== [];
    }

    /**
     * Negation preserves the choice for a declared flag but collapses other inputs to truthiness.
     *
     * @param Origins $origins
     *
     * @return array<int, string>
     */
    private function aliasOrigins(Expr $expression, array $origins): array
    {
        if ($expression instanceof Expr\BooleanNot) {
            return array_intersect($this->aliasOrigins($expression->expr, $origins), $this->booleanInputs);
        }

        return $this->origins($expression, $origins);
    }

    /**
     * Keep each parameter's dispatch sites together, including direct aliases.
     *
     * @param Origins $origins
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
     *
     * @param Dispatch $dispatch
     * @param Origins  $origins
     *
     * @return array<int, string>
     */
    private function literalModes(array $dispatch, array $origins): array
    {
        [$selector, $arms] = $dispatch;
        $values = [];
        $operations = [];
        foreach ($arms as [$value, $body]) {
            $literal = $value === null ? 'default' : (new LiteralDispatch)->literal($value);
            $steps = $this->operationSteps($body);
            if ($literal === null || $steps === []) {
                continue;
            }

            $values[$literal] = true;
            $operations[serialize($steps)] = count($steps);
        }

        if (count($values) < 2 || count($operations) < 2) {
            return [];
        }

        $optionalDefault = count($values) === 2 && array_key_exists('null', $values) && max($operations) === 1;

        return $optionalDefault ? [] : $this->origins($selector, $origins);
    }

    /**
     * A fallback becomes a workflow when several statements perform work.
     * A trailing break or comment contributes no step.
     *
     * @param Node[] $body
     *
     * @return list<string>
     */
    private function operationSteps(array $body): array
    {
        $sequence = new OperationSequence;
        $steps = [];
        foreach ($body as $statement) {
            $step = $sequence->encode([$statement]);
            if ($step !== null) {
                $steps[] = $step;
            }
        }

        return $steps;
    }

    /**
     * A direct flag can select between calls without spelling out true or false.
     *
     * @param Origins $origins
     *
     * @return array<int, string>
     */
    private function booleanModes(Node $node, array $origins): array
    {
        if ($this->parameterizedTest || $this->booleanInputs === []) {
            return [];
        }

        if (! $node instanceof Expr\Ternary && ! $node instanceof Stmt\If_) {
            return [];
        }

        $flags = array_intersect($this->aliasOrigins($node->cond, $origins), $this->booleanInputs);
        if ($flags === []) {
            return [];
        }

        [$left, $right] = $this->alternatives($node);

        return $left !== null && $right !== null && $left !== $right ? $flags : [];
    }

    /**
     * A one-sided guard or a block with additional work does not prove a two-way choice.
     *
     * @return array{?string, ?string}
     */
    private function alternatives(Expr\Ternary|Stmt\If_ $node): array
    {
        if ($node instanceof Expr\Ternary) {
            return [$this->directOperation($node->if), $this->directOperation($node->else)];
        }

        $executable = static fn (Node $statement): bool => $statement->getType() !== 'Stmt_Nop';
        $then = array_values(array_filter($node->stmts, $executable));
        $otherwise = array_values(array_filter($node->else->stmts ?? [], $executable));
        if ($node->elseifs !== [] || count($then) !== 1 || count($otherwise) !== 1) {
            return [null, null];
        }

        return [$this->directOperation($then[0]), $this->directOperation($otherwise[0])];
    }

    /**
     * Statement lists wrap standalone expressions. Nested calls expose them directly.
     */
    private function expression(?Node $node): ?Expr
    {
        if ($node instanceof Stmt\Expression) {
            return $node->expr;
        }

        return $node instanceof Expr ? $node : null;
    }

    /**
     * A callable reference is data. Nested work and failure paths need separate review.
     */
    private function directOperation(?Node $node): ?string
    {
        $expression = $node instanceof Stmt\Return_ ? $node->expr : $this->expression($node);
        if (! $expression instanceof Expr\CallLike) {
            return null;
        }

        return (new OperationSequence)->encode([$expression]);
    }
}
