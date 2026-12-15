<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Design;

use Cosmira\Soda\Analysis\Usage\ParameterWriteTargets;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Tracks assignments and escapes that can change the identity of local receivers.
 *
 * @phpstan-type Bindings array<string, array{type: string, identity: string}>
 * @phpstan-type Context array{
 *     bindings: Bindings, numeric: array<string, string>,
 *     assignments: array<string, int>, name: string, receiver?: string
 * }
 *
 * @internal
 */
trait ForeignUpdateBindings
{
    /**
     * Keep numeric inputs and owner identities separate from mutable local bindings.
     *
     * @return Context
     */
    private function updateBindings(Stmt\ClassMethod|Stmt\Function_ $callable, string $identity): array
    {
        $assignments = $this->updateAssignments($callable->stmts ?? []);

        return ['name' => $identity, 'bindings' => $this->receiverBindings($callable, $assignments), 'numeric' => $this->numericUpdateInputs($callable->params, $assignments), 'assignments' => $assignments];
    }

    /**
     * An operation on a reassigned parameter may affect a different owner.
     *
     * @return array<string, string>
     */
    private function ownerParameters(Stmt\ClassMethod $method): array
    {
        $types = $this->parameterTypes($method);

        return $types === [] ? [] : array_diff_key($types, $this->assignedVariables($method->stmts ?? []));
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
        $value = $alias['value'] ?? null;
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
     * Detect local reassignment and mutation without attributing nested scope writes to the caller.
     *
     * @param Stmt[] $statements
     *
     * @return array<string, int>
     */
    private function assignedVariables(array $statements): array
    {
        $assignments = [];
        foreach ($this->bodyNodes($statements) as $node) {
            $targets = ParameterWriteTargets::from($node);
            if ($node instanceof Expr\AssignRef) {
                $targets[] = $node->expr;
            }

            if ($node instanceof Expr\Closure) {
                array_push($targets, ...$this->updateReferenceCaptures($node));
            }

            foreach ($targets as $target) {
                foreach (array_keys(ParameterWriteTargets::bindings($target)) as $name) {
                    $assignments[$name] = ($assignments[$name] ?? 0) + 1;
                }
            }
        }

        return $assignments;
    }

    /**
     * Arithmetic inputs passed to unknown functions may escape by reference.
     *
     * @param Stmt[] $statements
     *
     * @return array<string, int>
     */
    private function updateAssignments(array $statements): array
    {
        $assignments = $this->assignedVariables($statements);
        foreach ($this->bodyNodes($statements) as $node) {
            if ($node instanceof Node\Arg && $node->value instanceof Expr\Variable && is_string($node->value->name)) {
                $assignments[$node->value->name] = 2;
            }
        }

        return $assignments;
    }

    /**
     * A closure may rebind captured variables even though its body is a separate scope.
     *
     * @return list<Expr\Variable>
     */
    private function updateReferenceCaptures(Expr\Closure $closure): array
    {
        $targets = [];
        foreach ($closure->uses as $use) {
            if ($use->byRef) {
                $targets[] = $use->var;
            }
        }

        return $targets;
    }
}
