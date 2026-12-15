<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Composition;

use Cosmira\Soda\Analysis\TraitAdaptations;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Stmt;

/**
 * Method usage and cohesion must compose the same aliases and visibility.
 *
 * @internal
 *
 * @phpstan-import-type Adaptation from TraitAdaptations
 * @phpstan-import-type TraitGroup from BehaviorComposition
 */
trait TraitUseFacts
{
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
                'traits'      => array_map(static fn (Node\Name $name): string => $name->toLowerString(), array_values($use->traits)),
                'adaptations' => array_map(self::adaptation(...), array_values($use->adaptations)),
            ];
        }

        return $uses;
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
                'trait'   => $adaptation->trait->toLowerString(), 'method' => $method, 'kind' => 'precedence',
                'instead' => array_map(static fn (Node\Name $name): string => $name->toLowerString(), array_values($adaptation->insteadof)),
            ];
        }

        assert($adaptation instanceof Stmt\TraitUseAdaptation\Alias, 'A trait adaptation is either insteadof or as.');

        $visibility = ($adaptation->newModifier ?? 0) & Modifiers::VISIBILITY_MASK;

        return [
            'trait'      => $adaptation->trait?->toLowerString(), 'method' => $method, 'kind' => 'alias',
            'alias'      => $adaptation->newName?->toLowerString(),
            'visibility' => $visibility === 0 ? null : self::visibility($visibility),
        ];
    }
}
