<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Design;

use Cosmira\Soda\Analysis\ClassFactsExtractor;
use Cosmira\Soda\Analysis\ConditionExtractor;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Records compound questions about one exactly typed foreign receiver.
 *
 * @phpstan-import-type Bindings from ForeignUpdateBindings
 * @phpstan-import-type Accesses from OwnerStateEvidence
 *
 * @phpstan-type Decision array{name: string, line: int, type: string, key: string, accesses: Accesses}
 *
 * @internal
 */
trait ForeignDecisionEvidence
{
    use DesignSyntax;

    /**
     * Only resolved named references can identify a fixed constant in a condition.
     *
     * @phpstan-assert-if-true Node\Name $constant->class
     * @phpstan-assert-if-true Node\Identifier $constant->name
     */
    abstract private function isNamedClassConstant(Expr\ClassConstFetch $constant): bool;

    /**
     * Only short-circuit operators combine reads into a compound decision.
     */
    private const BOOLEAN_OPERATORS = [
        'Expr_BinaryOp_BooleanAnd', 'Expr_BinaryOp_BooleanOr', 'Expr_BinaryOp_LogicalAnd', 'Expr_BinaryOp_LogicalOr',
    ];

    /**
     * Record only supported compound expressions reading one known foreign receiver.
     *
     * @param Bindings $bindings
     *
     * @return Decision|null
     */
    private function foreignDecision(Node $node, array $bindings, string $identity): ?array
    {
        $expression = $node instanceof Stmt\Return_ ? $node->expr : ConditionExtractor::extract($node);
        if (! $expression instanceof Expr) {
            return null;
        }

        $receivers = [];
        $accesses = [];
        $key = $this->foreignExpression($expression, $bindings, $receivers, $accesses);
        if ($key === null || count($receivers) !== 1 || ! $this->isCompound($expression)) {
            return null;
        }

        return ['name' => $identity, 'line' => $expression->getStartLine(), 'type' => reset($receivers), 'key' => hash('sha256', serialize($key)), 'accesses' => $accesses];
    }

    /**
     * Encode a closed expression vocabulary while preserving operand order and scalar types.
     *
     * @param Bindings              $bindings
     * @param array<string, string> $receivers
     * @param Accesses              $accesses
     *
     * @return list<mixed>|null
     */
    private function foreignExpression(Expr $expression, array $bindings, array &$receivers, array &$accesses): ?array
    {
        if ($this->isMemberAccess($expression)) {
            return $this->foreignLeaf($expression, $bindings, $receivers, $accesses);
        }

        $literal = $this->foreignLiteral($expression);
        if ($literal !== null) {
            return $literal;
        }

        return $this->foreignComposite($expression, $bindings, $receivers, $accesses);
    }

    /**
     * Retain literals and exact named constants without evaluating application code.
     *
     * @return list<mixed>|null
     */
    private function foreignLiteral(Expr $expression): ?array
    {
        $kind = $expression->getType();
        if (in_array($kind, ['Scalar_Int', 'Scalar_Float', 'Scalar_String'], true)) {
            $parts = get_object_vars($expression);

            return [$kind, $parts['value'] ?? throw new \LogicException("Missing scalar value for {$kind}.")];
        }

        if ($expression instanceof Expr\ConstFetch) {
            $name = strtolower($expression->name->toString());

            return in_array($name, ['true', 'false', 'null'], true) ? ['literal', $name] : null;
        }

        return $expression instanceof Expr\ClassConstFetch ? $this->foreignConstant($expression) : null;
    }

    /**
     * Relative constant bindings and dynamic names are outside the fingerprint contract.
     *
     * @return array{string, string, string}|null
     */
    private function foreignConstant(Expr\ClassConstFetch $expression): ?array
    {
        if (! $this->isNamedClassConstant($expression)) {
            return null;
        }

        $owner = ClassFactsExtractor::resolvedName($expression->class)->toString();

        return $expression->name->toLowerString() === 'class'
            ? ['constant', $owner, 'class']
            : ['constant', strtolower($owner), $expression->name->toString()];
    }

    /**
     * Allow negation and boolean/strict comparison operators, leaving computed locals unknown.
     *
     * @param Bindings              $bindings
     * @param array<string, string> $receivers
     * @param Accesses              $accesses
     *
     * @return list<mixed>|null
     */
    private function foreignComposite(Expr $expression, array $bindings, array &$receivers, array &$accesses): ?array
    {
        if ($expression instanceof Expr\BooleanNot) {
            $child = $this->foreignExpression($expression->expr, $bindings, $receivers, $accesses);

            return $child === null ? null : ['not', $child];
        }

        $supported = in_array($expression->getType(), [
            ...self::BOOLEAN_OPERATORS, 'Expr_BinaryOp_Identical', 'Expr_BinaryOp_NotIdentical',
            'Expr_BinaryOp_Greater', 'Expr_BinaryOp_GreaterOrEqual', 'Expr_BinaryOp_Smaller', 'Expr_BinaryOp_SmallerOrEqual',
        ], true);
        if (! $supported || ! $expression instanceof Expr\BinaryOp) {
            return null;
        }

        $left = $this->foreignExpression($expression->left, $bindings, $receivers, $accesses);
        $right = $this->foreignExpression($expression->right, $bindings, $receivers, $accesses);

        return $left === null || $right === null ? null : [$expression->getType(), $left, $right];
    }

    /**
     * Only zero-argument reads of exact typed parameters become project-resolution candidates.
     *
     * @param Bindings              $bindings
     * @param array<string, string> $receivers
     * @param Accesses              $accesses
     *
     * @return list<mixed>|null
     */
    private function foreignLeaf(Expr\PropertyFetch|Expr\MethodCall $expression, array $bindings, array &$receivers, array &$accesses): ?array
    {
        $named = $expression->var instanceof Expr\Variable && is_string($expression->var->name) && $expression->name instanceof Node\Identifier;
        if (! $named) {
            return null;
        }

        $binding = $bindings[$expression->var->name] ?? null;
        $hasArguments = $expression instanceof Expr\MethodCall && $expression->args !== [];
        if ($binding === null || $hasArguments) {
            return null;
        }

        $receivers[$binding['identity']] = $binding['type'];
        $kind = $expression instanceof Expr\MethodCall ? 'method' : 'property';
        $name = $kind === 'method' ? $expression->name->toLowerString() : $expression->name->toString();
        $access = [$kind, $name];
        $accesses[] = $access;

        return ['owner', ...$access];
    }

    /**
     * Require a boolean combination within the supported question.
     */
    private function isCompound(Expr $expression): bool
    {
        $kind = $expression->getType();
        if (in_array($kind, self::BOOLEAN_OPERATORS, true)) {
            return true;
        }

        return $expression instanceof Expr\BooleanNot && $this->isCompound($expression->expr);
    }
}
