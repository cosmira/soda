<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Composition;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\ProjectFacts;

/**
 * Counts the source and callable surface owned by a class, including nested traits.
 *
 * @phpstan-import-type ClassFacts from FileFacts
 * @phpstan-import-type BehaviorTypes from BehaviorComposition
 *
 * @phpstan-type Surface array{methods: array<string, true>, sources: array<string, int>}
 */
final class ComposedClassMetrics
{
    /**
     * Keep legacy declared metrics intact while exposing composition-aware measurements.
     *
     * @return list<array{name: string, file: string, line: int, methods: int, loc: int}>
     */
    public function collect(ProjectFacts $project): array
    {
        $types = [];
        foreach ($project->files as $file => $facts) {
            foreach ($facts['classes'] as $name => $type) {
                $types[strtolower($name)] = ['name' => $name, 'file' => $file, 'facts' => $type];
            }
        }

        $cache = [];
        $methodCounts = array_map(
            static fn (array $type): int => count(array_filter($type['methods'], static fn (array $method): bool => ! $method['abstract'])),
            (new BehaviorComposition)->resolve($this->declarations($types, $cache)),
        );
        $result = [];
        foreach ($types as $name => ['name' => $class, 'file' => $file, 'facts' => $type]) {
            if ($type['kind'] !== 'class') {
                continue;
            }

            if ($project->shouldMeasureBodyOnly($file)) {
                $result[] = [
                    'name'    => $class, 'file' => $file, 'line' => $type['line'],
                    'methods' => $type['methods'], 'loc' => $type['loc'],
                ];

                continue;
            }

            $surface = $this->surface($name, $types, $cache);
            $result[] = [
                'name'    => $class, 'file' => $file, 'line' => $type['line'],
                'methods' => $methodCounts[$name] ?? throw new \LogicException('Missing composed declaration '.$class),
                'loc'     => array_sum($surface['sources']),
            ];
        }

        return $result;
    }

    /**
     * Resolve source trait adaptations without importing methods inherited from parent classes.
     *
     * @param array<string, array{name: string, file: string, facts: ClassFacts}> $types
     * @param array<string, Surface>                                              $cache
     *
     * @return BehaviorTypes
     */
    private function declarations(array $types, array &$cache): array
    {
        $declarations = [];
        foreach ($types as $name => ['facts' => $type]) {
            $groups = $type['trait_groups'] ?? null;
            $concrete = $groups === null
                ? array_keys($this->surface($name, $types, $cache)['methods'])
                : ($type['concrete_method_names'] ?? []);
            $abstract = array_fill_keys($type['abstract_method_names'] ?? [], true);
            $methods = [];
            foreach (array_fill_keys($concrete, false) + $abstract as $method => $isAbstract) {
                $methods[$method] = [
                    'name'   => $method, 'visibility' => 'public', 'scope' => null,
                    'origin' => $name.'::'.$method, 'abstract' => $isAbstract,
                ];
            }

            $declarations[$name] = [
                'kind'    => $type['kind'], 'parent' => null, 'uses' => $groups ?? [],
                'methods' => $methods, 'properties' => [], 'unknown' => [],
            ];
        }

        return $declarations;
    }

    /**
     * Deduplicate trait diamonds and overridden method names; aliases add callable names only.
     *
     * @param array<string, array{name: string, file: string, facts: ClassFacts}> $types
     * @param array<string, Surface>                                              $cache
     *
     * @return Surface
     */
    private function surface(string $name, array $types, array &$cache = []): array
    {
        if (array_key_exists($name, $cache) || ! array_key_exists($name, $types)) {
            return $cache[$name] ?? ['methods' => [], 'sources' => []];
        }

        $cache[$name] = ['methods' => [], 'sources' => []];
        ['facts' => $type] = $types[$name];
        $sources = [$name => $type['loc']];
        $methods = [];
        foreach ($type['trait_names'] ?? [] as $trait) {
            $nested = $this->surface(strtolower($trait), $types, $cache);
            $methods += $nested['methods'];
            $sources += $nested['sources'];
        }

        foreach ($type['trait_method_aliases'] ?? [] as $alias => $original) {
            if (! array_key_exists($original, $methods)) {
                continue;
            }

            $methods[$alias] = true;
        }

        foreach ($type['abstract_method_names'] ?? [] as $method) {
            unset($methods[$method]);
        }

        foreach ($type['concrete_method_names'] ?? [] as $method) {
            $methods[$method] = true;
        }

        $cache[$name] = ['methods' => $methods, 'sources' => $sources];

        return $cache[$name];
    }
}
