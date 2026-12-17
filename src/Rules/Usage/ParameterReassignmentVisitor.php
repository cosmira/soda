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
     * @var array<string, bool>
     */
    private array $active = [];

    /**
     * Restore the incoming bindings when leaving a callable or a conditional body.
     *
     * @var array<int, array{array<string, bool>, array<int, true>}>
     */
    private array $scopes = [];

    /**
     * Approved entry assignments within the current callable, never inherited by captures.
     *
     * @var array<int, true>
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
        $id = spl_object_id($node);
        if ($node instanceof Node\FunctionLike || $node instanceof Node\Stmt\ClassLike) {
            $this->scopes[$id] = [$this->active, $this->normalizations];
            $this->active = $node instanceof Node\FunctionLike ? $this->parameters($node) : [];
            $this->normalizations = $this->allowInputNormalization && $node instanceof Node\FunctionLike
                ? $this->normalizer->assignments($node, array_filter($this->active)) : [];

            return null;
        }

        if (isset($this->normalizations[$id])) {
            return null;
        }

        if ($node instanceof Node\Stmt && property_exists($node, 'stmts')) {
            $this->enterBlock($node);
        }

        if (! $node instanceof Expr\AssignRef) {
            $this->recordWrites($node);
        }

        return null;
    }

    /**
     * PHP-Parser visits alternatives after the first body, before leaving its owner.
     */
    private function enterBlock(Node $node): void
    {
        if (in_array($node->getType(), ['Stmt_ElseIf', 'Stmt_Else', 'Stmt_Catch', 'Stmt_Finally'], true)) {
            $incoming = end($this->scopes);
            if ($incoming !== false) {
                [$this->active] = $incoming;
            }
        }

        $this->scopes[spl_object_id($node)] = [$this->active, $this->normalizations];
    }

    /**
     * PHP evaluates unset targets in order. An earlier offset can still write a captured input.
     */
    private function recordWrites(Node $node): void
    {
        if ($this->active === [] || $node instanceof Node\Stmt\Unset_) {
            return;
        }

        $parent = $node->getAttribute('parent');
        $unset = $node instanceof Expr\Variable && $parent instanceof Node\Stmt\Unset_;
        $this->detachLoopValue($node, $parent);
        $targets = $unset ? [$node] : ParameterWriteTargets::from($node);
        $bindings = [];
        foreach ($targets as $target) {
            $bindings += ParameterWriteTargets::bindings($target);
        }

        foreach (array_intersect_key($bindings, $this->active) as $name => $line) {
            if (! $this->active[$name] && $this->isLocalBinding($node, $name, $unset)) {
                if ($this->doesDetach($node, $parent, $name)) {
                    unset($this->active[$name]);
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
     */
    private function detachLoopValue(Node $node, mixed $parent): void
    {
        if (! $parent instanceof Node\Stmt\Foreach_ || ! $parent->byRef || $parent->valueVar !== $node) {
            return;
        }

        if ($node instanceof Expr\Variable && is_string($node->name) && ($this->active[$node->name] ?? null) === false) {
            unset($this->active[$node->name]);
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

        return $node instanceof Node\Stmt\Global_ || $parent instanceof Node\Stmt\Unset_ || $parent instanceof Node\Stmt\Expression;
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

        $parameters = [];
        foreach ($node->uses as $use) {
            $name = $use->var->name;
            if ($use->byRef && is_string($name) && isset($this->active[$name])) {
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

        $id = spl_object_id($node);
        if (isset($this->scopes[$id])) {
            [$this->active, $this->normalizations] = $this->scopes[$id];
            unset($this->scopes[$id]);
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
