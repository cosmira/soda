<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use PhpParser\Modifiers;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\TraitUseAdaptation\Alias;

/**
 * Resolve method precedence, aliases and visibility changes from trait uses.
 *
 * @phpstan-type Adaptation array{kind: 'alias', method: string, trait: ?string, alias: ?string, visibility: ?string}
 *   |array{kind: 'precedence', method: string, trait: string, instead: list<string>}
 */
final class TraitAdaptations
{
    /**
     * Preserve aliases of every visibility when computing the effective method count.
     *
     * @return array<string, string>
     */
    public static function methodAliases(Class_|Trait_ $node): array
    {
        $aliases = [];
        foreach (self::aliases($node) as $alias) {
            if ($alias->newName === null) {
                continue;
            }

            $aliases[$alias->newName->toLowerString()] = $alias->method->toLowerString();
        }

        return $aliases;
    }

    /**
     * Collect trait aliases explicitly exposed with public visibility.
     *
     * @return list<string>
     */
    public static function publicTraitAliasNames(Class_|Trait_ $node): array
    {
        $names = [];
        foreach (self::aliases($node) as $alias) {
            if ($alias->newName === null || self::hasNonPublicModifier($alias)) {
                continue;
            }

            $names[] = $alias->newName->toString();
        }

        return $names;
    }

    /**
     * Collect trait method adaptations that restrict public visibility.
     *
     * @return list<string>
     */
    public static function nonPublicTraitMethodNames(Class_|Trait_ $node): array
    {
        $names = [];
        foreach (self::aliases($node) as $alias) {
            if ($alias->newName !== null || ! self::hasNonPublicModifier($alias)) {
                continue;
            }

            $names[] = $alias->method->toString();
        }

        return $names;
    }

    /**
     * Precedence clauses select an implementation and never create aliases.
     *
     * @return iterable<Alias>
     */
    private static function aliases(Class_|Trait_ $node): iterable
    {
        foreach ($node->getTraitUses() as $use) {
            foreach ($use->adaptations as $adaptation) {
                if ($adaptation instanceof Alias) {
                    yield $adaptation;
                }
            }
        }
    }

    /**
     * An alias can preserve visibility or change it to a non-public level.
     */
    private static function hasNonPublicModifier(Alias $alias): bool
    {
        return in_array($alias->newModifier, [Modifiers::PRIVATE, Modifiers::PROTECTED], true);
    }

    /**
     * Apply insteadof exclusions without removing the originals available to aliases.
     *
     * @template T
     *
     * @param array<string, array<string, T>> $sources
     * @param list<Adaptation>                $adaptations
     *
     * @return array<string, array<string, T>>
     */
    public static function selectMethods(array $sources, array $adaptations): array
    {
        foreach ($adaptations as $adaptation) {
            if ($adaptation['kind'] !== 'precedence') {
                continue;
            }

            $method = $adaptation['method'];
            $candidates = $sources[$method] ?? [];
            foreach ($adaptation['instead'] as $excluded) {
                unset($candidates[$excluded]);
            }

            $sources[$method] = $candidates;
        }

        return $sources;
    }
}
