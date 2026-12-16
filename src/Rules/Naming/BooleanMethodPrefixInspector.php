<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Naming;

use function array_fill_keys;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\ProjectFacts;

use function str_starts_with;

/**
 * @internal
 *
 * @phpstan-import-type FileMetrics from FileFacts
 * @phpstan-import-type NamingMethod from FileFacts
 * @phpstan-import-type NamingType from FileFacts
 *
 * @phpstan-type Contracts array<string, array{inherits: list<string>, methods: array<string, true>}>
 */
final readonly class BooleanMethodPrefixInspector
{
    /**
     * Method names and qualified method names explicitly ignored by the rule.
     *
     * @var array<string, true>
     */
    private array $ignored;

    /**
     * Declared methods and inherited type names used to resolve naming contracts.
     *
     * @var Contracts
     */
    private array $typeIndex;

    /**
     * Build the project inheritance index and configure boolean-method naming exceptions.
     *
     * @param list<string> $ignore
     * @param list<string> $allowedPrefixes
     */
    public function __construct(
        ProjectFacts $project,
        array $ignore,
        /**
         * Predicate prefixes permitted for boolean-returning methods.
         */
        private array $allowedPrefixes,
    ) {
        $this->ignored = array_fill_keys($ignore, true);
        $this->typeIndex = $this->typeIndex($project);
    }

    /**
     * Select boolean-returning methods that violate the configured naming policy.
     *
     * @param FileMetrics $metrics
     *
     * @return list<NamingMethod>
     */
    public function violations(array $metrics): array
    {
        $badMethods = [];

        $naming = $metrics['naming'] ?? [];
        foreach ($naming['methods'] ?? [] as $method) {
            $owner = $method['class'];
            if ($owner === null || ! in_array('bool', explode('|', $method['returnType'] ?? ''), true)) {
                continue;
            }

            $name = $method['methodName'];
            if ($this->hasAllowedPrefix($name) || array_key_exists($name, $this->ignored) || array_key_exists($method['name'], $this->ignored)) {
                continue;
            }

            if (! ($method['hasOverrideAttribute'] ?? false) && ! $this->hasDeclaredMethod(strtolower($owner), strtolower($name))) {
                $badMethods[] = $method;
            }
        }

        return $badMethods;
    }

    /**
     * Check the supplied input for allowed prefix.
     */
    private function hasAllowedPrefix(string $methodName): bool
    {
        foreach ($this->allowedPrefixes as $prefix) {
            if (str_starts_with($methodName, $prefix) && preg_match('/[A-Za-z][a-z]/', substr($methodName, strlen($prefix) - 1, 2)) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * PHP resolves both class and method names case-insensitively.
     *
     * @return Contracts
     */
    private function typeIndex(ProjectFacts $project): array
    {
        $index = [];
        foreach ($project->files as $metrics) {
            $naming = $metrics['naming'] ?? [];
            foreach ($naming['types'] ?? [] as $type) {
                $index[strtolower($type['name'])] = [
                    'inherits' => array_map(strtolower(...), $type['inherits']),
                    'methods'  => $this->visibleMethods($type),
                ];
            }
        }

        return $index;
    }

    /**
     * Private methods are local to the parent. Older snapshots contain only method names.
     *
     * @param NamingType $type
     *
     * @return array<string, true>
     */
    private function visibleMethods(array $type): array
    {
        $methods = [];
        $declarations = $type['methodDeclarations'] ?? [];
        foreach ($type['methods'] as $name) {
            $key = strtolower($name);
            $declaration = $declarations[$key] ?? [];
            if (! ($declaration['private'] ?? false)) {
                $methods[$key] = true;
            }
        }

        return $methods;
    }

    /**
     * Find a method contract in the type or its ancestors while avoiding inheritance cycles.
     */
    private function hasDeclaredMethod(string $typeName, string $methodName): bool
    {
        $visited = [$typeName => true];
        $typeRow = $this->typeIndex[$typeName] ?? [];
        $pending = $typeRow['inherits'] ?? [];

        while ($pending !== []) {
            $ancestor = array_pop($pending);
            if (array_key_exists($ancestor, $visited)) {
                continue;
            }

            $visited[$ancestor] = true;
            $ancestorType = $this->typeIndex[$ancestor] ?? null;

            if ($ancestorType === null) {
                continue;
            }

            $ancestorMethods = $ancestorType['methods'];
            if (array_key_exists($methodName, $ancestorMethods)) {
                return true;
            }

            $pending = [...$pending, ...$ancestorType['inherits']];
        }

        return false;
    }
}
