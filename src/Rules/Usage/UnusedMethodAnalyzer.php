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
 * @phpstan-import-type Declaration from BehaviorComposition as LocatedType
 *
 * @phpstan-type UsageType LocatedType&array{abstract: bool, interfaces: list<string>, ...}
 * @phpstan-type Body array{
 *   origin: string, scope: string, name: string, declaredName: string, class: string, file: string,
 *   visibility: string, line: int, abstract: bool, candidate: bool, calls: list<MethodCall>, ...
 * }
 * @phpstan-type LocalBody array{parent: ?string, methods: array<string, Body>}
 * @phpstan-type LocalBodies array<string, LocalBody>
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
            $local[$name] = [
                'parent'  => $type['parent'],
                'methods' => array_filter($type['methods'], static fn (array $method): bool => $method['scope'] === $name),
            ];
        }

        $candidates = [];
        foreach ($this->surfaces as $name => $type) {
            if ($type['kind'] === 'trait') {
                continue;
            }

            $candidates += $this->candidates($name, $local, $type['unknown']);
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
                if (array_key_exists($name, $types)) {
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
     * @param LocalBodies $local
     *
     * @return iterable<array{Body, LocalBody}>
     */
    private function bodies(string $consumer, array $local): iterable
    {
        $scope = $consumer;
        $seen = [];
        while ($scope !== null && array_key_exists($scope, $local) && ! array_key_exists($scope, $seen)) {
            $seen[$scope] = true;
            $declaration = $local[$scope];
            foreach ($declaration['methods'] as $method) {
                yield [$method, $declaration];
            }

            $scope = $declaration['parent'];
        }
    }

    /**
     * Inspect every alias before deduplicating findings at the original declaration.
     *
     * @param LocalBodies  $local
     * @param list<string> $unknown
     *
     * @return array<string, Finding>
     */
    private function candidates(string $consumer, array $local, array $unknown): array
    {
        $candidates = [];
        foreach ($this->bodies($consumer, $local) as [$method, $declaration]) {
            foreach ($method['calls'] as $call) {
                $this->markCall($consumer, $method['scope'], $declaration, $call);
            }

            $origin = $method['origin'];
            if ($unknown !== [] || $method['visibility'] === 'public') {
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

        $scope = $method['scope'];
        $pending = [$scope];
        $name = strtolower($method['name']);
        $seen = [];
        while ($pending !== []) {
            $ancestor = array_pop($pending);
            if (array_key_exists($ancestor, $seen)) {
                continue;
            }

            $seen[$ancestor] = true;
            $type = $this->types[$ancestor] ?? null;
            if ($type === null || ($ancestor !== $scope && $type['abstract'] && array_key_exists($name, $type['methods']))) {
                return true;
            }

            array_push($pending, ...$type['interfaces']);
            if ($type['parent'] !== null) {
                $pending[] = $type['parent'];
            }
        }

        return false;
    }

    /**
     * Lexical self and parent differ from late-bound this/static receivers.
     *
     * @param LocalBody  $type
     * @param MethodCall $call
     */
    private function markCall(string $consumer, string $scope, array $type, array $call): void
    {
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
        $name = $call['method'];
        $selected = $this->select($receiver['methods'] ?? [], $name);
        if (($call['instance'] ?? false) && $this->isAncestor($target, $scope)) {
            $private = $this->select($type['methods'], $name);
            $selected = array_filter($private, static fn (array $method): bool => $method['visibility'] === 'private') + $selected;
        }

        foreach ($selected as $method) {
            if ($this->isVisible($method, $scope)) {
                $this->used[$method['origin']] = true;
            }
        }
    }

    /**
     * Only dynamic names require scanning the entire receiver.
     *
     * @template T
     *
     * @param array<string, T> $methods
     *
     * @return array<string, T>
     */
    private function select(array $methods, ?string $name): array
    {
        if ($name === null) {
            return $methods;
        }

        return array_key_exists($name, $methods) ? [$name => $methods[$name]] : [];
    }

    /**
     * Foreign calls cannot reach private methods; protected access requires related types.
     *
     * @param array{visibility: string, scope: ?string, ...} $method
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
        while ($current !== $ancestor && array_key_exists($current, $this->types) && ! array_key_exists($current, $seen)) {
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
