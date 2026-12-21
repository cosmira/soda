<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use Cosmira\Soda\Analysis\Architecture\Cohesion;
use Cosmira\Soda\Analysis\Composition\BehaviorComposition;
use Cosmira\Soda\Analysis\Dependencies\ExternalParameterContracts;
use Cosmira\Soda\Support\ConfigException;
use Cosmira\Soda\Support\FnmatchPathExclusion;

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
     * Paths where class size limits apply only to declarations in the source file.
     */
    private ?FnmatchPathExclusion $classBodies = null;

    /**
     * Determine whether a class contributes only its own declarations to size checks.
     */
    public function shouldMeasureBodyOnly(string $file): bool
    {
        return $this->classBodies?->isExcludedPath($file) ?? false;
    }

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
     * @param list<non-empty-string> $classBodyPaths
     *
     * @throws ConfigException
     */
    public function resolveClasses(array $classBodyPaths = []): void
    {
        $this->classBodies = new FnmatchPathExclusion($classBodyPaths, $classBodyPaths);
        $this->resolveModeSelections();
        $types = [];
        $interfaceParents = [];
        foreach ($this->files as $data) {
            foreach ($data['classes'] as $name => $declaration) {
                $key = strtolower($name);
                $types[$key] = ($types[$key] ?? []) + $declaration;
            }

            $interfaceParents += array_change_key_case($data['interfaceParents']);
        }

        $publicMethods = $this->publicMethodCounts($types);
        foreach ($this->files as $file => $data) {
            $data['classes'] = $this->resolveFileClasses($file, $data['classes'], $types, $interfaceParents, $publicMethods);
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
    private function resolveFileClasses(string $file, array $classes, array $types, array $interfaceParents, array $publicMethods): array
    {
        foreach ($classes as $class => $row) {
            $key = strtolower($class);
            $declaration = $types[$key] ?? [];
            if ($this->shouldMeasureBodyOnly($file) && $row['kind'] === 'class' && isset($row['public_method_names'])) {
                $row['public_methods'] = count($row['public_method_names']);
            } elseif (array_key_exists($key, $publicMethods)) {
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
     * Aggregate case-insensitive namespace counts and keep the first spelling and location.
     *
     * @return array<string, array{count: int, file: string}>
     */
    public function namespaces(): array
    {
        $result = [];
        $names = [];
        foreach ($this->files as $file => $data) {
            foreach ($data['namespaces'] as $namespace => $count) {
                $key = strtolower($namespace);
                $names[$key] ??= $namespace;
                $name = $names[$key];
                $previous = $result[$name] ?? ['count' => 0, 'file' => $file];
                $previous['count'] += $count;
                $result[$name] = $previous;
            }
        }

        return $result;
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
                'kind'    => $type['kind'], 'parent' => $type['parent'] ?? null, 'uses' => $groups,
                'methods' => $methods, 'properties' => [], 'unknown' => [],
            ];
        }

        return array_map(
            static fn (array $surface): int => count(array_filter($surface['methods'], static fn (array $method): bool => $method['visibility'] === 'public')),
            (new BehaviorComposition)->resolve($declarations),
        );
    }

    /**
     * Bind private trait properties to each class that imports them.
     *
     * @param array<string, ClassFacts> $types
     * @param array<string, true>       $seen
     *
     * @return list<string>
     */
    private function effectivePropertyKeys(
        string $type,
        array $types,
        array &$seen = [],
        ?string $owner = null,
    ): array {
        $type = strtolower($type);
        $storageOwner = $owner ?? $type;
        $visit = $storageOwner.'::'.$type;
        if (array_key_exists($visit, $seen)) {
            return [];
        }

        $seen[$visit] = true;
        $declaration = $types[$type] ?? [];
        $keys = [];
        foreach ($declaration['property_keys'] ?? [] as $key) {
            $separator = strpos($key, '::$');
            $keys[] = $separator === false ? $key : $storageOwner.substr($key, $separator);
        }

        $parent = $declaration['parent'] ?? null;
        if ($parent !== null) {
            array_push($keys, ...$this->effectivePropertyKeys($parent, $types, $seen));
        }

        foreach ($declaration['trait_names'] ?? [] as $trait) {
            array_push($keys, ...$this->effectivePropertyKeys($trait, $types, $seen, $storageOwner));
        }

        return array_values(array_unique($keys));
    }

    /**
     * Resolve interfaces inherited by a class and its ancestors without following cycles.
     *
     * @param array<string, ClassFacts>   $types
     * @param array<string, list<string>> $interfaceParents
     *
     * @return list<string>
     */
    private function effectiveInterfaces(string $class, array $types, array $interfaceParents): array
    {
        $pending = [];
        $seenClasses = [];
        $current = $class;
        while ($current !== null) {
            $current = strtolower($current);
            if (array_key_exists($current, $seenClasses)) {
                break;
            }

            $seenClasses[$current] = true;
            $declaration = $types[$current] ?? [];
            array_push($pending, ...($declaration['interface_names'] ?? []));
            $current = $declaration['parent'] ?? null;
        }

        $interfaces = [];
        while ($pending !== []) {
            $interface = strtolower(array_pop($pending));
            if (array_key_exists($interface, $interfaces)) {
                continue;
            }

            $interfaces[$interface] = true;
            array_push($pending, ...($interfaceParents[$interface] ?? []));
        }

        return array_keys($interfaces);
    }
}
