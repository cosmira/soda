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
     * Return the qualified active method, or null while its accounting is suspended.
     */
    protected function currentMethod(): ?string
    {
        $name = end($this->methodScopes);

        return $name === false ? null : $name;
    }

    /**
     * Resolve the qualified callable name, excluding abstract and anonymous class members.
     */
    protected function resolveMethodName(Node $node): ?string
    {
        if ($node instanceof Function_) {
            return ($node->namespacedName ?? null)?->toString();
        }

        $attributes = $node->getAttributes();
        if (! $node instanceof ClassMethod || $node->stmts === null || ! (($attributes['parent'] ?? null) instanceof ClassLike)) {
            return null;
        }

        $class = ($attributes['parent']->namespacedName ?? null)?->toString();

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
                array_push($nodes, ...$this->bindingNodes([$fields[$name] ?? null], $value));
            }
        }

        return $nodes;
    }

    /**
     * Literal offsets partition a container. A computed key can overlap any of them.
     */
    private function receiverSlot(Node $node): ?string
    {
        if (! $node instanceof Node\Expr\ArrayDimFetch) {
            return $this->namedReceiverSlot($node);
        }

        $base = $this->receiverSlot($node->var);
        $key = $node->dim;
        $fields = $key instanceof Node ? get_object_vars($key) : [];
        $literals = array_filter($fields, static fn (mixed $value): bool => $value instanceof Node\Scalar\Int_);
        $operand = $literals['expr'] ?? null;
        $values = array_map(static fn (mixed $value): ?string => is_int($value) || is_string($value) ? (string) $value : null, $fields);
        $literal = match ($key?->getType()) {
            'Scalar_String', 'Scalar_Int' => $values['value'] ?? null,
            'Expr_UnaryPlus'              => $operand?->value,
            'Expr_UnaryMinus'             => $operand === null ? null : -$operand->value,
            default                       => null,
        };

        return $base === null ? null : $base.'['.($literal === null ? '' : var_export((string) $literal, true)).']';
    }

    /**
     * Keep variable names and quoted property paths distinct from computed receivers.
     */
    private function namedReceiverSlot(Node $node): ?string
    {
        if ($node instanceof Node\Expr\Variable) {
            return is_string($node->name) ? $node->name : null;
        }

        if (! in_array($node->getType(), ['Expr_PropertyFetch', 'Expr_NullsafePropertyFetch'], true)) {
            return null;
        }

        $fields = get_object_vars($node);
        $name = match (true) {
            ($fields['name'] ?? null) instanceof Node\Identifier     => $fields['name']->toString(),
            ($fields['name'] ?? null) instanceof Node\Scalar\String_ => $fields['name']->value,
            default                                                  => null,
        };
        $base = ($fields['var'] ?? null) instanceof Node ? $this->receiverSlot($fields['var']) : null;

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
