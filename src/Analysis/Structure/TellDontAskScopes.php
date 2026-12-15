<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Structure;

use function array_key_last;
use function array_pop;

use Cosmira\Soda\Analysis\CallableScopes;
use Cosmira\Soda\Analysis\Usage\ParameterWriteTargets;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * @internal
 */
trait TellDontAskScopes
{
    use CallableScopes;

    /**
     * Nested variable-to-query alias maps used when resolving conditions.
     *
     * @psalm-var list<array<string, list<array{receiver: string, receiverKey: string, method: string}>>>
     */
    private array $scopes = [];

    /**
     * Reset using the current analysis state.
     */
    private function reset(): void
    {
        $this->scopes = [[]];
    }

    /**
     * Clear using the current analysis state.
     */
    private function clear(): void
    {
        $this->scopes = [];
    }

    /**
     * Check the supplied input for scopes.
     */
    private function hasScopes(): bool
    {
        return $this->scopes !== [];
    }

    /**
     * Push scope using the current analysis state.
     */
    private function pushScope(): void
    {
        if ($this->scopes !== []) {
            $this->scopes[] = [];
        }
    }

    /**
     * Pop scope using the current analysis state.
     */
    private function popScope(): void
    {
        if ($this->scopes !== []) {
            array_pop($this->scopes);
        }
    }

    /**
     * Return the active query-alias scopes from outermost to innermost.
     *
     * @return list<array<string, list<array{receiver: string, receiverKey: string, method: string}>>>
     */
    private function all(): array
    {
        return $this->scopes;
    }

    /**
     * Associate a variable with query results in the active alias scope.
     *
     * @param list<array{receiver: string, receiverKey: string, method: string}> $questions
     */
    private function record(string $variable, array $questions): void
    {
        $scopeIndex = array_key_last($this->scopes);

        if ($scopeIndex === null) {
            return;
        }

        $top = $this->scopes[$scopeIndex];

        if ($questions === []) {
            unset($top[$variable]);
            $this->scopes[$scopeIndex] = $top;

            return;
        }

        $top[$variable] = $questions;
        $this->scopes[$scopeIndex] = $top;
    }

    /**
     * Receiver keys retain lexical binding versions without keeping AST nodes in collected facts.
     */
    private function bindReceiverKeys(Node $owner): void
    {
        if (! $owner instanceof Node\FunctionLike) {
            return;
        }

        $nodes = $this->bindingNodes($owner->getStmts() ?? []);
        $writes = [];
        $escapes = $this->incomingReferenceBindings($owner);
        $opaque = [];
        foreach ($nodes as $node) {
            $this->writtenReceiverBindings($node, $writes, $escapes, $opaque);
            $this->escapedReceiverBindings($node, $escapes);
            if ($this->hasOpaqueReceiverBindings($node)) {
                $opaque[] = $node->getEndFilePos();
            }
        }

        $this->markInternalReceivers($owner, $nodes, $writes);
        $events = ['writes' => $writes, 'escapes' => $escapes, 'opaque' => $opaque];
        foreach ($nodes as $node) {
            $name = $this->receiverSlot($node);
            if ($name !== null) {
                $this->stampReceiverBinding($node, $name, $events);
            }
        }
    }

    /**
     * A native parameter type only identifies the receiver until its binding changes.
     */
    private function markInternalReceivers(Node\FunctionLike $owner, array $nodes, array $writes): void
    {
        $internal = [];
        foreach ($owner->getParams() as $parameter) {
            $name = $parameter->var instanceof Expr\Variable ? $parameter->var->name : null;
            $type = $parameter->type;
            if (is_string($name) && $type instanceof Node\Name && class_exists($type->toString(), false) && (new \ReflectionClass($type->toString()))->isInternal()) {
                $internal[$name] = true;
            }
        }

        $this->markReflectedProperties($owner->getStmts() ?? [], $writes);
        $this->markVariables($nodes, array_diff_key($internal, $writes));
    }

    /**
     * Only the exact receiver expression inherits the native type.
     */
    private function markVariables(array $nodes, array $names): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Expr\Variable && is_string($node->name) && isset($names[$node->name])) {
                $node->setAttribute('sodaInternalReceiver', true);
            }
        }
    }

    /**
     * ReflectionClass::getProperties() yields ReflectionProperty instances.
     */
    private function markReflectedProperties(array $statements, array $writes): void
    {
        $previous = null;
        foreach ($statements as $statement) {
            $assignment = $previous instanceof Stmt\Expression ? $previous->expr : null;
            $previous = $statement;
            if (! $statement instanceof Stmt\Foreach_ || ! $statement->valueVar instanceof Expr\Variable) {
                continue;
            }

            $name = $statement->valueVar->name;
            if (is_string($name) && count($writes[$name] ?? []) === 1 && $this->isReflectedPropertyList($statement->expr, $assignment)) {
                $this->markVariables($this->bindingNodes($statement->stmts), [$name => true]);
            }
        }
    }

    /**
     * Accept a direct call or the immediately preceding assignment to the loop input.
     */
    private function isReflectedPropertyList(Expr $source, ?Expr $assignment): bool
    {
        if ($source instanceof Expr\Variable && $assignment instanceof Expr\Assign
            && $assignment->var instanceof Expr\Variable && $assignment->var->name === $source->name) {
            return $this->isReflectionCall($assignment->expr);
        }

        return $this->isReflectionCall($source);
    }

    /**
     * A project class with a getProperties method can expose its own domain objects.
     */
    private function isReflectionCall(Expr $source): bool
    {
        return $source instanceof Expr\MethodCall && ! $source->name instanceof Expr
            && $source->name->toLowerString() === 'getproperties'
            && $source->var instanceof Expr\New_ && $source->var->class instanceof Node\Name
            && in_array($source->var->class->toLowerString(), ['reflectionclass', 'reflectionobject'], true);
    }

    /**
     * Assignments take effect after their right-hand side has been evaluated.
     *
     * @param array<string,list<int>> $writes
     * @param array<string,list<int>> $escapes
     * @param list<int>               $opaque
     */
    private function writtenReceiverBindings(Node $node, array &$writes, array &$escapes, array &$opaque): void
    {
        foreach ($this->bindingTargets(ParameterWriteTargets::from($node)) as $target) {
            $position = $node instanceof Expr ? $node->getEndFilePos() : $target->getEndFilePos();
            if ($target instanceof Expr\Variable && ! is_string($target->name)) {
                $opaque[] = $position;
            }

            $name = $this->receiverSlot($target);
            if ($name !== null) {
                $this->recordBindingEvent($writes, $name, $position, $target);
                $this->unstableReceiverBinding($node, $name, $escapes);
            }
        }
    }

    /**
     * Loop targets and reference-bound names cannot establish an unchanged input value.
     *
     * @param array<string,list<int>> $escapes
     */
    private function unstableReceiverBinding(Node $node, string $name, array &$escapes): void
    {
        if ($node instanceof Stmt\Foreach_) {
            // A loop target can have different values on separate iterations of the same syntax.
            $this->recordBindingEvent($escapes, $name, $node->expr->getEndFilePos());

            return;
        }

        if (in_array($node->getType(), ['Stmt_Global', 'Stmt_Static', 'Expr_AssignRef'], true)) {
            $this->recordBindingEvent($escapes, $name, $node->getEndFilePos());
        }
    }

    /**
     * Unknown callees may modify direct variable arguments after argument evaluation.
     *
     * @param array<string,list<int>> $escapes
     */
    private function escapedReceiverBindings(Node $node, array &$escapes): void
    {
        $at = $node->getAttribute('sodaReceiverEscapeAt');
        if ($node instanceof Expr\AssignRef) {
            $at = $node->getEndFilePos();
        }

        if (is_int($at)) {
            $target = $node instanceof Expr\AssignRef ? $node->expr : $node;
            $name = $this->receiverSlot($target);
            if ($name !== null) {
                $this->recordBindingEvent($escapes, $name, $at, $target);
            }
        }

        $this->capturedReferenceBindings($node, $node->getStartFilePos(), $escapes);
    }

    /**
     * Dynamic execution can replace bindings without a direct assignment target.
     */
    private function hasOpaqueReceiverBindings(Node $node): bool
    {
        if (in_array($node->getType(), ['Expr_Eval', 'Expr_Include', 'Stmt_Goto'], true)) {
            return true;
        }

        return $node instanceof Expr\FuncCall && (! $node->name instanceof Node\Name || strtolower($node->name->getLast()) === 'extract');
    }

    /**
     * Every position remains available for the subsequent lexical comparison.
     *
     * @param array<string,list<int>> $events
     */
    private function recordBindingEvent(array &$events, string $name, int $position, ?Node $target = null): void
    {
        $events[$name] = [...($events[$name] ?? []), $position];
        $base = $this->indexedContainer($target);
        if ($base !== null) {
            $group = $base.'[*]';
            $events[$group] = [...($events[$group] ?? []), $position];
        }
    }

    /**
     * Equal receiver inputs require the same last write and no preceding reference escape.
     *
     * @param array{writes: array<string,list<int>>, escapes: array<string,list<int>>, opaque: list<int>} $events
     */
    private function stampReceiverBinding(Node $node, string $name, array $events): void
    {
        ['writes' => $writes, 'escapes' => $escapes, 'opaque' => $opaque] = $events;
        $position = $node->getStartFilePos();
        $changes = $writes[$name] ?? [];
        $references = $escapes[$name] ?? [];
        $base = $this->indexedContainer($node);
        if ($base !== null) {
            $overlap = $base.($name === $base.'[]' ? '[*]' : '[]');
            array_push($changes, ...($writes[$overlap] ?? []));
            array_push($references, ...($escapes[$overlap] ?? []));
        }

        $unsafe = array_filter([...$opaque, ...$references], static fn (int $event): bool => $event < $position);
        $preceding = array_filter($changes, static fn (int $event): bool => $event < $position);
        $version = $name.':'.max([-1, ...$preceding, ...$unsafe]);
        $node->setAttribute('sodaReceiverVersion', $version);
        $node->setAttribute('sodaReceiverBinding', $unsafe === [] || $name === 'this' ? $version : false);
    }
}
