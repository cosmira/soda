<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Composition;

use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Analysis\TraitAdaptations;

/**
 * Resolves ordinary inheritance and trait selections from compact declaration facts.
 *
 * @phpstan-import-type Adaptation from TraitAdaptations
 * @phpstan-import-type Condition from MethodBehaviorFacts
 * @phpstan-import-type Decision from \Cosmira\Soda\Analysis\Control\TypeDispatchAnalysis
 *
 * @phpstan-type TraitGroup array{traits: list<string>, adaptations: list<Adaptation>}
 * @phpstan-type Method array{
 *   name: string, origin: string, abstract: bool, static?: bool, visibility: string, scope: ?string,
 *   line?: int, file?: string, target?: ?string, conditions?: list<Condition>, ...
 * }
 * @phpstan-type Methods array<string, Method>
 * @phpstan-type Sources array<string, Methods>
 * @phpstan-type Surface array{
 *   methods: Methods, properties: array<string, string>, unknown: list<string>,
 *   contracts?: list<string>, propertyTypes?: array<string, string>, propertyOrigins?: array<string, string>,
 *   untypedProperties?: array<string, bool>, readonly?: bool, readonlyProperties?: array<string, bool>,
 *   blockedReads?: array<string, bool>, ambiguousProperties?: array<string, true>, ...
 * }
 * @phpstan-type Declaration Surface&array{native?: array<string, int>, name?: string, ambiguous?: bool, kind: 'class'|'trait', parent: ?string, uses: list<TraitGroup>, ...}
 * @phpstan-type BehaviorTypes array<string, Declaration>
 * @phpstan-type ProjectMethod array{
 *   name: string, origin: string, abstract: bool, static?: bool, visibility: string, scope: ?string,
 *   file: string, line: int, target: ?string, conditions: list<Condition>,
 *   delegate: ?string, constructor: ?string, dispatches: list<Decision>, sharedReturn: bool, ...
 * }
 * @phpstan-type ProjectDeclaration array{
 *   name: string, file: string, line: int, native?: array<string, int>, ambiguous?: false, abstract: bool, kind: 'class'|'trait', parent: ?string, uses: list<TraitGroup>,
 *   methods: array<string, ProjectMethod>, properties: array<string, string>, unknown: list<string>,
 *   propertyOrigins: array<string, string>, blockedReads: array<string, bool>, propertyTypes: array<string, string>,
 *   contracts: list<string>, untypedProperties: array<string, bool>, readonly: bool,
 *   readonlyProperties: array<string, bool>, ambiguousProperties: array<string, true>,
 * }
 * @phpstan-type ProjectTypes array<string, ProjectDeclaration>
 */
final class BehaviorComposition
{
    /**
     * Resolved type surfaces cached only within the current project.
     *
     * @var array<string, Surface>
     */
    private array $surfaces = [];

    /**
     * Attach declaration provenance once before composing a complete analyzed project.
     *
     * @throws \InvalidArgumentException When an argument contract lacks a single owner and method pair.
     *
     * @return ProjectTypes
     */
    public function project(ProjectFacts $project): array
    {
        $types = [];
        $names = [];
        foreach ($project->files as $file => $facts) {
            $local = $facts['classBehavior'] ?? [];
            $native = [];
            foreach ($facts['argumentContracts'] ?? [] as $identity => $arity) {
                $parts = explode('::', $identity, 3);
                if (array_key_exists(1, $parts) && ! array_key_exists(2, $parts) && ! in_array('', $parts, true)) {
                    [$owner, $hook] = $parts;
                    $native[$owner] ??= [];
                    $native[$owner] += [$hook => $arity];

                    continue;
                }

                throw new \InvalidArgumentException("Invalid argument contract '{$identity}' in {$file}");
            }

            array_push($names, ...($facts['typeDeclarations'] ?? array_keys($local)));
            foreach ($local as $name => $type) {
                $type['methods'] = array_map(static fn (array $method): array => ['file' => $file] + $method, $type['methods']);
                $types[$name] = $type + ['file' => $file, 'native' => $native[$name] ?? []];
            }
        }

        $duplicates = array_filter(array_count_values($names), static fn (int $count): bool => $count > 1);

        /** @var ProjectTypes $resolved Trait selection preserves each method's original file and line. */
        $resolved = $this->resolve(array_diff_key($types, $duplicates));

        return $resolved;
    }

    /**
     * Resolve the supplied declarations without retaining ASTs or state across projects.
     *
     * @param BehaviorTypes $types
     *
     * @return BehaviorTypes
     */
    public function resolve(array $types): array
    {
        $unique = array_filter($types, static fn (array $type): bool => ! ($type['ambiguous'] ?? false));
        $this->surfaces = [];
        $result = [];
        foreach ($unique as $name => $type) {
            $surface = $this->surface($name, $unique);
            $native = $type['native'] ?? [];
            if ($native !== []) {
                $methods = $surface['methods'];
                $type['native'] = array_filter($native, static function (string $hook) use ($methods): bool {
                    $method = $methods[$hook] ?? [];

                    return str_starts_with($hook, '__') || (($method['visibility'] ?? null) === 'public' && ! ($method['static'] ?? false));
                }, ARRAY_FILTER_USE_KEY);
            }

            $result[$name] = $surface + $type;
        }

        return $result;
    }

    /**
     * Compose only known declarations; missing/cyclic relationships remain explicit unknowns.
     *
     * @param BehaviorTypes       $types
     * @param array<string, true> $seen
     *
     * @return Surface
     */
    private function surface(string $name, array $types, array $seen = []): array
    {
        if (array_key_exists($name, $this->surfaces)) {
            return $this->surfaces[$name];
        }

        $type = $types[$name] ?? null;
        if ($type === null || array_key_exists($name, $seen)) {
            return ['methods' => [], 'properties' => [], 'unknown' => ['unresolved or cyclic type '.$name]];
        }

        $seen[$name] = true;
        $base = $this->parentSurface($type, $types, $seen);
        $base = $this->importedSurfaces($base, $type, $types, $seen);

        $surface = $this->mergeState($base, $type);
        $surface['methods'] = array_replace($base['methods'], $type['methods']);
        if ($type['kind'] === 'class') {
            $surface = $this->bindScope($surface, $name, $type['parent'], $types);
        }

        $this->surfaces[$name] = $surface;

        return $surface;
    }

    /**
     * Start from the inherited parent surface so later members replace inherited ones.
     *
     * @param Declaration         $type
     * @param BehaviorTypes       $types
     * @param array<string, true> $seen
     *
     * @return Surface
     */
    private function parentSurface(array $type, array $types, array $seen): array
    {
        if ($type['parent'] === null) {
            return ['methods' => [], 'properties' => [], 'unknown' => $type['unknown']];
        }

        return $this->surface(strtolower($type['parent']), $types, $seen);
    }

    /**
     * Merge every use group into the base surface and record cross-group conflicts.
     *
     * @param Surface             $base
     * @param Declaration         $type
     * @param BehaviorTypes       $types
     * @param array<string, true> $seen
     *
     * @return Surface
     */
    private function importedSurfaces(array $base, array $type, array $types, array $seen): array
    {
        $imported = [];
        $composed = $base;
        foreach ($type['uses'] as $use) {
            $import = $this->traitSurface($use, $types, $seen, $type['methods']);
            $concrete = array_filter($import['methods'], static fn (array $method): bool => ! $method['abstract']);
            foreach (array_diff_key($concrete, $type['methods']) as $method => $body) {
                $previous = $imported[$method] ?? null;
                if ($previous === null || $this->hasSingleImplementation([$previous, $body])) {
                    continue;
                }

                $import['unknown'][] = 'trait conflict across use groups '.$method;
            }

            $imported += $concrete;
            $this->importMethods($composed['methods'], $import['methods']);
            $composed = $this->mergeState($composed, $import);
        }

        return $composed;
    }

    /**
     * A later abstract use cannot replace the concrete body supplied by an earlier trait group.
     *
     * @param Methods $existing
     * @param Methods $incoming
     */
    private function importMethods(array &$existing, array $incoming): void
    {
        foreach ($incoming as $name => $candidate) {
            $method = $existing[$name] ?? null;
            if ($candidate['abstract'] && $method !== null && ! $method['abstract']) {
                $inheritedPrivate = $method['visibility'] === 'private' && $method['scope'] !== null;
                if (! $inheritedPrivate) {
                    continue;
                }
            }

            $existing[$name] = $candidate;
        }
    }

    /**
     * Resolve one use group, preserving excluded implementations for explicit aliases.
     *
     * @param TraitGroup          $use
     * @param BehaviorTypes       $types
     * @param array<string, true> $seen
     * @param Methods             $own
     *
     * @return Surface
     */
    private function traitSurface(array $use, array $types, array $seen, array $own): array
    {
        [$base, $sources] = $this->mergedTraitState($use, $types, $seen);
        $selected = TraitAdaptations::selectMethods($sources, $use['adaptations']);
        $base = $this->selectedTraitMethods($base, $selected, $own);

        return $this->aliasTraits($base, $sources, $selected, $use['adaptations']);
    }

    /**
     * Merge each selected trait's surface while collecting method candidate sources.
     *
     * @param TraitGroup          $use
     * @param BehaviorTypes       $types
     * @param array<string, true> $seen
     *
     * @return array{Surface, Sources}
     */
    private function mergedTraitState(array $use, array $types, array $seen): array
    {
        $sources = [];
        $base = ['methods' => [], 'properties' => [], 'unknown' => []];
        foreach ($use['traits'] as $name) {
            $this->mergeTrait($base, $sources, $name, $this->surface($name, $types, $seen));
        }

        return [$base, $sources];
    }

    /**
     * Merge one trait surface into the accumulated state and register its method sources.
     *
     * @param Surface $base
     * @param Sources $sources
     * @param Surface $trait
     */
    private function mergeTrait(array &$base, array &$sources, string $name, array $trait): void
    {
        $ambiguous = $base['ambiguousProperties'] ?? [];
        foreach (array_keys($this->redeclarations($base, $trait)) as $property) {
            $base['unknown'][] = 'trait property compatibility unresolved '.$property;
            $ambiguous[$property] = true;
        }

        $base['properties'] += $trait['properties'];
        $base['propertyTypes'] = ($base['propertyTypes'] ?? []) + ($trait['propertyTypes'] ?? []);
        $base['untypedProperties'] = ($base['untypedProperties'] ?? []) + ($trait['untypedProperties'] ?? []);
        $base['readonlyProperties'] = ($base['readonlyProperties'] ?? []) + ($trait['readonlyProperties'] ?? []);
        $base['blockedReads'] = ($base['blockedReads'] ?? []) + ($trait['blockedReads'] ?? []);
        $base['propertyOrigins'] = ($base['propertyOrigins'] ?? []) + ($trait['propertyOrigins'] ?? []);
        $base['ambiguousProperties'] = $ambiguous + ($trait['ambiguousProperties'] ?? []);
        array_push($base['unknown'], ...$trait['unknown']);

        foreach ($trait['methods'] as $method => $body) {
            $candidates = $sources[$method] ?? [];
            $candidates[$name] = $body;
            $sources[$method] = $candidates;
        }
    }

    /**
     * Keep one implementation per method and flag conflicts between distinct trait origins.
     *
     * @param Surface $base
     * @param Sources $selected
     * @param Methods $own
     *
     * @return Surface
     */
    private function selectedTraitMethods(array $base, array $selected, array $own): array
    {
        $methods = $base['methods'];
        foreach ($selected as $method => $candidates) {
            $concrete = array_filter($candidates, static fn (array $body): bool => ! $body['abstract']);
            if ($concrete !== [] && ! array_key_exists($method, $own) && ! $this->hasSingleImplementation($concrete)) {
                $base['unknown'][] = 'trait method conflict '.$method;

                continue;
            }

            $body = $concrete === [] ? reset($candidates) : reset($concrete);
            if (is_array($body)) {
                $methods[$method] = $body;
            }
        }

        $base['methods'] = $methods;

        return $base;
    }

    /**
     * A diamond can import the same body twice, provided both paths retain the same visibility.
     *
     * @param array<array-key, Method> $candidates
     */
    private function hasSingleImplementation(array $candidates): bool
    {
        return count(array_unique(array_column($candidates, 'origin'))) === 1
            && count(array_unique(array_column($candidates, 'visibility'))) === 1;
    }

    /**
     * A property redeclaration can alter identity/visibility and is not silently flattened.
     *
     * @param Surface $base
     * @param Surface $own
     *
     * @return Surface
     */
    private function mergeState(array $base, array $own): array
    {
        $unknown = [...$base['unknown'], ...$own['unknown']];
        $ambiguous = ($base['ambiguousProperties'] ?? []) + ($own['ambiguousProperties'] ?? []);
        $inheritedReads = $base['blockedReads'] ?? [];
        $inheritedTypes = $base['propertyTypes'] ?? [];
        foreach ($this->redeclarations($base, $own) as $property => $visibility) {
            if ($visibility === 'private') {
                unset($inheritedReads[$property], $inheritedTypes[$property]);
            }

            $unknown[] = 'redeclared property '.$property;
            $ambiguous[$property] = true;
        }

        return [
            'contracts'           => array_values(array_unique([...($base['contracts'] ?? []), ...($own['contracts'] ?? [])])),
            'propertyTypes'       => ($own['propertyTypes'] ?? []) + $inheritedTypes,
            'untypedProperties'   => array_replace($base['untypedProperties'] ?? [], $own['untypedProperties'] ?? []),
            'readonlyProperties'  => array_replace($base['readonlyProperties'] ?? [], $own['readonlyProperties'] ?? []),
            'blockedReads'        => ($own['blockedReads'] ?? []) + $inheritedReads,
            'ambiguousProperties' => $ambiguous,
            'propertyOrigins'     => array_replace($base['propertyOrigins'] ?? [], $own['propertyOrigins'] ?? []),
            'methods'             => $base['methods'],
            'properties'          => array_replace($base['properties'], $own['properties']),
            'unknown'             => array_values(array_unique($unknown)),
        ];
    }

    /**
     * Bind imported trait state and method bodies to the consuming class's lexical scope.
     *
     * @param Surface       $surface
     * @param BehaviorTypes $types
     *
     * @return Surface
     */
    private function bindScope(array $surface, string $name, ?string $parent, array $types): array
    {
        $methods = $surface['methods'];
        foreach ($methods as &$method) {
            $method['scope'] ??= $name;
        }

        unset($method);
        $fields = $surface['propertyTypes'] ?? [];
        $origins = $surface['propertyOrigins'] ?? [];
        foreach ($origins as $property => $origin) {
            $declaration = $types[$origin] ?? [];
            if (($declaration['kind'] ?? null) === 'trait') {
                $origins[$property] = $name;
            }

            $type = $fields[$property] ?? null;
            $resolved = match ($type) {
                'self'   => $name,
                'parent' => $parent === null ? null : strtolower($parent),
                default  => $type,
            };
            if ($resolved === null) {
                unset($fields[$property]);

                continue;
            }

            $fields[$property] = $resolved;
        }

        return array_replace($surface, [
            'methods'         => $methods,
            'propertyOrigins' => $origins,
            'propertyTypes'   => $fields,
        ]);
    }

    /**
     * A diamond imports the same declaration once; independent state declarations need review.
     *
     * @param Surface $base
     * @param Surface $own
     *
     * @return array<string, string> Inherited visibility by redeclared property.
     */
    private function redeclarations(array $base, array $own): array
    {
        $duplicates = array_intersect_key($base['properties'], $own['properties']);
        $baseOrigins = $base['propertyOrigins'] ?? [];
        $ownOrigins = $own['propertyOrigins'] ?? [];
        $conflicts = [];
        foreach ($duplicates as $property => $visibility) {
            if (($baseOrigins[$property] ?? null) !== ($ownOrigins[$property] ?? null)) {
                $conflicts[$property] = $visibility;
            }
        }

        return $conflicts;
    }

    /**
     * Copy the explicitly selected implementation and apply alias visibility locally.
     *
     * @param Surface          $base
     * @param Sources          $sources
     * @param Sources          $selected
     * @param list<Adaptation> $adaptations
     *
     * @return Surface
     */
    private function aliasTraits(array $base, array $sources, array $selected, array $adaptations): array
    {
        $methods = $base['methods'];
        $composed = $base;
        foreach ($adaptations as $adaptation) {
            if ($adaptation['kind'] !== 'alias') {
                continue;
            }

            $method = $adaptation['method'];
            $trait = $adaptation['trait'];
            $candidates = $sources[$method] ?? [];
            $selectedCandidates = $selected[$method] ?? [];
            if ($adaptation['alias'] === null && $trait !== null && array_key_exists($trait, $candidates) && ! array_key_exists($trait, $selectedCandidates)) {
                continue;
            }

            [$methods, $composed] = $this->aliasedTraitMethod($methods, $composed, $sources, $adaptation);
        }

        $composed['methods'] = $methods;

        return $composed;
    }

    /**
     * Copy the selected implementation under its alias name or record an unresolved alias.
     *
     * @param Methods    $methods
     * @param Surface    $base
     * @param Sources    $sources
     * @param Adaptation $adaptation
     *
     * @return array{Methods, Surface}
     */
    private function aliasedTraitMethod(array $methods, array $base, array $sources, array $adaptation): array
    {
        $method = $adaptation['method'];
        $candidates = $sources[$method] ?? [];
        $isAmbiguous = $adaptation['trait'] === null && count($candidates) !== 1;
        if ($isAmbiguous) {
            $base['unknown'][] = 'ambiguous trait alias '.$method;

            return [$methods, $base];
        }

        $body = $adaptation['trait'] === null ? reset($candidates) : ($candidates[$adaptation['trait']] ?? null);
        if (! is_array($body)) {
            $base['unknown'][] = 'unresolved trait alias '.$method;

            return [$methods, $base];
        }

        $alias = $adaptation['alias'] ?? $method;
        $body['name'] = $alias;
        $body['visibility'] = $adaptation['visibility'] ?? $body['visibility'];
        $methods[$alias] = $body;

        return [$methods, $base];
    }
}
