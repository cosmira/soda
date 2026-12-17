<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;

/**
 * Collect cyclomatic scores for concrete methods and named functions, including enums.
 * Nested callable and class bodies are measured independently.
 */
final class ComplexityVisitor extends FactVisitor
{
    /**
     * Cyclomatic complexity scores indexed by callable name.
     *
     * @var array<string, positive-int>
     */
    private array $result = [];

    /**
     * A null scope suspends the enclosing score for closures, classes and signature expressions.
     *
     * @var list<string|null>
     */
    private array $scopes = [];

    /**
     * Count decisions on the shared traversal without walking each callable again.
     */
    #[\Override]
    protected function doEnterNode(Node $node): void
    {
        if ($this->isBoundary($node)) {
            $name = null;
            if (($node instanceof ClassMethod || $node instanceof Function_) && $node->getStmts() !== null) {
                $name = AnonymousClassBoundary::isDirectMember($node) ? 'anonymous class' : CallableIdentity::name($node);
                $this->result[$name] = 1;
            }

            $this->scopes[] = $name;

            return;
        }

        $name = end($this->scopes);
        if (is_string($name) && in_array($node->getType(), [
            'Stmt_If', 'Stmt_ElseIf', 'Stmt_For', 'Stmt_Foreach', 'Stmt_While', 'Stmt_Do',
            'Stmt_Case', 'Stmt_Catch', 'MatchArm', 'Expr_Ternary',
            'Expr_BinaryOp_BooleanAnd', 'Expr_BinaryOp_BooleanOr',
            'Expr_BinaryOp_LogicalAnd', 'Expr_BinaryOp_LogicalOr',
        ], true)) {
            $this->result[$name]++;
        }
    }

    /**
     * Resume the outer body after a nested declaration or signature.
     */
    #[\Override]
    protected function doLeaveNode(Node $node): void
    {
        if ($this->isBoundary($node)) {
            array_pop($this->scopes);
        }
    }

    /**
     * Defaults and attributes can contain conditionals outside the executable body.
     */
    private function isBoundary(Node $node): bool
    {
        return $node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike
            || $node instanceof Node\Param || $node instanceof Node\Attribute;
    }

    /**
     * Return scores keyed by the same qualified names as the method facts.
     *
     * @return array<string, positive-int>
     */
    public function complexity(): array
    {
        return $this->result;
    }
}
