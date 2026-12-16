<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\Composition\BehaviorComposition;
use Cosmira\Soda\Analysis\Control\TypeDispatchAnalysis;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Repeated resolution of the same type family belongs behind one operation boundary.
 *
 * @phpstan-import-type ProjectTypes from BehaviorComposition
 */
#[Rule(
    label: 'Repeated type dispatch:',
    advice: 'Centralize repeated dispatch of the same type or discriminator family.',
    severity: 'error',
    default: 1,
)]
final class NoRepeatedTypeDispatch extends Check
{
    /**
     * Require repetition in distinct methods, never a count of tests inside one method.
     *
     * @param int $minMethods Minimum number of distinct methods required for a repeated pattern.
     */
    public function __construct(private readonly int $minMethods = 2)
    {
        throw_if($minMethods < 2, \InvalidArgumentException::class, 'minMethods must be at least 2.');
    }

    /**
     * Group identical type sets within each named class and retain all contributing methods.
     */
    public function checkFile(FileFacts $file): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, Stmt\Class_::class) as $class) {
            if ($class->name === null || $class->extends !== null || $class->getTraitUses() !== []) {
                continue;
            }

            $groups = [];
            foreach ($class->getMethods() as $method) {
                foreach ((new TypeDispatchAnalysis)->decisions($method) as $decision) {
                    $key = serialize($decision);
                    $groups[$key][] = [
                        'types'  => $decision['types'],
                        'origin' => $method->name->toLowerString(),
                        'name'   => $method->name->toString(),
                        'line'   => $method->getStartLine(),
                    ];
                }
            }

            foreach ($this->repetitions($groups) as [$types, $methods, $line]) {
                yield new Violation(
                    rule: $this->id(), file: $file->path, value: count($methods), threshold: $this->minMethods - 1,
                    class: CallableIdentity::type($class),
                    line: $line,
                    message: sprintf(
                        'Type/discriminator set %s is dispatched in methods %s. Centralize the type-specific operation instead of repeating the dispatch.',
                        implode(', ', $types), implode(', ', $methods),
                    ),
                );
            }
        }
    }

    /**
     * Count independent implementations after trait selection and inheritance have resolved.
     */
    public function checkProject(ProjectFacts $project): iterable
    {
        $resolved = (new BehaviorComposition)->project($project);
        foreach ($resolved as $type) {
            $isComposed = $type['parent'] !== null || $type['uses'] !== [];
            if ($type['kind'] !== 'class' || ! $isComposed) {
                continue;
            }

            $groups = [];
            foreach ($type['methods'] as $method) {
                foreach ($method['dispatches'] as $family) {
                    $key = serialize([$family, $this->selectorBinding($family['selector'], $method['scope'], $resolved)]);
                    $groups[$key][] = [
                        'types'  => $family['types'],
                        'origin' => $method['origin'],
                        'name'   => $method['name'],
                        'line'   => $type['line'],
                    ];
                }
            }

            foreach ($this->repetitions($groups) as [$types, $methods, $line]) {
                yield new Violation(
                    rule: $this->id(), file: $type['file'], value: count($methods), threshold: $this->minMethods - 1,
                    class: $type['name'], line: $line,
                    message: 'Type/discriminator set '.implode(', ', $types).' is repeated in composed methods '.implode(', ', $methods).'. Centralize the type-specific operation.',
                );
            }
        }
    }

    /**
     * Trait aliases follow the original implementation in the resolved method table.
     *
     * @param array<string, non-empty-list<array{types: list<string>, origin: string, name: string, line: int}>> $groups
     *
     * @return iterable<array{list<string>, array<string, string>, int}>
     */
    private function repetitions(array $groups): iterable
    {
        foreach ($groups as $group) {
            $methods = [];
            foreach ($group as $row) {
                $methods[$row['origin']] ??= $row['name'];
            }

            if (count($methods) >= $this->minMethods) {
                ['types' => $types] = $group[0];
                yield [$types, $methods, min(array_column($group, 'line'))];
            }
        }
    }

    /**
     * A parent's private selector and a child's same-named property occupy different slots.
     *
     * @param ProjectTypes $resolved
     */
    private function selectorBinding(?string $selector, ?string $scope, array $resolved): ?string
    {
        if ($scope === null || $selector === null || ! str_starts_with($selector, '$this->')) {
            return $selector;
        }

        $property = explode('->', substr($selector, strlen('$this->')), 2)[0];
        $lexical = $resolved[$scope] ?? [];
        $visibility = ($lexical['properties'] ?? [])[$property] ?? null;

        return $visibility === 'private' ? $scope.'::'.$selector : $selector;
    }

    /**
     * Return the stable rule identifier.
     */
    public function id(): string
    {
        return 'no_repeated_type_dispatch';
    }

    /**
     * Reuse resolved syntax without additional metrics.
     */
    public function requiredAnalyses(): array
    {
        return ['classBehavior'];
    }
}
