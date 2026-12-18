<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use Cosmira\Soda\Analysis\Usage\ParameterWriteTargets;
use PhpParser\Node;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;

/** Tracks callable ownership, including suppressed anonymous scopes. */
trait CallableScopes
{
    /**
     * Stack of callable owners used to restore the enclosing scope after traversal.
     *
     * @var list<string|null>
     */
    private array $methodScopes = [];

    /**
     * Save the current callable owner and enter the next named or suppressed scope.
     */
    protected function enterMethodScope(ClassMethod|Function_ $node): ?string
    {
        $name = $this->resolveMethodName($node);
        $this->methodScopes[] = $name;

        return $name;
    }

    /**
     * Restore the enclosing callable owner after leaving its nested scope.
     */
    protected function leaveMethodScope(): void
    {
        array_pop($this->methodScopes);
    }

    /**
     * Suspend named-callable accounting while traversing an anonymous scope.
     */
    protected function enterClosure(): void
    {
        $this->methodScopes[] = null;
    }

    /**
     * Resume the enclosing scope after an anonymous callable.
     */
    protected function leaveClosure(): void
    {
        $this->leaveMethodScope();
    }

    /**
     * Return the qualified active method, or null while its accounting is suspended.
     */
    protected function currentMethod(): ?string
    {
        return $this->methodScopes === [] ? null : $this->methodScopes[array_key_last($this->methodScopes)];
    }

    /**
     * Resolve the qualified callable name, excluding abstract and anonymous class members.
     */
    protected function resolveMethodName(Node $node): ?string
    {
        if ($node instanceof Function_) {
            return ($node->namespacedName ?? null)?->toString();
        }

        if (! $node instanceof ClassMethod || $node->stmts === null) {
            return null;
        }

        $owner = $node->getAttribute('parent');
        $class = $owner instanceof ClassLike ? ($owner->namespacedName ?? null)?->toString() : null;

        return $class === null ? null : $class.'::'.$node->name->toString();
    }

    /**
     * Nested callable bindings belong to their own entry pass; reference captures still escape here.
     *
     * @param array<mixed> $values
     *
     * @return list<Node>
     */
    private function bindingNodes(array $values, ?Node $parent = null): array
    {
        $nodes = [];
        foreach ($values as $value) {
            if (is_array($value)) {
                array_push($nodes, ...$this->bindingNodes($value, $parent));

                continue;
            }

            if (! $value instanceof Node) {
                continue;
            }

            $nodes[] = $value;
            if ($value instanceof Node\Arg && $parent instanceof Node) {
                $value->value->setAttribute('sodaReceiverEscapeAt', $parent->getEndFilePos());
            }

            if ($value instanceof Node\FunctionLike || $value instanceof ClassLike) {
                continue;
            }

            $fields = get_object_vars($value);
            foreach ($value->getSubNodeNames() as $name) {
                array_push($nodes, ...$this->bindingNodes([$fields[$name]], $value));
            }
        }

        return $nodes;
    }

    /**
     * Literal offsets partition a container. A computed key can overlap any of them.
     */
    private function receiverSlot(Node $node): ?string
    {
        if ($node instanceof Node\Expr\Variable && is_string($node->name)) {
            return $node->name;
        }

        if ($node instanceof Node\Expr\PropertyFetch) {
            return $this->propertySlot($node);
        }

        if (! $node instanceof Node\Expr\ArrayDimFetch) {
            return null;
        }

        $base = $this->receiverSlot($node->var);
        $key = $node->dim;
        $literal = $key instanceof Node\Scalar\String_ || $key instanceof Node\Scalar\Int_;

        return $base === null ? null : $base.'['.($literal ? var_export((string) $key->value, true) : '').']';
    }

    /**
     * Quoting keeps a literal property like "a->b" distinct from two successive reads.
     */
    private function propertySlot(Node\Expr\PropertyFetch $node): ?string
    {
        $name = match (true) {
            $node->name instanceof Node\Identifier     => $node->name->toString(),
            $node->name instanceof Node\Scalar\String_ => $node->name->value,
            default                                    => null,
        };
        $base = $this->receiverSlot($node->var);

        return $base === null || $name === null ? null : $base.'->'.var_export($name, true);
    }

    /**
     * Destructuring writes each leaf, never the offset expressions that selected it.
     *
     * @return iterable<Node>
     */
    private function bindingTargets(Node $node): iterable
    {
        $targets = ParameterWriteTargets::from($node);
        while ($targets !== []) {
            $target = array_pop($targets);
            if ($target instanceof Node\Expr\List_ || $target instanceof Node\Expr\Array_) {
                foreach (array_filter($target->items) as $item) {
                    $targets[] = $item->value;
                }

                continue;
            }

            yield $target;
        }
    }

    /**
     * A write to any offset can invalidate a lookup with an unknown key.
     */
    private function indexedContainer(?Node $node): ?string
    {
        return $node instanceof Node\Expr\ArrayDimFetch ? $this->receiverSlot($node->var) : null;
    }
}
