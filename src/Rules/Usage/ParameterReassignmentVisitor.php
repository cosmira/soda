<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\Usage\ParameterWriteTargets;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeVisitorAbstract;

/**
 * Tracks parameter bindings and explicit reference captures across lexical callable scopes.
 *
 * @internal
 */
final class ParameterReassignmentVisitor extends NodeVisitorAbstract
{
    /**
     * True marks a parameter declared here. False marks a captured reference.
     *
     * @var list<array<string, bool>>
     */
    private array $scopes = [];

    /**
     * Approved entry assignments within the current callable, never inherited by captures.
     *
     * @var list<array<int, true>>
     */
    private array $normalizations = [];

    /**
     * Direct parameter writes found during this traversal.
     *
     * @var list<array{name: string, line: int, unset: bool}>
     */
    private array $writes = [];

    /**
     * Entry normalizations resolved against source function declarations.
     */
    private readonly ParameterInputNormalization $normalizer;

    /**
     * Configure exact parameter names that are intentionally rebound.
     *
     * @param list<string> $ignoredParameters Names without a dollar prefix.
     * @param list<string> $declaredFunctions Known namespace functions, preventing builtin fallback.
     */
    public function __construct(
        /**
         * Explicit parameter-name exceptions applied to each lexical callable.
         */
        private readonly array $ignoredParameters,
        /**
         * Accept the narrow entry-normalization prefix for actual inputs.
         */
        private readonly bool $allowInputNormalization = true,
        array $declaredFunctions = [],
    ) {
        $this->normalizer = new ParameterInputNormalization($declaredFunctions);
    }

    /**
     * Enter lexical owners before inspecting their writes.
     */
    public function enterNode(Node $node): ?int
    {
        if ($this->isScopeBoundary($node)) {
            $parameters = $node instanceof Node\FunctionLike ? $this->parameters($node) : [];
            $this->scopes[] = $parameters;
            $this->normalizations[] = $this->allowInputNormalization && $node instanceof Node\FunctionLike
                ? $this->normalizer->assignments($node, array_filter($parameters)) : [];

            return null;
        }

        $allowed = end($this->normalizations);
        $identity = spl_object_id($node);
        if (isset($allowed[$identity])) {
            return null;
        }

        if ($node instanceof Node\Stmt\Foreach_ && $node->byRef) {
            // An empty iterable leaves the original capture attached after the loop.
            $this->scopes[] = $this->activeParameters();
        }

        if (! $node instanceof Expr\AssignRef) {
            $this->recordWrites($node);
        }

        return null;
    }

    /**
     * File scope has no parameters to capture.
     *
     * @return array<string, bool>
     */
    private function activeParameters(): array
    {
        $parameters = end($this->scopes);

        return $parameters === false ? [] : $parameters;
    }

    /**
     * A nested callable or class starts a new parameter and normalization scope.
     */
    private function isScopeBoundary(Node $node): bool
    {
        return $node instanceof Node\FunctionLike || $node instanceof Node\Stmt\ClassLike;
    }

    /**
     * PHP evaluates unset targets in order. An earlier offset can still write a captured input.
     */
    private function recordWrites(Node $node): void
    {
        $scope = array_key_last($this->scopes);
        if ($scope === null || $node instanceof Node\Stmt\Unset_) {
            return;
        }

        $active = &$this->scopes[$scope];
        $parent = $node->getAttribute('parent');
        $unset = $node instanceof Expr\Variable && $parent instanceof Node\Stmt\Unset_;
        $this->detachLoopValue($node, $parent, $active);
        $targets = $unset ? [$node] : ParameterWriteTargets::from($node);
        $bindings = [];
        foreach ($targets as $target) {
            $bindings += ParameterWriteTargets::bindings($target);
        }

        foreach (array_intersect_key($bindings, $active) as $name => $line) {
            if (! $active[$name] && $this->isLocalBinding($node, $name, $unset)) {
                if ($this->doesDetach($node, $parent, $name)) {
                    unset($active[$name]);
                }

                continue;
            }

            $this->writes[] = ['name' => $name, 'line' => $line, 'unset' => $unset];
        }
    }

    /**
     * Replacing the local alias does not write through the original reference.
     */
    private function isLocalBinding(Node $node, string $name, bool $unset): bool
    {
        if ($node instanceof Node\Stmt\Foreach_) {
            return $node->byRef && $node->valueVar instanceof Expr\Variable && $node->valueVar->name === $name;
        }

        return $unset || $node instanceof Node\Stmt\Global_ || $node instanceof Expr\AssignRef;
    }

    /**
     * The iterable and key are evaluated before the loop value replaces a capture.
     *
     * @param array<string, bool> $active
     */
    private function detachLoopValue(Node $node, mixed $parent, array &$active): void
    {
        if (! $parent instanceof Node\Stmt\Foreach_ || ! $parent->byRef || $parent->valueVar !== $node) {
            return;
        }

        if ($node instanceof Expr\Variable && is_string($node->name) && ($active[$node->name] ?? null) === false) {
            unset($active[$node->name]);
        }
    }

    /**
     * Conditional rebinding can leave the original capture attached after the branch.
     */
    private function doesDetach(Node $node, mixed $parent, string $name): bool
    {
        if ($node instanceof Expr\AssignRef && $node->expr instanceof Expr\Variable && $node->expr->name === $name) {
            return false;
        }

        if ($node instanceof Node\Stmt\Global_) {
            return $parent instanceof Expr\Closure;
        }

        return $parent instanceof Node && $parent->getAttribute('parent') instanceof Expr\Closure;
    }

    /**
     * Start a fresh parameter scope and carry only explicit by-reference captures from its owner.
     *
     * @return array<string, bool>
     */
    private function parameters(Node\FunctionLike $node): array
    {
        $parameters = $this->referenceCaptures($node);

        foreach ($node->getParams() as $parameter) {
            $name = $parameter->var instanceof Expr\Variable ? $parameter->var->name : null;
            if (! $parameter->byRef && is_string($name) && ! in_array($name, $this->ignoredParameters, true)) {
                $parameters[$name] = true;
            }
        }

        return $parameters;
    }

    /**
     * Carry tracked outer bindings only through explicit reference captures.
     *
     * @return array<string, bool>
     */
    private function referenceCaptures(Node\FunctionLike $node): array
    {
        if (! $node instanceof Expr\Closure) {
            return [];
        }

        $outer = $this->activeParameters();
        $parameters = [];
        foreach ($node->uses as $use) {
            $name = $use->var->name;
            if ($use->byRef && is_string($name) && isset($outer[$name])) {
                $parameters[$name] = false;
            }
        }

        return $parameters;
    }

    /**
     * Restore the containing scope after leaving a callable or type.
     */
    public function leaveNode(Node $node): ?int
    {
        if ($node instanceof Expr\AssignRef) {
            // The right-hand side can still write the original capture.
            $this->recordWrites($node);
        }

        if ($node instanceof Node\Stmt\Foreach_ && $node->byRef) {
            array_pop($this->scopes);
        }

        if ($this->isScopeBoundary($node)) {
            array_pop($this->scopes);
            array_pop($this->normalizations);
        }

        return null;
    }

    /**
     * Return recorded source evidence for the concrete rule.
     *
     * @return list<array{name: string, line: int, unset: bool}>
     */
    public function writes(): array
    {
        return $this->writes;
    }
}
