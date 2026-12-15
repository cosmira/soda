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
use PhpParser\Node\Stmt\ClassMethod;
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

        return [
            'kind'                => $node instanceof Trait_ ? 'trait' : 'class',
            'line'                => $node->getStartLine(),
            'loc'                 => $logicalLineMap?->countBetween($node->getStartLine(), $node->getEndLine())
                ?? $node->getEndLine() - $node->getStartLine() + 1,
            'methods'             => 0,
            'properties'          => self::countProperties($node),
            'public_methods'      => self::countPublicMethods($node),
            'dependencies'        => count($constructor->params ?? []),
            'construction'        => self::construction($node, $constructor),
            'efferent_coupling'   => 0,
            'traits'              => self::countTraits($node),
            'interfaces'          => $node instanceof Class_ ? count($node->implements) : 0,
            'namespace'           => $namespace,
            'namespace_depth'     => $depth,
        ];
    }

    /**
     * Count properties in the supplied syntax.
     */
    private static function countProperties(Class_|Trait_ $node): int
    {
        return count(PropertyMetrics::keys($node));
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

        return $name instanceof Name ? $name->toLowerString() : null;
    }

    /**
     * Return the declared parent class when one is present.
     */
    public static function parentType(Class_ $node): ?string
    {
        $isName = $node->extends instanceof Name;
        if (! $isName) {
            return null;
        }

        $resolved = $node->extends->getAttribute(self::RESOLVED_NAME);

        return $resolved instanceof Name ? $resolved->toString() : $node->extends->toString();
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
            $resolved = $name->getAttribute(self::RESOLVED_NAME);
            $result[] = $resolved instanceof Name ? $resolved->toString() : $name->toString();
        }

        return $result;
    }

    /**
     * Count public methods in the supplied syntax.
     */
    private static function countPublicMethods(Class_|Trait_ $node): int
    {
        $count = 0;
        foreach ($node->getMethods() as $m) {
            if ($m->isPublic()) {
                $count++;
            }
        }

        return $count;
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
                $resolved = $trait->getAttribute(self::RESOLVED_NAME);
                if ($resolved instanceof Name) {
                    $names[] = $resolved->toString();

                    continue;
                }

                $traitName = $trait->toString();
                [$namespace] = self::extractNamespace($node);
                $isQualifiedTrait = $namespace === '' || $trait->isFullyQualified();
                $names[] = $isQualifiedTrait
                    ? $traitName
                    : $namespace.'\\'.$traitName;
            }
        }

        return $names;
    }

    /**
     * Only a final standalone class with a public constructor forces direct construction.
     *
     * @return list<ConstructorInput>|null
     */
    private static function construction(Class_|Trait_ $node, ?ClassMethod $constructor): ?array
    {
        if (! $node instanceof Class_ || ! $node->isFinal() || $node->extends instanceof Name || $node->getTraitUses() !== []) {
            return null;
        }

        if (! $node->name instanceof Identifier || ! $constructor instanceof ClassMethod || ! $constructor->isPublic()) {
            return null;
        }

        $owner = ($node->namespacedName ?? $node->name)->toString();
        $dependencies = [];
        foreach ($constructor->params as $parameter) {
            $dependency = self::constructionParameter($parameter, $owner);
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
    private static function constructionParameter(Param $parameter, string $owner): ?array
    {
        $isRequired = ! $parameter->default instanceof Expr && ! $parameter->variadic && ! $parameter->byRef;
        if (! $isRequired || ! $parameter->type instanceof Name) {
            return null;
        }

        if (! $parameter->var instanceof Variable || ! is_string($parameter->var->name)) {
            return null;
        }

        $target = $parameter->type->isSpecialClassName() ? strtolower($owner) : $parameter->type->toLowerString();

        return ['target' => $target, 'parameter' => $parameter->var->name, 'line' => $parameter->getStartLine()];
    }

    /**
     * Count traits in the supplied syntax.
     */
    private static function countTraits(Class_|Trait_ $node): int
    {
        $count = 0;
        foreach ($node->getTraitUses() as $traitUse) {
            $count += count($traitUse->traits);
        }

        return $count;
    }

    /**
     * Derive the namespace name and depth from the qualified declaration name.
     *
     * @return array{0: string, 1: int}
     */
    private static function extractNamespace(Class_|Trait_ $node): array
    {
        $isPresent = isset($node->namespacedName);
        if (! $isPresent) {
            return ['', 0];
        }

        $full = $node->namespacedName->toString();
        $parts = explode('\\', $full);
        $hasNoNamespace = count($parts) <= 1;
        if ($hasNoNamespace) {
            return ['', 0];
        }

        array_pop($parts);

        return [implode('\\', $parts), count($parts)];
    }
}
