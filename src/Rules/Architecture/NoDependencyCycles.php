<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Analysis\StronglyConnectedComponents;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;

/**
 * Prohibits cycles between namespace modules, using actual resolved type dependencies.
 *
 * @phpstan-import-type ConstructorInput from \Cosmira\Soda\Analysis\Design\OwnerStateEvidence
 *
 * @phpstan-type ModuleType array{name: string, file: string, line: int, module: string|null, construction: list<ConstructorInput>|null, depends_on?: list<string>, ...}
 * @phpstan-type Constructible array{name: string, file: string, construction: list<ConstructorInput>, ...}
 * @phpstan-type ModuleEdge array{source: string, target: string, file: string, line: int}
 * @phpstan-type ConstructorEdge array{source: string, target: string, file: string, line: int, parameter: string}
 * @phpstan-type ModuleGraph array{graph: array<string, list<string>>, edges: array<string, array<string, ModuleEdge>>}
 * @phpstan-type ConstructorGraph array{graph: array<string, list<string>>, edges: array<string, array<string, ConstructorEdge>>}
 */
#[Rule(
    label: 'Module dependency cycles:',
    advice: 'Remove mutual module dependencies and mandatory constructor cycles; simplify collaboration rather than hiding a cycle with another layer.',
    severity: 'error',
)]
final class NoDependencyCycles extends Check
{
    /**
     * Configure the namespace prefixes that define dependency module boundaries.
     *
     * @param list<string> $modules Namespace prefixes; without them each exact namespace is a module.
     */
    public function __construct(
        /**
         * Namespace prefixes used to group class dependencies into modules.
         */
        private readonly array $modules = [],
    ) {}

    /**
     * Report mutually dependent modules using resolved local type dependencies.
     */
    public function checkProject(ProjectFacts $project): iterable
    {
        $classes = $this->classes($project);
        $dependencies = $this->dependencies($classes);
        foreach ((new StronglyConnectedComponents)->collect($dependencies['graph']) as $component) {
            if (count($component) >= 2) {
                yield $this->cycleViolation($component, $dependencies);
            }
        }

        yield from $this->constructorCycles($classes);
    }

    /**
     * Required constructor dependencies can make ordinary construction cyclic within one module.
     *
     * @param array<string, ModuleType> $classes
     *
     * @return iterable<Violation>
     */
    private function constructorCycles(array $classes): iterable
    {
        $types = [];
        foreach ($classes as $key => $type) {
            if ($type['construction'] === null || $type['module'] === null) {
                continue;
            }

            $types[$key] = $type;
        }

        $dependencies = $this->constructorDependencies($types);
        $graph = $dependencies['graph'];
        foreach ((new StronglyConnectedComponents)->collect($graph) as $component) {
            $modules = array_unique(array_map($this->module(...), $component));
            if (count($modules) !== 1) {
                continue;
            }

            $first = $component[0];
            if (count($component) === 1 && ! in_array($first, $graph[$first] ?? [], true)) {
                continue;
            }

            yield $this->constructorViolation($component, $dependencies);
        }
    }

    /**
     * Only targets with their own exact construction facts become graph vertices and edges.
     *
     * @param array<string, Constructible> $types
     *
     * @return ConstructorGraph
     */
    private function constructorDependencies(array $types): array
    {
        $graph = [];
        $edges = [];
        foreach ($types as $name => $type) {
            $targets = [];
            $proofs = [];
            foreach ($type['construction'] as $dependency) {
                $target = $dependency['target'];
                $destination = $types[$target] ?? null;
                if ($destination === null) {
                    continue;
                }

                $targets[] = $target;
                $proofs[$target] ??= [
                    'source' => $type['name'], 'target' => $destination['name'],
                    'file'   => $type['file'], 'line' => $dependency['line'], 'parameter' => $dependency['parameter'],
                ];
            }

            $graph[$name] = array_values(array_unique($targets));
            $edges[$name] = $proofs;
        }

        return ['graph' => $graph, 'edges' => $edges];
    }

    /**
     * Explain the parameter forcing each participant to be constructed before its predecessor.
     *
     * @param non-empty-list<string> $component
     * @param ConstructorGraph       $dependencies
     */
    private function constructorViolation(array $component, array $dependencies): Violation
    {
        $graph = $dependencies['graph'];
        if (count($component) > 1) {
            // A self-loop alone cannot explain a mutual dependency.
            $first = $component[0];
            $graph[$first] = array_values(array_diff($graph[$first] ?? [], [$first]));
        }

        $cycle = StronglyConnectedComponents::cyclePath($graph, $component);
        $proof = $this->cycleEvidence($cycle, $dependencies['edges']);

        return new Violation(
            rule: $this->id(), file: $proof['file'],
            value: count($component), threshold: 0, line: $proof['line'],
            message: 'Constructor dependency cycle: '.$proof['text']
                .'. Each exact type requires an existing instance of the next; ordinary construction has no starting point.'
                .' Review whether these collaborators should be one object or whether the reverse dependency is unnecessary.'
                .' Do not add a service locator, nullable test seam or an interface solely to hide the cycle.',
        );
    }

    /**
     * Attach module ownership and declaration locations to resolved project types.
     *
     * @return array<string, ModuleType>
     */
    private function classes(ProjectFacts $project): array
    {
        $classes = [];
        $names = [];
        foreach ($project->files as $file => $facts) {
            $design = $facts['ownerDesign'] ?? [];
            array_push($names, ...($design['declarations'] ?? []));
            $owners = $design['types'] ?? [];
            foreach ($facts['classes'] as $name => $class) {
                $key = strtolower($name);
                $owner = $owners[$key] ?? null;
                $classes[$key] = $class + ['construction' => $owner['construction'] ?? null, 'file' => $file, 'module' => $this->module($name), 'name' => $name];
            }
        }

        return array_intersect_key($classes, array_filter(array_count_values($names), static fn (int $count): bool => $count === 1));
    }

    /**
     * Build module edges and retain one concrete type dependency proving each edge.
     *
     * @param array<string, ModuleType> $classes
     *
     * @return ModuleGraph
     */
    private function dependencies(array $classes): array
    {
        $graph = [];
        $edges = [];
        foreach ($classes as $class) {
            $from = $class['module'];
            if ($from === null) {
                continue;
            }

            $targets = $graph[$from] ?? [];
            $proofs = $edges[$from] ?? [];
            foreach ($class['depends_on'] ?? [] as $dependency) {
                $targetClass = $classes[strtolower($dependency)] ?? [];
                $to = $targetClass['module'] ?? null;
                if ($to === null || $from === $to) {
                    continue;
                }

                $targets[] = $to;
                $proofs[$to] ??= ['file' => $class['file'], 'line' => $class['line'], 'source' => $class['name'], 'target' => $dependency];
            }

            $graph[$from] = array_values(array_unique($targets));
            $edges[$from] = $proofs;
        }

        return ['graph' => $graph, 'edges' => $edges];
    }

    /**
     * Explain one real closed path while retaining the size of the complete component.
     *
     * @param non-empty-list<string> $component
     * @param ModuleGraph            $dependencies
     */
    private function cycleViolation(array $component, array $dependencies): Violation
    {
        $cycle = StronglyConnectedComponents::cyclePath($dependencies['graph'], $component);
        $proof = $this->cycleEvidence($cycle, $dependencies['edges']);

        return new Violation(
            rule: $this->id(), file: $proof['file'],
            value: count($component), threshold: 0, line: $proof['line'],
            message: 'Mutually dependent modules: '.implode(', ', $component)
                .'. Cycle: '.implode(' -> ', $cycle).'. Edges: '.$proof['text']
                .'. Remove the dependency cycle across module boundaries.',
        );
    }

    /**
     * Each hop in a closed path must have a witness in the same graph.
     *
     * @param non-empty-list<string>                                   $cycle
     * @param array<string, array<string, ModuleEdge|ConstructorEdge>> $edges
     *
     * @return array{file: string, line: int, text: string}
     */
    private function cycleEvidence(array $cycle, array $edges): array
    {
        $first = null;
        $source = $cycle[0];
        $evidence = [];
        foreach (array_slice($cycle, 1) as $target) {
            $outgoing = $edges[$source] ?? [];
            $edge = $outgoing[$target] ?? throw new \LogicException('Missing dependency edge.');
            $first ??= $edge;
            $parameter = array_key_exists('parameter', $edge) ? '::__construct($'.$edge['parameter'].')' : '';
            $evidence[] = $edge['source'].$parameter.' -> '.$edge['target'].' ('.$edge['file'].':'.$edge['line'].')';
            $source = $target;
        }

        $location = $first ?? throw new \LogicException('A cycle must contain an edge.');

        return ['file' => $location['file'], 'line' => $location['line'], 'text' => implode('; ', $evidence)];
    }

    /**
     * Select the longest configured namespace prefix, or the exact namespace by default.
     */
    private function module(string $class): ?string
    {
        if ($this->modules === []) {
            $separator = strrpos($class, '\\');

            return $separator === false ? '<global>' : strtolower(substr($class, 0, $separator));
        }

        $match = null;
        $qualified = strtolower($class);
        foreach ($this->modules as $module) {
            $prefix = strtolower(trim($module, '\\'));
            $isMoreSpecific = $match === null || strlen($prefix) > strlen($match);
            $namespacePrefix = $prefix.'\\';
            if (str_starts_with($qualified, $namespacePrefix) && $isMoreSpecific) {
                $match = $prefix;
            }
        }

        return $match;
    }

    /**
     * Identify this check in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_dependency_cycles';
    }

    /**
     * Declare the fact collectors required by this check.
     */
    public function requiredAnalyses(): array
    {
        return ['structure', 'coupling', 'ownerDesign'];
    }
}
