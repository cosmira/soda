<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Composition;

use Cosmira\Soda\Analysis\ClassFactsExtractor;
use Cosmira\Soda\Analysis\TraitAdaptations;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Stmt;

/**
 * Method usage and cohesion must compose the same aliases and visibility.
 *
 * @internal
 *
 * @phpstan-import-type TraitImport from \Cosmira\Soda\Analysis\InheritedParameterContracts
 * @phpstan-import-type Adaptation from TraitAdaptations
 * @phpstan-import-type TraitGroup from BehaviorComposition
 */
trait TraitUseFacts
{
    /**
     * Both graphs lack accessor edges for ordinary and promoted property hooks.
     *
     * @return list<string>
     */
    private static function hookLimitations(Stmt\ClassLike $type): array
    {
        $members = [...$type->getProperties(), ...($type->getMethod('__construct')->params ?? [])];
        $hooks = array_filter($members, static fn (Stmt\Property|Node\Param $member): bool => ($member->hooks ?? []) !== []);

        return $hooks === [] ? [] : ['property hooks require accessor edges'];
    }

    /**
     * Keep aliases and precedence choices attached to their original use group.
     *
     * @return list<TraitGroup>
     */
    private static function traitUses(Stmt\ClassLike $type): array
    {
        $uses = [];
        foreach ($type->getTraitUses() as $use) {
            $uses[] = [
                'traits'      => array_map(static fn (Node\Name $name): string => ClassFactsExtractor::resolvedName($name)->toLowerString(), array_values($use->traits)),
                'adaptations' => array_map(self::adaptation(...), array_values($use->adaptations)),
            ];
        }

        return $uses;
    }

    /**
     * Resolve each use group once so aliases and exclusions share the same trait names.
     *
     * @return array{list<string>, array<string, list<TraitImport>>, array<string, array<string, true>>}
     */
    private static function traitBindings(Stmt\ClassLike $class): array
    {
        $traits = [];
        $aliases = [];
        $excluded = [];
        foreach ($class->getTraitUses() as $use) {
            $group = [];
            foreach ($use->traits as $trait) {
                $name = ClassFactsExtractor::resolvedName($trait);
                $traits[] = $name->toString();
                $group[] = $name->toLowerString();
            }

            foreach ($use->adaptations as $adaptation) {
                $choice = self::adaptation($adaptation);
                $method = $choice['method'];
                if ($choice['kind'] === 'precedence') {
                    $excluded[$method] = ($excluded[$method] ?? []) + array_fill_keys($choice['instead'], true);

                    continue;
                }

                $aliases[$choice['alias'] ?? $method][] = [
                    'method'   => $method,
                    'modifier' => $adaptation instanceof Stmt\TraitUseAdaptation\Alias ? $adaptation->newModifier : null,
                    'traits'   => $choice['trait'] === null ? $group : [$choice['trait']],
                ];
            }
        }

        return [$traits, $aliases, $excluded];
    }

    /**
     * Decode only PHP visibility; aliases may retain the original modifier.
     */
    private static function visibility(int $flags): string
    {
        return match (true) {
            ($flags & Modifiers::PRIVATE) !== 0              => 'private',
            ($flags & Modifiers::PROTECTED) !== 0            => 'protected',
            default                                          => 'public',
        };
    }

    /**
     * Preserve both excluded implementations and aliases for later resolution.
     *
     * @return Adaptation
     */
    private static function adaptation(Stmt\TraitUseAdaptation $adaptation): array
    {
        $method = $adaptation->method->toLowerString();
        if ($adaptation instanceof Stmt\TraitUseAdaptation\Precedence) {
            assert($adaptation->trait instanceof Node\Name, 'An insteadof clause requires a qualified method.');

            return [
                'trait'   => ClassFactsExtractor::resolvedName($adaptation->trait)->toLowerString(), 'method' => $method, 'kind' => 'precedence',
                'instead' => array_map(static fn (Node\Name $name): string => ClassFactsExtractor::resolvedName($name)->toLowerString(), array_values($adaptation->insteadof)),
            ];
        }

        assert($adaptation instanceof Stmt\TraitUseAdaptation\Alias, 'A trait adaptation is either insteadof or as.');

        $visibility = ($adaptation->newModifier ?? 0) & Modifiers::VISIBILITY_MASK;

        return [
            'trait'      => ClassFactsExtractor::namedType($adaptation->trait), 'method' => $method, 'kind' => 'alias',
            'alias'      => $adaptation->newName?->toLowerString(),
            'visibility' => $visibility === 0 ? null : self::visibility($visibility),
        ];
    }
}
