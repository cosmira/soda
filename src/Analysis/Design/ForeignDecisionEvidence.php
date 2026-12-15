<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Design;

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
    /**
     * Only short-circuit operators combine reads into a compound decision.
     */
    private const BOOLEAN_OPERATORS = [
        'Expr_BinaryOp_BooleanAnd', 'Expr_BinaryOp_BooleanOr', 'Expr_BinaryOp_LogicalAnd', 'Expr_BinaryOp_LogicalOr',
    ];

    /**
     * Preserve preceding single-assignment aliases and keep each consumer independent.
     *
     * @return list<Decision>
     */
    private function decisions(Stmt\ClassMethod|Stmt\Function_ $callable, string $identity): array
    {
        $assignments = $this->assignedVariables($callable->stmts ?? []);
        $bindings = $this->receiverBindings($callable, $assignments);
        $rows = [];
        foreach ($callable->stmts ?? [] as $statement) {
            $bindings = $this->withReceiverAlias($statement, $bindings, $assignments);
            foreach ($this->bodyNodes([$statement]) as $node) {
                $expression = $this->decisionExpression($node);
                if ($expression === null) {
                    continue;
                }

                $row = $this->foreignDecision($expression, $bindings, $identity);
                if ($row !== null) {
                    $rows[] = $row;
                }
            }
        }

        return $rows;
    }

    /**
     * Record only supported compound expressions reading one known foreign receiver.
     *
     * @param Bindings $bindings
     *
     * @return Decision|null
     */
    private function foreignDecision(Expr $expression, array $bindings, string $identity): ?array
    {
        $receivers = [];
        $accesses = [];
        $key = $this->foreignExpression($expression, $bindings, $receivers, $accesses);
        if ($key === null || count($receivers) !== 1 || ! $this->isCompound($expression)) {
            return null;
        }

        return ['name' => $identity, 'line' => $expression->getStartLine(), 'type' => reset($receivers), 'key' => hash('sha256', serialize($key)), 'accesses' => $accesses];
    }

    /**
     * Inspect decision positions and predicate results rather than arbitrary calculations.
     */
    private function decisionExpression(Node $node): ?Expr
    {
        if ($node instanceof Stmt\For_) {
            return $node->cond === [] ? null : $node->cond[array_key_last($node->cond)];
        }

        $parts = get_object_vars($node);
        $condition = in_array($node->getType(), ['Stmt_If', 'Stmt_ElseIf', 'Stmt_While', 'Stmt_Do', 'Expr_Ternary'], true);
        $expression = $condition ? $parts['cond'] : null;
        if ($node->getType() === 'Stmt_Return') {
            $expression = $parts['expr'];
        }

        return $expression instanceof Expr ? $expression : null;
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
        if ($expression instanceof Expr\PropertyFetch || $expression instanceof Expr\MethodCall) {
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
        $parts = get_object_vars($expression);
        $kind = $expression->getType();
        if (in_array($kind, ['Scalar_Int', 'Scalar_Float', 'Scalar_String'], true)) {
            return [$expression->getType(), $parts['value']];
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
        if (! $expression->class instanceof Node\Name || ! $expression->name instanceof Node\Identifier) {
            return null;
        }

        $owner = strtolower($expression->class->toString());

        return in_array($owner, ['self', 'static', 'parent'], true) ? null : ['constant', $owner, $expression->name->toString()];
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
