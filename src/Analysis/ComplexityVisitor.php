<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use SebastianBergmann\Complexity\CyclomaticComplexityCalculatingVisitor;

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
     * Measure each concrete callable without changing traversal of nested scopes.
     */
    #[\Override]
    protected function doEnterNode(Node $node): void
    {
        if (! $node instanceof ClassMethod && ! $node instanceof Function_) {
            return;
        }

        $statements = $node->getStmts();
        if ($statements === null) {
            return;
        }

        $name = AnonymousClassBoundary::isDirectMember($node) ? 'anonymous class' : CallableIdentity::name($node);
        $this->result[$name] = $this->measure($statements);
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

    /**
     * Measure cyclomatic complexity without counting branches in nested callables.
     *
     * @param Stmt[] $statements
     *
     * @return positive-int
     */
    private function measure(array $statements): int
    {
        $visitor = new CyclomaticComplexityCalculatingVisitor();
        // Skip inner scopes: each has an independent complexity score.
        $boundary = new class extends NodeVisitorAbstract
        {
            /**
             * Visit the syntax node and return the appropriate traversal instruction.
             */
            public function enterNode(Node $node): ?int
            {
                $isScopeBoundary = $node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike;

                return $isScopeBoundary
                    ? NodeVisitor::DONT_TRAVERSE_CHILDREN
                    : null;
            }
        };
        (new NodeTraverser($boundary, $visitor))->traverse($statements);

        return $visitor->cyclomaticComplexity();
    }
}
