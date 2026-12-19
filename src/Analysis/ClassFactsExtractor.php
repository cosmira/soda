<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use function array_pop;
use function count;
use function explode;
use function implode;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Trait_;

/**
 * @phpstan-import-type ClassFacts from FileFacts
 * @phpstan-import-type ConstructorInput from FileFacts
 */
final class ClassFactsExtractor
{
    /**
     * Attribute key carrying the name resolver's fully qualified name.
     */
    private const RESOLVED_NAME = 'resolvedName';

    /**
     * Build structural facts for a class or trait from its declaration.
     *
     * @return ClassFacts
     */
    public static function extract(Class_|Trait_ $node, ?LogicalLineMap $logicalLineMap = null): array
    {
        [$namespace, $depth] = self::extractNamespace($node);
        $constructor = $node->getMethod('__construct');
        $properties = PropertyMetrics::keys($node);
        $methods = self::publicMethodNames($node);
        $traits = self::usedTraitNames($node);

        return [
            'kind'                => $node instanceof Trait_ ? 'trait' : 'class',
            'line'                => $node->getStartLine(),
            'loc'                 => $logicalLineMap?->countBetween($node->getStartLine(), $node->getEndLine())
                ?? $node->getEndLine() - $node->getStartLine() + 1,
            'methods'             => 0,
            'properties'          => count($properties),
            'property_keys'       => $properties,
            'public_methods'      => count($methods),
            'public_method_names' => $methods,
            'dependencies'        => count($constructor->params ?? []),
            'construction'        => $constructor?->isPublic() ? self::construction($node, $constructor->params) : null,
            'efferent_coupling'   => 0,
            'traits'              => count($traits),
            'trait_names'         => $traits,
            'interfaces'          => $node instanceof Class_ ? count($node->implements) : 0,
            'namespace'           => $namespace,
            'namespace_depth'     => $depth,
        ];
    }

    /**
     * PHP-Parser can replace the name node or keep its target in an attribute.
     *
     * @internal
     */
    public static function resolvedName(Name $name): Name
    {
        $resolved = $name->getAttribute(self::RESOLVED_NAME);

        return $resolved instanceof Name ? $resolved : $name;
    }

    /**
     * A nullable receiver still names one class, regardless of the position of null.
     *
     * @internal
     */
    public static function namedType(?Node $type): ?string
    {
        if ($type instanceof Node\UnionType) {
            $members = array_values(array_filter(
                $type->types,
                static fn (Node $part): bool => ! $part instanceof Identifier || $part->toLowerString() !== 'null',
            ));

            return count($members) === 1 ? self::namedType($members[0]) : null;
        }

        $name = $type instanceof Node\NullableType ? $type->type : $type;

        return $name instanceof Name ? self::resolvedName($name)->toLowerString() : null;
    }

    /**
     * An object satisfies the owner contract only when every non-null alternative requires it.
     *
     * @internal
     */
    public static function isOwnerType(Node $type, string $owner): bool
    {
        return match (true) {
            $type instanceof Node\UnionType        => self::isOwnerUnion($type, $owner),
            $type instanceof Node\IntersectionType => array_filter($type->types, static fn (Node $member): bool => self::isOwnerType($member, $owner)) !== [],
            default                                => in_array(self::namedType($type), ['self', 'static', strtolower($owner)], true),
        };
    }

    /**
     * A nullable alternative does not introduce another possible object type.
     */
    private static function isOwnerUnion(Node\UnionType $type, string $owner): bool
    {
        $members = array_filter(
            $type->types,
            static fn (Node $member): bool => ! $member instanceof Identifier || $member->toLowerString() !== 'null',
        );

        return $members !== [] && array_filter($members, static fn (Node $member): bool => ! self::isOwnerType($member, $owner)) === [];
    }

    /**
     * Return the declared parent class when one is present.
     */
    public static function parentType(Class_ $node): ?string
    {
        return $node->extends instanceof Name ? self::resolvedName($node->extends)->toString() : null;
    }

    /**
     * Return resolved names of interfaces implemented by the class.
     *
     * @return list<string>
     */
    public static function implementedInterfaceNames(Class_ $node): array
    {
        return self::resolvedNames($node->implements);
    }

    /**
     * Return resolved names of parent interfaces.
     *
     * @return list<string>
     */
    public static function extendedInterfaceNames(Interface_ $node): array
    {
        return self::resolvedNames($node->extends);
    }

    /**
     * Prefer resolved qualified names while retaining unresolved declarations.
     *
     * @param Name[] $names
     *
     * @return list<string>
     */
    private static function resolvedNames(array $names): array
    {
        $result = [];
        foreach ($names as $name) {
            $result[] = self::resolvedName($name)->toString();
        }

        return $result;
    }

    /**
     * Collect the names of public methods declared by this class or trait.
     *
     * @return list<string>
     */
    public static function publicMethodNames(Class_|Trait_ $node): array
    {
        $names = [];

        foreach ($node->getMethods() as $method) {
            if ($method->isPublic()) {
                $names[] = $method->name->toString();
            }
        }

        return $names;
    }

    /**
     * Collect qualified names of traits directly imported by this declaration.
     *
     * @return list<string>
     */
    public static function usedTraitNames(Class_|Trait_ $node): array
    {
        $names = [];

        foreach ($node->getTraitUses() as $traitUse) {
            foreach ($traitUse->traits as $trait) {
                $name = self::resolvedName($trait);
                if ($name->isFullyQualified() || $name !== $trait) {
                    $names[] = $name->toString();

                    continue;
                }

                [$namespace] = self::extractNamespace($node);
                $names[] = $namespace === '' ? $name->toString() : $namespace.'\\'.$name->toString();
            }
        }

        return $names;
    }

    /**
     * Only a final standalone class with a public constructor forces direct construction.
     *
     * @param Param[] $parameters
     *
     * @return list<ConstructorInput>|null
     */
    private static function construction(Class_|Trait_ $node, array $parameters): ?array
    {
        if (! $node instanceof Class_ || ! $node->isFinal() || $node->extends instanceof Name || $node->getTraitUses() !== []) {
            return null;
        }

        if (! $node->name instanceof Identifier) {
            return null;
        }

        $owner = CallableIdentity::type($node);
        $dependencies = [];
        foreach ($parameters as $parameter) {
            array_push($dependencies, ...self::constructionParameter($parameter, $owner));
        }

        return $dependencies;
    }

    /**
     * Optional and reference inputs do not require a separate object to exist first.
     *
     * @return list<ConstructorInput>
     */
    private static function constructionParameter(Param $parameter, string $owner): array
    {
        if ($parameter->default instanceof Expr || $parameter->variadic || $parameter->byRef) {
            return [];
        }

        $name = $parameter->var instanceof Variable ? $parameter->var->name : null;
        if (! is_string($name)) {
            return [];
        }

        return array_map(
            static fn (string $target): array => ['target' => $target, 'parameter' => $name, 'line' => $parameter->getStartLine()],
            array_keys(self::requiredConstructionTargets($parameter->type, $owner)),
        );
    }

    /**
     * Intersections require every member; unions require only the names common to all alternatives.
     *
     * @return array<string, true>
     */
    private static function requiredConstructionTargets(?Node $type, string $owner): array
    {
        if ($type instanceof Name) {
            $target = $type->isSpecialClassName() ? strtolower($owner) : self::resolvedName($type)->toLowerString();

            return [$target => true];
        }

        if (! $type instanceof Node\IntersectionType && ! $type instanceof Node\UnionType) {
            return [];
        }

        $members = array_map(static fn (Node $member): array => self::requiredConstructionTargets($member, $owner), $type->types);
        if ($type instanceof Node\IntersectionType) {
            return array_merge(...array_values($members));
        }

        return $members === [] ? [] : array_intersect_key(...array_values($members));
    }

    /**
     * Derive the namespace name and depth from the qualified declaration name.
     *
     * @return array{0: string, 1: int}
     */
    private static function extractNamespace(Class_|Trait_ $node): array
    {
        $full = CallableIdentity::type($node);
        $parts = explode('\\', $full);
        array_pop($parts);

        return [implode('\\', $parts), count($parts)];
    }
}
