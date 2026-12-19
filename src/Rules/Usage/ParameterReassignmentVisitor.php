<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\CallableIdentity;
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
     * FileFacts connects each variable to its binding site before traversal.
     */
    private const PARENT_ATTRIBUTE = 'parent';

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

        if (array_key_exists($id, $this->normalizations)) {
            return null;
        }

        if ($node instanceof Node\Stmt && property_exists($node, 'stmts')) {
            $this->enterBlock($node);
        }

        if (! $this->isDeferredWrite($node)) {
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
     * The right-hand side can still write the original capture.
     */
    private function isDeferredWrite(Node $node): bool
    {
        return $node instanceof Expr\AssignRef || ($node instanceof Expr\Assign && $node->var instanceof Expr\List_);
    }

    /**
     * PHP binds the loop value before assigning the key, even when both use the same name.
     */
    private function recordWrites(Node $node): void
    {
        if ($this->active === [] || $node instanceof Node\Stmt\Unset_ || $node instanceof Node\Stmt\Foreach_) {
            return;
        }

        $parent = $node->getAttribute(self::PARENT_ATTRIBUTE);
        $unset = $parent instanceof Node\Stmt\Unset_;
        $owner = $node;
        $targets = $unset ? [$node] : ParameterWriteTargets::from($node);
        if ($parent instanceof Node\Stmt\Foreach_ && ($parent->keyVar ?? $parent->valueVar) === $node) {
            $owner = $parent;
            $targets = array_reverse(ParameterWriteTargets::from($parent));
        }

        $bindings = [];
        foreach ($targets as $target) {
            $bindings += $this->bindings($target, $owner);
        }

        foreach ($bindings as $name => $line) {
            $this->writes[] = ['name' => $name, 'line' => $line, 'unset' => $unset];
        }
    }

    /**
     * Destructuring can write a capture before a later element redirects the same name.
     *
     * @return array<string, int>
     */
    private function bindings(Node $target, Node $owner): array
    {
        if ($target instanceof Expr\List_) {
            $bindings = [];
            foreach ($target->items as $item) {
                if ($item === null) {
                    continue;
                }

                $bindings += $this->bindings($item->value, $owner);
            }

            return $bindings;
        }

        $bindings = [];
        foreach (ParameterWriteTargets::bindings($target) as $name => $line) {
            $parameter = $this->active[$name] ?? null;
            if ($parameter === null) {
                continue;
            }

            if ($parameter || ! $this->isLocalBinding($target)) {
                $bindings[$name] = $line;

                continue;
            }

            if ($this->doesDetach($owner, $name)) {
                unset($this->active[$name]);
            }
        }

        return $bindings;
    }

    /**
     * Replacing the local alias does not write through the original reference.
     */
    private function isLocalBinding(Node $target): bool
    {
        $parent = $target->getAttribute(self::PARENT_ATTRIBUTE);

        return match (true) {
            $parent instanceof Node\ArrayItem     => $parent->byRef,
            $parent instanceof Node\Stmt\Foreach_ => $parent->byRef && $parent->valueVar === $target,
            default                               => $parent instanceof Node && in_array($parent->getType(), ['Stmt_Unset', 'Stmt_Global', 'Expr_AssignRef'], true),
        };
    }

    /**
     * Conditional rebinding can leave the original capture attached after the branch.
     */
    private function doesDetach(Node $node, string $name): bool
    {
        if ($node instanceof Expr\AssignRef && array_key_exists($name, ParameterWriteTargets::bindings($node->expr))) {
            return false;
        }

        $parent = $node->getAttribute(self::PARENT_ATTRIBUTE);

        return $node instanceof Node\Stmt || ($parent instanceof Node\Stmt && in_array($parent->getType(), ['Stmt_Unset', 'Stmt_Expression'], true));
    }

    /**
     * Start a fresh parameter scope and carry only explicit by-reference captures from its owner.
     *
     * @return array<string, bool>
     */
    private function parameters(Node\FunctionLike $node): array
    {
        $parameters = $this->referenceCaptures($node);

        foreach (CallableIdentity::inputs($node) as $name => $input) {
            if (! $input['byRef'] && ! in_array($name, $this->ignoredParameters, true)) {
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
        if ($this->isDeferredWrite($node)) {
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
