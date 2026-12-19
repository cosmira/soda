<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Composition;

use Cosmira\Soda\Analysis\ClassFactsExtractor;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Compact method evidence shared by checks that must see trait and parent composition.
 *
 * @phpstan-import-type BehaviorTypes from BehaviorComposition
 * @phpstan-import-type Declaration from BehaviorComposition
 *
 * @phpstan-type Field array{visibility: string, type: ?string, untyped: bool, readonly: bool, blocked: bool, objectCache: bool}
 */
final class ClassBehaviorFacts
{
    use SingletonStorage;
    use TraitUseFacts;

    /**
     * Capture method behavior before releasing the file AST.
     *
     * @param list<Node> $nodes
     *
     * @return BehaviorTypes
     */
    public static function collect(array $nodes): array
    {
        $types = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, Stmt\ClassLike::class) as $class) {
            if ($class->name === null || $class instanceof Stmt\Interface_) {
                continue;
            }

            $name = ($class->namespacedName ?? $class->name)->toString();
            $key = strtolower($name);
            if (array_key_exists($key, $types)) {
                $types[$key] = ['ambiguous' => true] + $types[$key];

                continue;
            }

            $types[$key] = self::declaration($class, $name);
        }

        return $types;
    }

    /**
     * Collect behavior and field metadata from the same declaration.
     *
     * @return Declaration
     */
    private static function declaration(Stmt\ClassLike $class, string $name): array
    {
        $scope = $class instanceof Stmt\Trait_ ? null : strtolower($name);
        $fields = iterator_to_array(self::fields($class));
        $methods = [];
        foreach ($class->getMethods() as $method) {
            $slot = self::returnedSlot($method);
            $field = $slot === null ? null : $fields[$slot] ?? null;
            $methods[$method->name->toLowerString()] = MethodBehaviorFacts::collect($method, $name, $scope) + [
                'sharedReturn' => $field['objectCache'] ?? false,
            ];
        }

        return ['methods' => $methods] + self::fieldState($fields, $name) + [
            'name'      => $name, 'line' => $class->getStartLine(),
            'kind'      => $scope === null ? 'trait' : 'class',
            'parent'    => $class instanceof Stmt\Class_ ? ClassFactsExtractor::parentType($class) : null,
            'uses'      => self::traitUses($class),
            'unknown'   => self::hookLimitations($class),
            'contracts' => $class instanceof Stmt\Class_ ? array_map(strtolower(...), ClassFactsExtractor::implementedInterfaceNames($class)) : [],
            'abstract'  => $class instanceof Stmt\Class_ && $class->isAbstract(),
            'readonly'  => $class instanceof Stmt\Class_ && $class->isReadonly(),
        ];
    }

    /**
     * Each declared slot carries its own type and mutability through composition.
     *
     * @param array<string, Field> $fields
     *
     * @return array{
     *     properties: array<string, string>, propertyOrigins: array<string, string>, propertyTypes: array<string, string>,
     *     untypedProperties: array<string, bool>, readonlyProperties: array<string, bool>, blockedReads: array<string, bool>
     * }
     */
    private static function fieldState(array $fields, string $name): array
    {
        $properties = array_map(static fn (array $field): string => $field['visibility'], $fields);
        $native = array_map(static fn (array $field): ?string => $field['type'], $fields);

        return [
            'properties'         => $properties,
            'propertyOrigins'    => array_fill_keys(array_keys($properties), strtolower($name)),
            'propertyTypes'      => array_filter($native, static fn (?string $type): bool => $type !== null),
            'untypedProperties'  => array_map(static fn (array $field): bool => $field['untyped'], $fields),
            'readonlyProperties' => array_map(static fn (array $field): bool => $field['readonly'], $fields),
            'blockedReads'       => array_filter(array_map(static fn (array $field): bool => $field['blocked'], $fields)),
        ];
    }

    /**
     * Normalize declared and promoted fields before composing their ownership and behavior.
     *
     * @return iterable<string, Field>
     */
    private static function fields(Stmt\ClassLike $class): iterable
    {
        foreach ($class->getProperties() as $property) {
            $metadata = [
                'visibility' => $property->isPrivate() ? 'private' : 'public',
                'type'       => ClassFactsExtractor::namedType($property->type),
                'untyped'    => $property->type === null,
                'readonly'   => $property->isReadonly(),
                'blocked'    => ($property->hooks ?? []) !== [] || $property->isStatic(),
            ];
            foreach ($property->props as $item) {
                yield $item->name->toString() => [
                    ...$metadata,
                    'objectCache' => self::isEmptyStaticSlot($property->isStatic(), $item->default),
                ];
            }
        }

        foreach ($class->getMethod('__construct')->params ?? [] as $parameter) {
            if (! $parameter->isPromoted() || ! $parameter->var instanceof Expr\Variable || ! is_string($parameter->var->name)) {
                continue;
            }

            yield $parameter->var->name => [
                'visibility'  => $parameter->isPrivate() ? 'private' : 'public',
                'type'        => ClassFactsExtractor::namedType($parameter->type),
                'untyped'     => $parameter->type === null,
                'readonly'    => $parameter->isReadonly(),
                'blocked'     => ($parameter->hooks ?? []) !== [],
                'objectCache' => false,
            ];
        }
    }

    /**
     * A non-null initial scalar makes the object-construction fallback unreachable until another write.
     */
    private static function isEmptyStaticSlot(bool $static, ?Node $default): bool
    {
        return $static && (! $default instanceof Node || ($default instanceof ConstFetch && $default->name->toLowerString() === 'null'));
    }
}
