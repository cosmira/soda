<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Design;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\PrettyPrinter\Standard;

/**
 * Records repeated arithmetic passed back to the same foreign receiver.
 *
 * @phpstan-import-type Bindings from ForeignUpdateBindings
 * @phpstan-import-type Context from ForeignUpdateBindings
 *
 * @phpstan-type UpdateContext array{bindings: Bindings, numeric: array<string, string>, receiver: string}
 * @phpstan-type Update array{
 *     name: string, line: int, type: string, setter: string, argument: ?string,
 *     getters: list<string>, key: string, expression: string
 * }
 * @phpstan-type Calculation array{getters: list<string>, inputs: array<string, int>, calculation: bool}
 *
 * @internal
 */
trait ForeignUpdateEvidence
{
    /**
     * Record only a direct one-argument update with arithmetic over its own receiver.
     *
     * @param array{receiver: string, name: string, call: Expr\MethodCall}|null $invocation
     * @param Context                                                           $context
     *
     * @return Update|null
     */
    private function foreignUpdate(?array $invocation, array $context): ?array
    {
        if ($invocation === null) {
            return null;
        }

        $call = $invocation['call'];
        if (count($call->args) !== 1) {
            return null;
        }

        $bindings = $context['bindings'];
        $binding = $bindings[$invocation['receiver']] ?? null;
        [$argument] = array_values($call->args);
        if ($binding === null || ! $argument instanceof Node\Arg || $argument->byRef || $argument->unpack) {
            return null;
        }

        $evidence = ['getters' => [], 'inputs' => [], 'calculation' => false];
        $update = ['bindings' => $bindings, 'numeric' => $context['numeric'], 'receiver' => $binding['identity']];
        $key = $this->updateExpression($argument->value, $update, $evidence);
        $substantive = $evidence['calculation'] && $evidence['getters'] !== [];
        if ($key === null || ! $substantive) {
            return null;
        }

        return [
            'name'       => $context['name'], 'line' => $call->getStartLine(), 'type' => $binding['type'],
            'setter'     => $invocation['name'], 'argument' => $argument->name?->toString(),
            'getters'    => array_values(array_unique($evidence['getters'])), 'key' => hash('sha256', serialize($key)),
            'expression' => (new Standard)->prettyPrintExpr($argument->value),
        ];
    }

    /**
     * Encode numeric operations, preserving order, input sharing, contracts, and literals.
     *
     * @param UpdateContext $context
     * @param Calculation   $evidence
     *
     * @return list<mixed>|null
     */
    private function updateExpression(Expr $expression, array $context, array &$evidence): ?array
    {
        if ($expression instanceof Expr\MethodCall) {
            return $this->updateRead($expression, $context, $evidence);
        }

        $leaf = $this->numericUpdateLeaf($expression, $context['numeric'], $evidence);
        if ($leaf !== null) {
            return $leaf;
        }

        return $this->updateCalculation($expression, $context, $evidence);
    }

    /**
     * Preserve numeric literals and the identity of repeated scalar inputs.
     *
     * @param array<string, string> $numeric
     * @param Calculation           $evidence
     *
     * @return list<mixed>|null
     */
    private function numericUpdateLeaf(Expr $expression, array $numeric, array &$evidence): ?array
    {
        if ($expression instanceof Node\Scalar\Int_ || $expression instanceof Node\Scalar\Float_) {
            return [$expression->getType(), $expression->value];
        }

        if (! $expression instanceof Expr\Variable || ! is_string($expression->name) || ! array_key_exists($expression->name, $numeric)) {
            return null;
        }

        $inputs = $evidence['inputs'];
        $inputs[$expression->name] ??= count($inputs);
        $evidence['inputs'] = $inputs;

        return ['input', $inputs[$expression->name], $numeric[$expression->name]];
    }

    /**
     * Preserve operator and operand order without algebraic simplification.
     *
     * @param UpdateContext $context
     * @param Calculation   $evidence
     *
     * @return list<mixed>|null
     */
    private function updateCalculation(Expr $expression, array $context, array &$evidence): ?array
    {
        if ($expression instanceof Expr\UnaryMinus || $expression instanceof Expr\UnaryPlus) {
            $evidence['calculation'] = true;
            $child = $this->updateExpression($expression->expr, $context, $evidence);

            return $child === null ? null : [$expression->getType(), $child];
        }

        $supported = in_array($expression->getType(), [
            'Expr_BinaryOp_Plus', 'Expr_BinaryOp_Minus', 'Expr_BinaryOp_Mul',
            'Expr_BinaryOp_Div', 'Expr_BinaryOp_Mod', 'Expr_BinaryOp_Pow',
        ], true);
        if (! $supported || ! $expression instanceof Expr\BinaryOp) {
            return null;
        }

        $evidence['calculation'] = true;
        $left = $this->updateExpression($expression->left, $context, $evidence);
        $right = $this->updateExpression($expression->right, $context, $evidence);

        return $left === null || $right === null ? null : [$expression->getType(), $left, $right];
    }

    /**
     * Require a zero-argument getter on the same proven receiver or direct alias.
     *
     * @param UpdateContext $context
     * @param Calculation   $evidence
     *
     * @return list<mixed>|null
     */
    private function updateRead(Expr\MethodCall $call, array $context, array &$evidence): ?array
    {
        if (! $call->var instanceof Expr\Variable || ! is_string($call->var->name)
            || ! $call->name instanceof Node\Identifier || $call->args !== []) {
            return null;
        }

        $bindings = $context['bindings'];
        $binding = $bindings[$call->var->name] ?? null;
        if ($binding === null || $binding['identity'] !== $context['receiver']) {
            return null;
        }

        $evidence['getters'][] = $call->name->toLowerString();

        return ['state'];
    }
}
