<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Structure\Delegation;

use Cosmira\Soda\Analysis\Complexity\StatementLists;
use Cosmira\Soda\Analysis\ForwardedCall;
use Cosmira\Soda\Analysis\Usage\ParameterRead;
use Illuminate\Support\Arr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Expression;

/**
 * Selects concrete shapes and verifies that their only state wires the delegated dependency.
 *
 * @internal
 */
final class TrivialDelegatingClassPolicy
{
    /**
     * Determine whether the concrete declaration can be inspected without composition.
     */
    public function isInspectableConcrete(Class_ $class): bool
    {
        return $class->name instanceof Identifier
            && ! $class->isAbstract()
            && ! $class->extends instanceof Name
            && $class->getTraitUses() === [];
    }

    /**
     * Identify the dependency that receives the unchanged arguments.
     */
    public function delegatedProperty(ClassMethod $method): ?string
    {
        $call = (new ForwardedCall)->of($method);
        if (! $call instanceof MethodCall || ! $call->name instanceof Identifier || $method->isStatic()) {
            return null;
        }

        return $this->propertyName($call->var);
    }

    /**
     * Hooks can transform the dependency during construction or access.
     */
    public function hasOnlyDelegateState(Class_ $class, string $delegate): bool
    {
        $properties = [];

        foreach ($class->getProperties() as $property) {
            if ($property->isStatic() || ($property->hooks ?? []) !== []) {
                return false;
            }

            foreach ($property->props as $item) {
                $properties[] = $item->name->toString();
            }
        }

        foreach ($class->getMethod('__construct')->params ?? [] as $parameter) {
            if (($parameter->hooks ?? []) !== []) {
                return false;
            }

            if ($parameter->isPromoted() && $parameter->var instanceof Variable) {
                $properties[] = $parameter->var->name;
            }
        }

        return $properties === [$delegate];
    }

    /**
     * Check that construction only assigns the delegated collaborator.
     */
    public function doesConstructorOnlyWireDelegate(Class_ $class, string $delegate): bool
    {
        $constructor = $class->getMethod('__construct');
        $statements = StatementLists::executable($constructor->stmts ?? []);

        if ($statements === []) {
            return true;
        }

        if (count($statements) !== 1 || ! $statements[0] instanceof Expression) {
            return false;
        }

        $assignment = $statements[0]->expr;
        if (! $assignment instanceof Assign || $this->propertyName($assignment->var) !== $delegate) {
            return false;
        }

        return Arr::first(
            $constructor->params ?? [],
            static fn (Param $parameter): bool => ParameterRead::isVariable($assignment->expr, $parameter),
        ) !== null;
    }

    /**
     * Return the name of a direct property access on the current object.
     */
    private function propertyName(mixed $expression): ?string
    {
        if (! $expression instanceof PropertyFetch || ! $expression->var instanceof Variable || $expression->var->name !== 'this') {
            return null;
        }

        return match (true) {
            $expression->name instanceof Identifier => $expression->name->toString(),
            $expression->name instanceof String_    => $expression->name->value,
            default                                 => null,
        };
    }
}
