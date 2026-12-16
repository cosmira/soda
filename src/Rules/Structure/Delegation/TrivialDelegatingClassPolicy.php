<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Structure\Delegation;

use Cosmira\Soda\Analysis\Complexity\StatementLists;
use Cosmira\Soda\Analysis\Usage\ParameterRead;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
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
     * Check the supplied input for only delegate state.
     */
    public function hasOnlyDelegateState(Class_ $class, string $delegate): bool
    {
        return $this->propertyNames($class) === [$delegate];
    }

    /**
     * Check that construction only assigns the delegated collaborator.
     */
    public function doesConstructorOnlyWireDelegate(Class_ $class, string $delegate): bool
    {
        $constructor = $class->getMethod('__construct');
        if (! $constructor instanceof ClassMethod) {
            return true;
        }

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

        foreach ($constructor->params as $parameter) {
            if (ParameterRead::isVariable($assignment->expr, $parameter)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Collect property names used to distinguish owned state from forwarding dependencies.
     *
     * @return list<string>
     */
    private function propertyNames(Class_ $class): array
    {
        $properties = [];

        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $item) {
                $properties[$item->name->toString()] = true;
            }
        }

        foreach ($class->getMethod('__construct')->params ?? [] as $parameter) {
            $isPromotedName = $parameter->flags !== 0 && $parameter->var instanceof Variable && is_string($parameter->var->name);
            if ($isPromotedName) {
                $properties[$parameter->var->name] = true;
            }
        }

        return array_keys($properties);
    }

    /**
     * Return the name of a direct property access on the current object.
     */
    private function propertyName(mixed $expression): ?string
    {
        $isDynamicProperty = ! $expression instanceof PropertyFetch || ! $expression->name instanceof Identifier;
        if ($isDynamicProperty) {
            return null;
        }

        $isOwnProperty = $expression->var instanceof Variable && $expression->var->name === 'this';

        return $isOwnProperty
            ? $expression->name->toString()
            : null;
    }
}
