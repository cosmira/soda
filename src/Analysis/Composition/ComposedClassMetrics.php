<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Composition;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\ProjectFacts;

/**
 * Counts the source and callable surface owned by a class, including nested traits.
 *
 * @phpstan-import-type ClassFacts from FileFacts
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

        $result = [];
        foreach ($types as $name => ['name' => $class, 'file' => $file, 'facts' => $type]) {
            if ($type['kind'] !== 'class') {
                continue;
            }

            $surface = $this->surface($name, $types);
            $result[] = [
                'name'    => $class, 'file' => $file, 'line' => $type['line'],
                'methods' => count($surface['methods']),
                'loc'     => array_sum($surface['sources']),
            ];
        }

        return $result;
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
