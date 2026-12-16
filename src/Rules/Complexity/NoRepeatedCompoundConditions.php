<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\Complexity\CompoundConditionFingerprint;
use Cosmira\Soda\Analysis\Complexity\CompoundConditionScope;
use Cosmira\Soda\Analysis\Composition\BehaviorComposition;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use InvalidArgumentException;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Reports structural repetition without claiming shared domain meaning.
 *
 * @phpstan-type Occurrence array{name: string, file: string, lines: non-empty-list<int>}
 *
 * @phpstan-import-type ProjectDeclaration from BehaviorComposition
 * @phpstan-import-type ProjectTypes from BehaviorComposition
 * @phpstan-import-type ProjectMethod from BehaviorComposition
 */
#[Rule(
    label: 'Methods repeating a compound condition:',
    advice: 'Extract a named predicate when the repeated conditions express the same decision. Reevaluate it at each use; do not cache mutable state.',
    default: 2,
    comparison: 'max',
)]
final class NoRepeatedCompoundConditions extends Check
{
    /**
     * Set the minimum number of distinct methods sharing a condition.
     *
     * @param int $minMethods Minimum number of distinct methods required for a repeated pattern.
     */
    public function __construct(private readonly int $minMethods = 3)
    {
        throw_if($minMethods < 2, InvalidArgumentException::class, 'minMethods must be at least 2.');
    }

    /**
     * Report one finding per condition group in each eligible class.
     */
    public function checkFile(FileFacts $file): iterable
    {
        $scope = new CompoundConditionScope;
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, Stmt\Class_::class) as $class) {
            if ($class->name === null || $class->extends !== null || $class->getTraitUses() !== []) {
                continue;
            }

            $name = CallableIdentity::type($class);
            foreach ($this->groups($class, $scope->properties($class), $scope) as $methods) {
                if (count($methods) >= $this->minMethods) {
                    yield $this->violation($file->path, $name, $methods);
                }
            }
        }
    }

    /**
     * Include conditions supplied by known parent classes and traits across source files.
     */
    public function checkProject(ProjectFacts $project): iterable
    {
        $resolved = (new BehaviorComposition)->project($project);
        foreach ($resolved as $type) {
            $isComposed = $type['parent'] !== null || $type['uses'] !== [];
            if ($type['kind'] !== 'class' || ! $isComposed) {
                continue;
            }

            $groups = $this->composedGroups($type, $resolved);
            foreach ($groups as $methods) {
                if (count($methods) < $this->minMethods) {
                    continue;
                }

                $first = reset($methods);
                $locations = array_map(static fn (array $method): string => $method['name'].'() at '.$method['file'].':'.implode(', ', array_unique($method['lines'])), $methods);
                yield new Violation(
                    rule: $this->id(), file: $first['file'], value: count($methods), threshold: $this->minMethods - 1,
                    class: $type['name'], line: min($first['lines']),
                    message: 'The same compound condition appears in '.count($methods).' composed methods: '.implode('; ', $locations).'. Extract a predicate if these express one decision.',
                );
            }
        }
    }

    /**
     * Group composed method decisions by their expression and resolved lexical bindings.
     *
     * @param ProjectDeclaration $type
     * @param ProjectTypes       $resolved
     *
     * @return array<string, non-empty-array<string, Occurrence>>
     */
    private function composedGroups(array $type, array $resolved): array
    {
        $groups = [];
        foreach ($type['methods'] as $method) {
            $origin = $method['origin'];
            foreach ($method['conditions'] as $condition) {
                $bindings = $this->propertyBindings($condition['properties'], $method, $type, $resolved);
                if ($bindings === null) {
                    continue;
                }

                foreach ($condition['relativeConstants'] ?? [] as $owner) {
                    $bindings['constant:'.$owner] = $owner === 'static' ? strtolower($type['name']) : $method['scope'];
                }

                $key = $condition['key'].serialize($bindings);
                $occurrences = $groups[$key] ?? [];
                $previous = $occurrences[$origin] ?? null;
                $lines = $previous['lines'] ?? [];
                $lines[] = $condition['line'];
                $occurrences[$origin] = [
                    'name' => $previous['name'] ?? $method['name'], 'file' => $method['file'], 'lines' => $lines,
                ];
                $groups[$key] = $occurrences;
            }
        }

        return $groups;
    }

    /**
     * Bind private reads to their lexical owner and other reads to the effective receiver.
     *
     * @param list<string>       $properties
     * @param ProjectMethod      $method
     * @param ProjectDeclaration $type
     * @param ProjectTypes       $resolved
     *
     * @return array<string, string>|null
     */
    private function propertyBindings(array $properties, array $method, array $type, array $resolved): ?array
    {
        $scope = $method['scope'] ?? strtolower($type['name']);
        $lexical = $resolved[$scope] ?? $type;
        $bindings = [];
        $lexicalProperties = $lexical['properties'];
        $lexicalOrigins = $lexical['propertyOrigins'];
        foreach ($properties as $property) {
            $private = ($lexicalProperties[$property] ?? null) === 'private'
                && ($lexicalOrigins[$property] ?? null) === $scope;
            $owner = $private ? $lexical : $type;
            $origins = $owner['propertyOrigins'];
            $blocked = $owner['blockedReads'];
            $origin = $origins[$property] ?? null;
            if ($origin === null || isset($blocked[$property])) {
                return null;
            }

            $visibility = $owner['properties'];
            if (! $private && ($visibility[$property] ?? null) === 'private') {
                return null;
            }

            $bindings[$property] = $origin;
        }

        ksort($bindings);

        return $bindings;
    }

    /**
     * Group exact condition fingerprints by distinct owning method.
     *
     * @param array<string, true> $properties
     *
     * @return array<string, non-empty-array<string, non-empty-list<int>>>
     */
    private function groups(Stmt\Class_ $class, array $properties, CompoundConditionScope $scope): array
    {
        $syntax = new CompoundConditionFingerprint;
        $groups = [];
        foreach ($class->getMethods() as $method) {
            $name = $method->name->toString();
            foreach ($scope->conditions($method->stmts ?? []) as $condition) {
                $key = $syntax->encode($condition, $properties);
                if ($key === null || ! $syntax->hasBooleanOperator($condition)) {
                    continue;
                }

                $methods = $groups[$key] ?? [];
                $positions = $methods[$name] ?? [];
                $positions[] = $condition->getStartLine();
                $methods[$name] = $positions;
                $groups[$key] = $methods;
            }
        }

        return $groups;
    }

    /**
     * Preserve all locations and the maximum permitted method count in diagnostics.
     *
     * @param non-empty-array<string, non-empty-list<int>> $methods
     */
    private function violation(string $file, string $class, array $methods): Violation
    {
        $locations = [];
        $lines = [];
        foreach ($methods as $method => $positions) {
            $locations[] = $method.'() at lines '.implode(', ', array_unique($positions));
            array_push($lines, ...$positions);
        }

        return new Violation(
            rule: $this->id(), file: $file, value: count($methods), threshold: $this->minMethods - 1,
            class: $class,
            line: min($lines),
            message: sprintf('The same compound condition appears in %d methods: %s. Extract a named predicate if these occurrences express the same decision.', count($methods), implode('; ', $locations)),
        );
    }

    /**
     * Identify this standard check in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_repeated_compound_conditions';
    }

    /**
     * Resolve inherited and imported method bodies across files.
     *
     * @return list<string>
     */
    public function requiredAnalyses(): array
    {
        return ['classBehavior'];
    }
}
