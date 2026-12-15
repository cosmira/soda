<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use PhpParser\Modifiers;
use PhpParser\Node\Identifier;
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
        foreach ($node->getTraitUses() as $use) {
            foreach ($use->adaptations as $adaptation) {
                if ($adaptation instanceof Alias && $adaptation->newName instanceof Identifier) {
                    $aliases[$adaptation->newName->toLowerString()] = $adaptation->method->toLowerString();
                }
            }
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
        $aliases = [];
        foreach ($node->getTraitUses() as $traitUse) {
            foreach ($traitUse->adaptations as $adaptation) {
                $isAlias = $adaptation instanceof Alias;
                if (! $isAlias) {
                    continue;
                }

                if ($adaptation->newName === null) {
                    continue;
                }

                if (in_array($adaptation->newModifier, [Modifiers::PRIVATE, Modifiers::PROTECTED], true)) {
                    continue;
                }

                $aliases[] = $adaptation->newName->toString();
            }
        }

        return $aliases;
    }

    /**
     * Collect trait method adaptations that restrict public visibility.
     *
     * @return list<string>
     */
    public static function nonPublicTraitMethodNames(Class_|Trait_ $node): array
    {
        $hidden = [];
        foreach ($node->getTraitUses() as $traitUse) {
            foreach ($traitUse->adaptations as $adaptation) {
                $isAlias = $adaptation instanceof Alias;
                if (! $isAlias) {
                    continue;
                }

                if ($adaptation->newName !== null) {
                    continue;
                }

                if (in_array($adaptation->newModifier, [Modifiers::PRIVATE, Modifiers::PROTECTED], true)) {
                    $hidden[] = $adaptation->method->toString();
                }
            }
        }

        return $hidden;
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
