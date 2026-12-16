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
 *   name: string, origin: string, abstract: bool, visibility: string, scope: ?string,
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
 *   name: string, origin: string, abstract: bool, visibility: string, scope: ?string,
 *   file: string, line: int, target: ?string, conditions: list<Condition>,
 *   delegate: ?string, constructor: ?string, dispatches: list<Decision>, sharedReturn: bool, ...
 * }
 * @phpstan-type ProjectDeclaration array{
 *   name: string, file: string, line: int, ambiguous?: false, abstract: bool, kind: 'class'|'trait', parent: ?string, uses: list<TraitGroup>,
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
     * @return ProjectTypes
     */
    public function project(ProjectFacts $project): array
    {
        $types = [];
        $names = [];
        foreach ($project->files as $file => $facts) {
            $local = $facts['classBehavior'] ?? [];
            array_push($names, ...($facts['typeDeclarations'] ?? array_keys($local)));
            foreach ($local as $name => $type) {
                $methods = $type['methods'];
                foreach ($methods as &$method) {
                    $method['file'] = $file;
                }

                unset($method);
                $type['methods'] = $methods;
                $types[$name] = $type + ['file' => $file];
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
            $result[$name] = $this->surface($name, $unique) + $type;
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
        if (isset($this->surfaces[$name])) {
            return $this->surfaces[$name];
        }

        $type = $types[$name] ?? null;
        if ($type === null || isset($seen[$name])) {
            return ['methods' => [], 'properties' => [], 'unknown' => ['unresolved or cyclic type '.$name]];
        }

        $seen[$name] = true;
        $base = $this->parentSurface($type, $types, $seen);
        $base = $this->importedSurfaces($base, $type, $types, $seen);

        $surface = $this->mergeSurface($base, $type);
        if ($type['kind'] === 'class') {
            $surface = $this->bindScope($surface, $name, $types);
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
            $concrete = array_filter($import['methods'], static fn (array $method): bool => ! ($method['abstract'] ?? false));
            foreach (array_diff_key($concrete, $type['methods']) as $method => $body) {
                $previous = $imported[$method] ?? null;
                if ($previous === null || $this->hasSingleImplementation([$previous, $body])) {
                    continue;
                }

                $import['unknown'] = [...$import['unknown'], 'trait conflict across use groups '.$method];
            }

            $imported += $concrete;
            $import['methods'] = $this->concreteImports($composed['methods'], $import['methods']);
            $composed = $this->mergeSurface($composed, $import);
        }

        return $composed;
    }

    /**
     * A later abstract use cannot replace the concrete body supplied by an earlier trait group.
     *
     * @param Methods $existing
     * @param Methods $incoming
     *
     * @return Methods
     */
    private function concreteImports(array $existing, array $incoming): array
    {
        foreach ($existing as $name => $method) {
            $candidate = $incoming[$name] ?? [];
            $inheritedPrivate = $method['visibility'] === 'private' && $method['scope'] !== null;
            if (! ($method['abstract'] ?? false) && ($candidate['abstract'] ?? false) && ! $inheritedPrivate) {
                $incoming[$name] = $method;
            }
        }

        return $incoming;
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

        return $this->aliasTraits($base, $sources, $use['adaptations']);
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
            [$base, $sources] = $this->mergedTrait($base, $sources, $name, $this->surface($name, $types, $seen));
        }

        return [$base, $sources];
    }

    /**
     * Merge one trait surface into the accumulated state and register its method sources.
     *
     * @param Surface $base
     * @param Sources $sources
     * @param Surface $trait
     *
     * @return array{Surface, Sources}
     */
    private function mergedTrait(array $base, array $sources, string $name, array $trait): array
    {
        $ambiguous = $base['ambiguousProperties'] ?? [];
        foreach ($this->redeclarations($base, $trait) as $property) {
            $base['unknown'] = [...$base['unknown'], 'trait property compatibility unresolved '.$property];
            $ambiguous[$property] = true;
        }

        $base['ambiguousProperties'] = $ambiguous;
        $base['properties'] += $trait['properties'];
        $base['propertyTypes'] = ($base['propertyTypes'] ?? []) + ($trait['propertyTypes'] ?? []);
        $base['untypedProperties'] = ($base['untypedProperties'] ?? []) + ($trait['untypedProperties'] ?? []);
        $base['readonlyProperties'] = ($base['readonlyProperties'] ?? []) + ($trait['readonlyProperties'] ?? []);
        $base['blockedReads'] = ($base['blockedReads'] ?? []) + ($trait['blockedReads'] ?? []);
        $base['propertyOrigins'] = ($base['propertyOrigins'] ?? []) + ($trait['propertyOrigins'] ?? []);
        $base['ambiguousProperties'] = ($base['ambiguousProperties'] ?? []) + ($trait['ambiguousProperties'] ?? []);
        $base['unknown'] = [...$base['unknown'], ...$trait['unknown']];

        foreach ($trait['methods'] as $method => $body) {
            $candidates = $sources[$method] ?? [];
            $candidates[$name] = $body;
            $sources[$method] = $candidates;
        }

        return [$base, $sources];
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
        foreach ($selected as $method => $candidates) {
            $concrete = array_filter($candidates, static fn (array $body): bool => ! ($body['abstract'] ?? false));
            $candidates = $concrete === [] ? $candidates : $concrete;
            if (! isset($own[$method]) && ! $this->hasSingleImplementation($candidates)) {
                $base['unknown'] = [...$base['unknown'], 'trait method conflict '.$method];

                continue;
            }

            $body = reset($candidates);
            if (is_array($body)) {
                $methods = $base['methods'];
                $methods[$method] = $body;
                $base['methods'] = $methods;
            }
        }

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
    private function mergeSurface(array $base, array $own): array
    {
        $unknown = [...$base['unknown'], ...$own['unknown']];
        $ambiguous = ($base['ambiguousProperties'] ?? []) + ($own['ambiguousProperties'] ?? []);
        $inheritedReads = $base['blockedReads'] ?? [];
        $inheritedTypes = $base['propertyTypes'] ?? [];
        $visibility = $base['properties'];
        foreach ($this->redeclarations($base, $own) as $property) {
            if ($visibility[$property] === 'private') {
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
            'methods'             => array_replace($base['methods'], $own['methods']),
            'properties'          => array_replace($base['properties'], $own['properties']),
            'unknown'             => $unknown,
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
    private function bindScope(array $surface, string $name, array $types): array
    {
        $methods = $surface['methods'];
        foreach ($methods as &$method) {
            $method['scope'] ??= $name;
        }

        unset($method);
        $origins = $surface['propertyOrigins'] ?? [];
        foreach ($origins as $property => $origin) {
            $declaration = $types[$origin] ?? [];
            if (($declaration['kind'] ?? null) === 'trait') {
                $origins[$property] = $name;
            }
        }

        return array_replace($surface, ['methods' => $methods, 'propertyOrigins' => $origins]);
    }

    /**
     * A diamond imports the same declaration once; independent state declarations need review.
     *
     * @param Surface $base
     * @param Surface $own
     *
     * @return list<string>
     */
    private function redeclarations(array $base, array $own): array
    {
        $duplicates = array_intersect_key($base['properties'], $own['properties']);
        $baseOrigins = $base['propertyOrigins'] ?? [];
        $ownOrigins = $own['propertyOrigins'] ?? [];
        $conflicts = [];
        foreach (array_keys($duplicates) as $property) {
            if (($baseOrigins[$property] ?? null) !== ($ownOrigins[$property] ?? null)) {
                $conflicts[] = $property;
            }
        }

        return $conflicts;
    }

    /**
     * Copy the explicitly selected implementation and apply alias visibility locally.
     *
     * @param Surface          $base
     * @param Sources          $sources
     * @param list<Adaptation> $adaptations
     *
     * @return Surface
     */
    private function aliasTraits(array $base, array $sources, array $adaptations): array
    {
        $methods = $base['methods'];
        $composed = $base;
        foreach ($adaptations as $adaptation) {
            if ($adaptation['kind'] !== 'alias') {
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
            $base['unknown'] = [...$base['unknown'], 'ambiguous trait alias '.$method];

            return [$methods, $base];
        }

        $body = $adaptation['trait'] === null ? reset($candidates) : ($candidates[$adaptation['trait']] ?? null);
        if (! is_array($body)) {
            $base['unknown'] = [...$base['unknown'], 'unresolved trait alias '.$method];

            return [$methods, $base];
        }

        $alias = $adaptation['alias'] ?? $method;
        $body['name'] = $alias;
        $body['visibility'] = $adaptation['visibility'] ?? $body['visibility'];
        $methods[$alias] = $body;

        return [$methods, $base];
    }
}
