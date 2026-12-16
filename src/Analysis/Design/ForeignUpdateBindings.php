<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Design;

use Cosmira\Soda\Analysis\CallableIdentity;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Tracks assignments and escapes that can change the identity of local receivers.
 *
 * @phpstan-type Bindings array<string, array{type: string, identity: string}>
 * @phpstan-type Context array{
 *     bindings: Bindings, numeric: array<string, string>,
 *     name: string, receiver?: string
 * }
 *
 * @internal
 */
trait ForeignUpdateBindings
{
    use DesignSyntax;

    /**
     * Recognize a named local assignment without claiming a value's type.
     *
     * @return array{receiver: string, value: Expr}|null
     */
    private function localAssignment(Stmt $statement): ?array
    {
        if (! $statement instanceof Stmt\Expression || ! $statement->expr instanceof Expr\Assign) {
            return null;
        }

        $assignment = $statement->expr;
        $named = $assignment->var instanceof Expr\Variable && is_string($assignment->var->name);

        return $named ? ['receiver' => $assignment->var->name, 'value' => $assignment->expr] : null;
    }

    /**
     * An operation on a reassigned parameter may affect a different owner.
     *
     * @return array<string, string>
     */
    private function ownerParameters(Stmt\ClassMethod $method): array
    {
        $types = $this->parameterTypes($method);

        $writes = $types === [] ? [] : $this->assignedVariables($method->stmts ?? []);

        return $writes === null ? [] : array_diff_key($types, $writes);
    }

    /**
     * Distinct parameters can refer to different instances of the same type.
     *
     * @param array<string, int> $assignments
     *
     * @return Bindings
     */
    private function receiverBindings(Stmt\ClassMethod|Stmt\Function_ $callable, array $assignments): array
    {
        $bindings = [];
        foreach (array_diff_key($this->parameterTypes($callable), $assignments) as $name => $type) {
            $bindings[$name] = ['type' => $type, 'identity' => $name];
        }

        return $bindings;
    }

    /**
     * Keep arithmetic evidence limited to explicitly numeric scalar contracts.
     */
    private function numericType(?Node $type): ?string
    {
        if ($type instanceof Node\UnionType) {
            $parts = [];
            foreach ($type->types as $member) {
                $numeric = $this->numericType($member);
                if ($numeric === null) {
                    return null;
                }

                $parts[] = $numeric;
            }

            sort($parts);

            return implode('|', $parts);
        }

        $name = $type instanceof Node\Identifier ? strtolower($type->toString()) : null;

        return in_array($name, ['int', 'float'], true) ? $name : null;
    }

    /**
     * Accept explicitly numeric, non-reference, stable parameters only.
     *
     * @param Node\Param[]       $parameters
     * @param array<string, int> $assignments
     *
     * @return array<string, string>
     */
    private function numericUpdateInputs(array $parameters, array $assignments): array
    {
        $numeric = [];
        foreach ($parameters as $parameter) {
            $name = $parameter->var instanceof Expr\Variable ? $parameter->var->name : null;
            $type = $this->numericType($parameter->type);
            if (! is_string($name) || $type === null) {
                continue;
            }

            $stable = ! $parameter->byRef && ! $parameter->variadic && ! array_key_exists($name, $assignments);
            if ($stable) {
                $numeric[$name] = $type;
            }
        }

        return $numeric;
    }

    /**
     * Establish an alias only when its sole assignment precedes the read.
     *
     * @param Bindings           $bindings
     * @param array<string, int> $assignments
     *
     * @return Bindings
     */
    private function withReceiverAlias(Stmt $statement, array $bindings, array $assignments): array
    {
        $alias = $this->localAssignment($statement);
        if ($alias === null) {
            return $bindings;
        }

        $value = $alias['value'];
        if (! $value instanceof Expr\Variable || ! is_string($value->name)) {
            return $bindings;
        }

        $source = $bindings[$value->name] ?? null;
        $target = $alias['receiver'];
        if ($source !== null && ($assignments[$target] ?? 0) === 1) {
            $bindings[$target] = $source;
        }

        return $bindings;
    }

    /**
     * A dynamic write can replace any binding. The invocation being measured consumes
     * its arguments before the callee can rebind them.
     *
     * @param Stmt[] $statements
     *
     * @return array<string, int>|null
     */
    private function assignedVariables(array $statements, ?Expr\MethodCall $invocation = null): ?array
    {
        $assignments = [];
        foreach ($this->bodyNodes($statements) as $node) {
            if ($this->canReplaceLocals($node)) {
                return null;
            }

            if ($node instanceof Node\Arg && ! in_array($node, $invocation->args ?? [], true)) {
                $value = $node->value;
                if ($value instanceof Expr\Variable && is_string($value->name)) {
                    $assignments[$value->name] = 2;
                }
            }

            foreach ($this->writtenVariables($node) as $variable) {
                $name = $variable->name;
                if (! is_string($name)) {
                    return null;
                }

                $assignments[$name] = ($assignments[$name] ?? 0) + 1;
            }
        }

        return $assignments;
    }

    /**
     * Included code and extract execute in the caller's symbol table.
     */
    private function canReplaceLocals(Node $node): bool
    {
        if (in_array($node->getType(), ['Expr_Include', 'Expr_Eval'], true)) {
            return true;
        }

        return $node instanceof Expr\FuncCall && $node->name instanceof Node\Name
            && $node->name->toLowerString() === 'extract' && CallableIdentity::isInvocation($node);
    }
}
