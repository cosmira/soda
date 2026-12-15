<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use Cosmira\Soda\Analysis\Architecture\Cohesion;
use Cosmira\Soda\Analysis\Composition\BehaviorComposition;
use Cosmira\Soda\Analysis\Dependencies\ExternalParameterContracts;
use Cosmira\Soda\Support\ConfigException;

/**
 * @phpstan-import-type SignatureType from Cohesion
 * @phpstan-import-type BehaviorTypes from BehaviorComposition
 * @phpstan-import-type ClassFacts from FileFacts
 * @phpstan-import-type FileMetrics from FileFacts
 */
final class ProjectFacts
{
    /**
     * Collected scalar and array facts indexed by source file path.
     *
     * @var array<string, FileMetrics>
     */
    public array $files = [];

    /**
     * Retain only scalar/array facts; do not keep the file source or AST.
     */
    public function add(FileFacts $file): void
    {
        $metrics = $file->metrics;
        unset($metrics['compoundVariableNames']);
        $this->files[$file->path] = $metrics;
    }

    /**
     * Keep anonymous declarations local while resolving parent types across files.
     *
     * @internal
     *
     * @throws ConfigException
     */
    public function parameterContracts(): InheritedParameterContracts
    {
        $types = [];
        foreach ($this->files as $path => $facts) {
            foreach ($facts['parameterContracts'] ?? [] as $name => $declaration) {
                $types[CallableIdentity::contractKey($path, $name)] ??= $declaration;
            }
        }

        return new InheritedParameterContracts(ExternalParameterContracts::resolve($types, array_keys($this->files)));
    }

    /**
     * Resolve signatures before path exclusions remove their declarations from a rule's input.
     *
     * @throws ConfigException
     */
    private function resolveModeSelections(): void
    {
        $candidates = array_filter($this->files, static fn (array $file): bool => ($file['modeSelections'] ?? []) !== []);
        if ($candidates === []) {
            return;
        }

        $surfaces = (new BehaviorComposition)->resolve($this->modeDeclarations());
        $arities = $this->parameterContracts()->originArities($surfaces);
        foreach ($candidates as $path => $file) {
            $selected = [];
            foreach ($file['modeSelections'] ?? [] as $row) {
                $owner = CallableIdentity::contractKey($path, $row['class'] ?? '');
                $identity = strtolower($owner.'::'.($row['method'] ?? ''));
                if ($row['position'] >= ($arities[$identity] ?? 0)) {
                    $selected[] = $row;
                }
            }

            $file['modeSelections'] = $selected;
            $this->files[$path] = $file;
        }
    }

    /**
     * Bind anonymous methods to their own file before composing aliases.
     *
     * @return BehaviorTypes
     */
    private function modeDeclarations(): array
    {
        $types = [];
        foreach ($this->files as $path => $file) {
            /** @var array<string, SignatureType> $declarations */
            $declarations = $file['modeDeclarations'] ?? [];
            foreach ($declarations as $owner => $type) {
                $key = CallableIdentity::contractKey($path, $owner);
                $type['methods'] = array_map(
                    static fn (array $method): array => ['origin' => $key.'::'.$method['name']] + $method,
                    $type['methods'],
                );
                $types[$key] = $type;
            }
        }

        return $types;
    }

    /**
     * Resolve inherited and trait-composed surfaces after all files are known.
     *
     * @throws ConfigException
     */
    public function resolveClasses(): void
    {
        $this->resolveModeSelections();
        $types = [];
        $interfaceParents = [];
        foreach ($this->files as $data) {
            foreach ($data['classes'] as $name => $declaration) {
                $key = strtolower($name);
                $types[$key] = ($types[$key] ?? []) + $declaration;
            }

            $interfaceParents += array_change_key_case($data['interfaceParents'] ?? []);
        }

        $publicMethods = $this->publicMethodCounts($types);
        foreach ($this->files as $file => $data) {
            $data['classes'] = $this->resolveFileClasses($data['classes'], $types, $interfaceParents, $publicMethods);
            $this->files[$file] = $data;
        }

        $this->files = (new Cohesion)->resolve($this->files);
    }

    /**
     * Resolve class surfaces against declarations indexed by their qualified names.
     *
     * @param array<string, int>          $publicMethods
     * @param array<string, ClassFacts>   $classes
     * @param array<string, ClassFacts>   $types
     * @param array<string, list<string>> $interfaceParents
     *
     * @return array<string, ClassFacts>
     */
    private function resolveFileClasses(array $classes, array $types, array $interfaceParents, array $publicMethods): array
    {
        foreach ($classes as $class => $row) {
            $key = strtolower($class);
            $declaration = $types[$key] ?? [];
            if (array_key_exists($key, $publicMethods)) {
                $row['public_methods'] = $publicMethods[$key];
            }

            if (array_key_exists('property_keys', $declaration)) {
                $row['properties'] = count($this->effectivePropertyKeys($class, $types));
            }

            if (array_key_exists('interface_names', $declaration)) {
                $row['interfaces'] = count($this->effectiveInterfaces($class, $types, $interfaceParents));
            }

            $classes[$class] = $row;
        }

        return $classes;
    }

    /**
     * Aggregate namespace counts while retaining the first contributing file.
     *
     * @return array<string, array{count: int, file: string}>
     */
    public function namespaces(): array
    {
        $result = [];
        foreach ($this->files as $file => $data) {
            foreach ($data['namespaces'] as $namespace => $count) {
                $previous = $result[$namespace] ?? ['count' => 0, 'file' => $file];
                $previous['count'] += $count;
                $result[$namespace] = $previous;
            }
        }

        return $result;
    }

    /**
     * Collect an interface and its transitive parents while terminating inheritance cycles.
     *
     * @param array<string, list<string>> $interfaceParents
     * @param array<string, true>         $seen
     *
     * @return list<string>
     */
    private function interfaceClosure(string $interface, array $interfaceParents, array $seen = []): array
    {
        $interface = strtolower($interface);
        if (array_key_exists($interface, $seen)) {
            return [];
        }

        $seen[$interface] = true;
        $interfaces = [$interface];

        foreach ($interfaceParents[$interface] ?? [] as $parent) {
            array_push($interfaces, ...$this->interfaceClosure($parent, $interfaceParents, $seen));
        }

        return array_values(array_unique($interfaces));
    }

    /**
     * Reuse the same trait selection, visibility and inheritance as behavior checks.
     *
     * @param array<string, ClassFacts> $types
     *
     * @return array<string, int>
     */
    private function publicMethodCounts(array $types): array
    {
        $declarations = [];
        foreach ($types as $name => $type) {
            if (! array_key_exists('public_method_names', $type)) {
                continue;
            }

            $public = $type['public_method_names'];
            $hidden = $type['concrete_method_names'] ?? [];
            $abstract = array_fill_keys($type['abstract_method_names'] ?? [], true);
            $groups = $type['trait_groups'] ?? null;
            if ($groups === null) {
                // Older fact rows only describe the final names of adaptations.
                $groups = [['traits' => array_map(strtolower(...), $type['trait_names'] ?? []), 'adaptations' => []]];
                $public = [...$public, ...($type['public_trait_aliases'] ?? [])];
                $hidden = [...$hidden, ...($type['hidden_trait_methods'] ?? [])];
            }

            $visibility = array_fill_keys(array_map(strtolower(...), $public), 'public')
                + array_fill_keys(array_map(strtolower(...), $hidden), 'private')
                + array_fill_keys(array_keys($abstract), 'private');
            $methods = [];
            foreach ($visibility as $method => $access) {
                $methods[$method] = [
                    'name'   => $method, 'visibility' => $access, 'scope' => null,
                    'origin' => $name.'::'.$method, 'abstract' => array_key_exists($method, $abstract),
                ];
            }

            $declarations[$name] = [
                'kind'    => $type['kind'] ?? 'class', 'parent' => $type['parent'] ?? null, 'uses' => $groups,
                'methods' => $methods, 'properties' => [], 'unknown' => [],
            ];
        }

        return array_map(
            static fn (array $surface): int => count(array_filter($surface['methods'], static fn (array $method): bool => $method['visibility'] === 'public')),
            (new BehaviorComposition)->resolve($declarations),
        );
    }

    /**
     * Resolve property identities across inheritance and trait composition.
     *
     * @param array<string, ClassFacts> $types
     * @param array<string, true>       $seen
     *
     * @return list<string>
     */
    private function effectivePropertyKeys(
        string $type,
        array $types,
        array $seen = [],
    ): array {
        $type = strtolower($type);
        if (array_key_exists($type, $seen)) {
            return [];
        }

        $seen[$type] = true;
        $declaration = $types[$type] ?? [];
        $keys = $declaration['property_keys'] ?? [];
        $parent = $declaration['parent'] ?? null;

        $ancestors = [...($parent === null ? [] : [$parent]), ...($declaration['trait_names'] ?? [])];

        foreach ($ancestors as $ancestor) {
            array_push($keys, ...$this->effectivePropertyKeys(
                $ancestor,
                $types,
                $seen,
            ));
        }

        return array_values(array_unique($keys));
    }

    /**
     * Resolve interfaces inherited by a class and its ancestors without following cycles.
     *
     * @param array<string, ClassFacts>   $types
     * @param array<string, list<string>> $interfaceParents
     * @param array<string, true>         $seenClasses
     *
     * @return list<string>
     */
    private function effectiveInterfaces(
        string $class,
        array $types,
        array $interfaceParents,
        array $seenClasses = [],
    ): array {
        $class = strtolower($class);
        if (array_key_exists($class, $seenClasses)) {
            return [];
        }

        $seenClasses[$class] = true;
        $interfaces = [];

        $declaration = $types[$class] ?? [];
        foreach ($declaration['interface_names'] ?? [] as $interface) {
            array_push($interfaces, ...$this->interfaceClosure($interface, $interfaceParents));
        }

        $parent = $declaration['parent'] ?? null;
        if ($parent !== null) {
            array_push($interfaces, ...$this->effectiveInterfaces(
                $parent,
                $types,
                $interfaceParents,
                $seenClasses,
            ));
        }

        return array_values(array_unique($interfaces));
    }
}
