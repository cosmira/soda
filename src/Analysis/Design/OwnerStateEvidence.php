<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Design;

use PhpParser\Modifiers;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt;

/**
 * Captures declared state and rejects unresolved composition.
 *
 * @phpstan-type OwnerState array{properties: array<string, bool>, contracts: array, eligible: bool, numericFields: array<string, string>}
 * @phpstan-type ConstructorInput array{target: string, parameter: string, line: int}
 * @phpstan-type Accesses list<array{'method'|'property', string}>
 * @phpstan-type OwnerMethod array{
 *     name: string, line: int, public: bool, static: bool, parameterCount: int,
 *     fields: list<string>, writes: list<string>, order: int, visibility: string, body: string,
 *     setter: array{field: string, parameter: string}|null, final: bool,
 *     configuration: bool, getter: ?string, numericGetter: bool, unknown: bool, params: array<string, string>,
 *     foreign: array<string, Accesses>, calls: list<string>, meaningful: bool, foreignWrites: bool, ...
 * }
 * @phpstan-type OwnerType array{
 *     name: string, line: int, eligible: bool, final: bool,
 *     construction: list<ConstructorInput>|null, constructorEmpty: bool, properties: array<string, bool>,
 *     propertyContracts: array, methods: array<string, OwnerMethod>, ...
 * }
 *
 * @internal
 */
trait OwnerStateEvidence
{
    /**
     * Method name of the PHP constructor protocol hook.
     */
    private const CONSTRUCTOR = '__construct';

    /**
     * Keep declared state contracts beside the independent method evidence.
     *
     * @return OwnerType
     */
    private function type(Stmt\Class_ $class, string $name): array
    {
        $state = $this->ownerState($class);
        $methods = [];
        $eligible = ! $class->isAbstract() && ! $class->extends instanceof Name && $class->implements === [] && $class->getTraitUses() === [];
        foreach ($class->getMethods() as $method) {
            $methodName = $method->name->toLowerString();
            if ($methodName === self::CONSTRUCTOR) {
                continue;
            }

            $eligible = $eligible && ! str_starts_with($methodName, '__');
            $methods[$methodName] = $this->method($method, count($methods), $state);
        }

        $constructor = $class->getMethod(self::CONSTRUCTOR);
        $empty = ($constructor->stmts ?? []) === [] && ($constructor->params ?? []) === [];

        return [
            'name'             => $name, 'line' => $class->getStartLine(), 'eligible' => $eligible && $state['eligible'], 'final' => $class->isFinal(),
            'construction'     => $this->construction($class, $name),
            'constructorEmpty' => $empty, 'properties' => $state['properties'], 'propertyContracts' => $state['contracts'], 'methods' => $methods,
        ];
    }

    /**
     * Exact local construction excludes substitution, inherited signatures and composed constructors.
     *
     * @return list<ConstructorInput>|null
     */
    private function construction(Stmt\Class_ $class, string $name): ?array
    {
        $constructor = $class->getMethod(self::CONSTRUCTOR);
        $isDirect = $class->isFinal() && ! $class->extends instanceof Name && $class->getTraitUses() === [];
        $isPublic = $constructor instanceof Stmt\ClassMethod && $constructor->isPublic();
        if (! $isDirect || ! $isPublic || ! $constructor instanceof Stmt\ClassMethod) {
            return null;
        }

        $dependencies = [];
        foreach ($constructor->params as $parameter) {
            $dependency = $this->constructionParameter($parameter, $name);
            if ($dependency !== null) {
                $dependencies[] = $dependency;
            }
        }

        return $dependencies;
    }

    /**
     * Optional, polymorphic and reference inputs do not force one concrete object to exist first.
     *
     * @return ConstructorInput|null
     */
    private function constructionParameter(Param $parameter, string $owner): ?array
    {
        $isRequired = ! $parameter->default instanceof Expr && ! $parameter->variadic && ! $parameter->byRef;
        if (! $isRequired || ! $parameter->type instanceof Name) {
            return null;
        }

        if (! $parameter->var instanceof Expr\Variable || ! is_string($parameter->var->name)) {
            return null;
        }

        $target = $parameter->type->isSpecialClassName() ? strtolower($owner) : $parameter->type->toLowerString();

        return ['target' => $target, 'parameter' => $parameter->var->name, 'line' => $parameter->getStartLine()];
    }

    /**
     * Retain field types and defaults so identical bodies over different state do not merge.
     *
     * @return OwnerState
     */
    private function ownerState(Stmt\Class_ $class): array
    {
        $properties = [];
        $contracts = [];
        $eligible = true;
        foreach ($class->getProperties() as $property) {
            $eligible = $eligible && ! $property->isStatic() && $property->hooks === [];
            foreach ($property->props as $item) {
                $name = $item->name->toString();
                $variables = [];
                $properties[$name] = $property->isPublic();
                $contracts[$name] = $this->syntax([$property->type, $item->default, $property->flags], $variables);
            }
        }

        foreach ($class->getMethod(self::CONSTRUCTOR)->params ?? [] as $parameter) {
            if ($parameter->flags === 0 || ! $parameter->var instanceof Expr\Variable || ! is_string($parameter->var->name)) {
                continue;
            }

            $variables = [];
            $properties[$parameter->var->name] = ($parameter->flags & Modifiers::PUBLIC) !== 0;
            $contracts[$parameter->var->name] = $this->syntax([$parameter->type, $parameter->default, $parameter->flags], $variables);
            $eligible = $eligible && $parameter->hooks === [];
        }

        return ['properties' => $properties, 'contracts' => $contracts, 'eligible' => $eligible, 'numericFields' => $this->numericFields($class)];
    }

    /**
     * Keep mutable numeric storage separate from the general state contracts.
     *
     * @return array<string, string>
     */
    private function numericFields(Stmt\Class_ $class): array
    {
        if ($class->isReadonly()) {
            return [];
        }

        $fields = $this->promotedNumericFields($class->getMethod(self::CONSTRUCTOR)->params ?? []);
        foreach ($class->getProperties() as $property) {
            $numeric = $this->numericType($property->type);
            if ($property->isReadonly() || $numeric === null) {
                continue;
            }

            foreach ($property->props as $item) {
                $fields[$item->name->toString()] = $numeric;
            }
        }

        return $fields;
    }

    /**
     * Recognize promoted fields without treating ordinary constructor inputs as storage.
     *
     * @param array<array-key, Param> $parameters
     *
     * @return array<string, string>
     */
    private function promotedNumericFields(array $parameters): array
    {
        $fields = [];
        foreach ($parameters as $parameter) {
            $mutable = $parameter->flags !== 0 && ($parameter->flags & Modifiers::READONLY) === 0;
            $numeric = $this->numericType($parameter->type);
            $named = $parameter->var instanceof Expr\Variable && is_string($parameter->var->name);
            if ($mutable && $named && $numeric !== null) {
                $fields[$parameter->var->name] = $numeric;
            }
        }

        return $fields;
    }

    /**
     * Keep declaration contracts and proved syntax relationships in one scalar method row.
     *
     * @param OwnerState $state
     *
     * @return OwnerMethod
     */
    private function method(Stmt\ClassMethod $method, int $order, array $state): array
    {
        $variables = ['this' => 'owner'];
        $unknown = $method->byRef;
        foreach (array_values($method->params) as $index => $parameter) {
            if ($parameter->var instanceof Expr\Variable && is_string($parameter->var->name)) {
                $variables[$parameter->var->name] = 'parameter:'.$index;
            }

            $unknown = $unknown || $parameter->byRef || $parameter->variadic;
        }

        $body = array_values(array_filter($method->stmts ?? [], static fn (Stmt $statement): bool => $statement->getType() !== 'Stmt_Nop'));
        $relations = $this->methodRelations($body, $state['properties']);
        $getter = $this->getter($method, $body);
        $signature = $this->syntax([$method->attrGroups, $method->byRef, $method->params, $method->returnType, $body], $variables);

        return [
            'name'           => $method->name->toString(), 'line' => $method->getStartLine(), 'order' => $order,
            'visibility'     => match (true) {
                $method->isPublic() => 'public', $method->isProtected() => 'protected', default => 'private'
            },
            'public'         => $method->isPublic(), 'static' => $method->isStatic(), 'final' => $method->isFinal(), 'params' => $this->ownerParameters($method),
            'parameterCount' => count($method->params), ...$relations,
            'unknown'        => $unknown || $relations['unknown'], 'body' => hash('sha256', serialize($signature)),
            'getter'         => $getter, 'configuration' => $this->isConfiguration($method, $body),
            'numericGetter'  => $this->isNumericGetter($method->returnType, $getter, $state['numericFields']),
            'setter'         => $this->setter($method, $body),
        ];
    }
}
