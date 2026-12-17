<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Control;

use Cosmira\Soda\Analysis\ClassFactsExtractor;
use Cosmira\Soda\Analysis\Complexity\StatementLists;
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
    private function isBooleanInput(Node\FunctionLike $callable, ?Node $type): bool
    {
        return in_array($callable->getType(), ['Stmt_ClassMethod', 'Stmt_Function'], true)
            && $type instanceof Node\Identifier
            && $type->toLowerString() === 'bool';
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
                $attributes[] = ClassFactsExtractor::resolvedName($attribute->name)->toLowerString();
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
     * Resolve the selector against the bindings reaching this branch.
     *
     * @param Origins $origins
     *
     * @return array<int, string>
     */
    abstract private function origins(Expr $expression, array $origins): array;

    /**
     * Negation preserves the choice for a declared flag but collapses other inputs to truthiness.
     *
     * @param Origins      $origins
     * @param list<string> $flags
     *
     * @return array<int, string>
     */
    private function aliasOrigins(Expr $expression, array $origins, array $flags): array
    {
        $source = $expression;
        while ($source instanceof Expr\BooleanNot) {
            $source = $source->expr;
        }

        $inputs = $this->origins($source, $origins);

        return $source === $expression ? $inputs : array_intersect($inputs, $flags);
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
     * @param Origins      $origins
     * @param list<string> $flags
     *
     * @return array<int, string>
     */
    private function booleanModes(Node $node, array $origins, array $flags): array
    {
        if ($flags === []) {
            return [];
        }

        if (! $node instanceof Expr\Ternary && ! $node instanceof Stmt\If_) {
            return [];
        }

        $selected = array_intersect($this->aliasOrigins($node->cond, $origins, $flags), $flags);
        if ($selected === []) {
            return [];
        }

        [$left, $right] = $this->alternatives($node);

        return $left !== null && $right !== null && $left !== $right ? $selected : [];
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

        $then = StatementLists::executable($node->stmts);
        $otherwise = StatementLists::executable($node->else->stmts ?? []);
        if ($node->elseifs !== [] || count($then) !== 1 || count($otherwise) !== 1) {
            return [null, null];
        }

        return [$this->directOperation($then[0]), $this->directOperation($otherwise[0])];
    }

    /**
     * Terminal expressions are inspected for dispatch before ending their callable path.
     */
    private function isTerminating(Node $node): bool
    {
        $expression = $this->expression($node);

        return $node instanceof Stmt\Return_ || ($expression instanceof Expr && StatementLists::isExit($expression));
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
