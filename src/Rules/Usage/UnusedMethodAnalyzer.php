<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\Composition\BehaviorComposition;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Analysis\Usage\UnusedMethodCalls;
use Cosmira\Soda\Analysis\Usage\UnusedMethodDeclarations;

/**
 * Resolve usage across configured files using compact, receiver-aware declarations.
 * No reachability analysis or dependency autoloading is performed.
 *
 * @phpstan-import-type Declaration from UnusedMethodDeclarations
 * @phpstan-import-type BehaviorTypes from BehaviorComposition
 * @phpstan-import-type MethodCall from UnusedMethodCalls
 * @phpstan-import-type Methods from BehaviorComposition
 * @phpstan-import-type Method from BehaviorComposition
 * @phpstan-import-type Declaration from BehaviorComposition as LocatedType
 *
 * @phpstan-type UsageType LocatedType&array{abstract: bool, interfaces: list<string>, ...}
 * @phpstan-type Body array{
 *   origin: string, scope: string, name: string, declaredName: string, class: string, file: string,
 *   visibility: string, line: int, candidate: bool, calls: list<MethodCall>, ...
 * }
 * @phpstan-type Finding array{file: string, class: string, method: string, visibility: string, line: int}
 */
final class UnusedMethodAnalyzer
{
    /**
     * Project type declarations indexed for private method usage resolution.
     *
     * @var array<string, UsageType>
     */
    private array $types = [];

    /**
     * Effective method surfaces after resolving inheritance and trait composition.
     *
     * @var BehaviorTypes
     */
    private array $surfaces = [];

    /**
     * Resolved method identities proven to have a caller.
     *
     * @var array<string, true>
     */
    private array $used = [];

    /**
     * Index once, resolve possible calls, then report each original declaration once.
     *
     * @return list<Finding>
     */
    public function analyze(ProjectFacts $project): array
    {
        $this->types = $this->index($project);
        $this->surfaces = (new BehaviorComposition)->resolve($this->types);
        $this->used = [];
        $local = [];
        foreach ($this->surfaces as $name => $type) {
            $local[$name] = array_filter($type['methods'], static fn (array $method): bool => $method['scope'] === $name);
        }

        $candidates = [];
        foreach ($this->surfaces as $name => $type) {
            if ($type['kind'] === 'trait') {
                continue;
            }

            $candidates += $this->candidates($name, $local);
        }

        return array_values(array_diff_key($candidates, $this->used));
    }

    /**
     * Anonymous identities include their file; PHP type and method lookup ignores case.
     *
     * @return array<string, UsageType>
     */
    private function index(ProjectFacts $project): array
    {
        $types = [];
        foreach ($project->files as $file => $facts) {
            foreach ($facts['methodUsage'] ?? [] as $type) {
                $name = strtolower($type['name']);
                if (str_starts_with($name, '{anonymous}')) {
                    $name .= '@'.$file;
                }

                $located = $this->locate($type, $name, $file);
                if (isset($types[$name])) {
                    $located['unknown'] = ['duplicate declaration '.$name];
                }

                $types[$name] = $located;
            }
        }

        return $types;
    }

    /**
     * Origin survives trait aliases, inheritance and every possible consuming class.
     *
     * @param Declaration $type
     *
     * @return UsageType
     */
    private function locate(array $type, string $name, string $file): array
    {
        $methods = $type['methods'];
        foreach ($methods as $key => $method) {
            $methods[$key] = $method + [
                'origin' => $name.'::'.$key, 'declaredName' => $method['name'],
                'scope'  => $type['kind'] === 'trait' ? null : $name, 'class' => $type['name'], 'file' => $file,
            ];
        }

        $type['methods'] = $methods;
        $type['properties'] = [];
        $type['unknown'] = [];

        return $type;
    }

    /**
     * A parent body can still dispatch to the child even when the child overrides it.
     *
     * @param array<string, array<string, Body>> $local
     *
     * @return iterable<Body>
     */
    private function bodies(string $consumer, array $local): iterable
    {
        $scope = $consumer;
        $seen = [];
        while ($scope !== null && isset($this->surfaces[$scope]) && ! isset($seen[$scope])) {
            $seen[$scope] = true;
            $surface = $this->surfaces[$scope];
            yield from $local[$scope];

            $scope = $surface['parent'];
        }
    }

    /**
     * Inspect every alias before deduplicating findings at the original declaration.
     *
     * @param array<string, array<string, Body>> $local
     *
     * @return array<string, Finding>
     */
    private function candidates(string $consumer, array $local): array
    {
        $candidates = [];
        $surface = $this->surfaces[$consumer];
        foreach ($this->bodies($consumer, $local) as $method) {
            foreach ($method['calls'] as $call) {
                $this->markCall($consumer, $method['scope'], $call);
            }

            $origin = $method['origin'];
            if ($surface['unknown'] !== [] || $method['visibility'] === 'public') {
                $this->used[$origin] = true;
            }

            if ($method['candidate'] && ! $this->hasContract($method)) {
                $candidates[$origin] = [
                    'file'   => $method['file'], 'class' => $method['class'],
                    'method' => $method['declaredName'], 'visibility' => $method['visibility'], 'line' => $method['line'],
                ];
            }
        }

        return $candidates;
    }

    /**
     * A protected override retains the existing abstract/interface contract exemption.
     *
     * @param Body $method
     */
    private function hasContract(array $method): bool
    {
        if ($method['visibility'] !== 'protected') {
            return false;
        }

        $type = $this->types[$method['scope']];
        $ancestors = [...$type['interfaces'], ...($type['parent'] === null ? [] : [$type['parent']])];

        return $this->hasNamedContract($ancestors, strtolower($method['name']));
    }

    /**
     * Missing contracts remain unknown; no vendor path is inspected implicitly.
     *
     * @param list<string> $names
     */
    private function hasNamedContract(array $names, string $method, array $seen = []): bool
    {
        foreach ($names as $name) {
            if (isset($seen[$name])) {
                continue;
            }

            $seen[$name] = true;
            $type = $this->types[$name] ?? null;
            if ($type === null) {
                return true;
            }

            $methods = $type['methods'];
            if ($type['abstract'] && isset($methods[$method])) {
                return true;
            }

            $parents = [...$type['interfaces'], ...($type['parent'] === null ? [] : [$type['parent']])];
            if ($this->hasNamedContract($parents, $method, $seen)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lexical self and parent differ from late-bound this/static receivers.
     *
     * @param MethodCall $call
     */
    private function markCall(string $consumer, string $scope, array $call): void
    {
        $type = $this->surfaces[$scope];
        $target = match ($call['receiver']) {
            'this', 'static' => $consumer,
            'self'           => $scope,
            'parent'         => $type['parent'],
            default          => $call['receiver'],
        };
        if ($target === null) {
            return;
        }

        $receiver = $this->surfaces[$target] ?? [];
        $methods = $receiver['methods'] ?? [];
        if (in_array($call['receiver'], ['this', 'self'], true)) {
            $methods = array_replace($methods, $this->privateMethods($type['methods'], $scope));
        }

        $selected = $call['method'] === null ? $methods : array_intersect_key($methods, [$call['method'] => true]);
        foreach ($selected as $method) {
            if ($this->isVisible($method, $scope)) {
                $this->used[$method['origin']] = true;
            }
        }
    }

    /**
     * Private dispatch uses the declaring lexical scope even on a child instance.
     *
     * @param Methods $methods
     *
     * @return Methods
     */
    private function privateMethods(array $methods, string $scope): array
    {
        return array_filter($methods, static fn (array $method): bool => $method['visibility'] === 'private' && $method['scope'] === $scope);
    }

    /**
     * Foreign calls cannot reach private methods; protected access requires related types.
     *
     * @param Method $method
     */
    private function isVisible(array $method, string $scope): bool
    {
        if ($method['visibility'] === 'public' || $method['scope'] === $scope) {
            return true;
        }

        if ($method['visibility'] === 'private' || $method['scope'] === null) {
            return false;
        }

        return $this->isAncestor($scope, $method['scope']) || $this->isAncestor($method['scope'], $scope);
    }

    /**
     * Bound ancestry to configured declarations and terminate cycles.
     */
    private function isAncestor(string $child, string $ancestor): bool
    {
        $seen = [];
        $current = $child;
        while (isset($this->types[$current]) && ! isset($seen[$current])) {
            $seen[$current] = true;
            $type = $this->types[$current];
            $parent = $type['parent'];
            if ($parent === $ancestor) {
                return true;
            }

            if ($parent === null) {
                return false;
            }

            $current = $parent;
        }

        return false;
    }
}
