<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Naming;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;

/**
 * @phpstan-import-type NamingType from FileFacts
 * @phpstan-import-type NamingDeclaration from FileFacts
 * @phpstan-import-type NamingFacts from FileFacts
 *
 * @phpstan-type Methods array<string, NamingDeclaration>
 * @phpstan-type Types array<string, NamingType>
 * @phpstan-type Edges array<string, list<string>>
 * @phpstan-type Names array<string, true>
 * @phpstan-type TraitNames array{methods: Methods, aliases: Names}
 * @phpstan-type ConsumerNames array{contracts: array<string, Names>, destinations: array<string, Names>}
 * @phpstan-type Context array{declarations: Methods, contracts: Names, occupied: list<string>, resolved: bool}
 */
#[Rule(
    label: 'Redundant naming:',
    advice: 'Remove words already supplied by the class or namespace; let the local context carry that meaning.',
    default: 80,
)]
final class AvoidRedundantNaming extends Check
{
    /**
     * Set the similarity percentage needed for a finding.
     *
     * @param int $threshold Threshold used to decide whether to report the measured value.
     */
    public function __construct(private readonly int $threshold = 80) {}

    /**
     * Identify this rule in reports.
     */
    public function id(): string
    {
        return 'avoid_redundant_naming';
    }

    /**
     * Use the already parsed syntax tree.
     *
     * @return list<string>
     */
    public function requiredAnalyses(): array
    {
        return ['naming'];
    }

    /**
     * Compare names against the context already expressed by their owners.
     *
     * @return iterable<Violation>
     */
    public function checkFile(FileFacts $file): iterable
    {
        $naming = $file->metrics['naming'] ?? [];
        if (! array_key_exists('types', $naming)) {
            foreach ($this->violations($file->path, $naming) as $violation) {
                yield $violation;
            }
        }
    }

    /**
     * Source-defined names and inheritance contracts are complete only after project collection.
     */
    public function checkProject(ProjectFacts $project): iterable
    {
        if ($this->threshold <= 0) {
            return;
        }

        $types = $this->typeIndex($project);
        $contexts = [];
        $resolved = [];
        $consumerNames = ['contracts' => [], 'destinations' => []];
        $inheritance = array_map(static fn (array $type): array => $type['inherits'], $types);
        $consumption = array_map(static fn (array $type): array => [...$type['inherits'], ...($type['traits'] ?? [])], $types);
        foreach ($types as $name => $type) {
            $inherited = [];
            foreach ($type['inherits'] as $parent) {
                $inherited += $this->inheritedMethods(strtolower($parent), $types);
            }

            $traitNames = $this->traitNames($type, $types);
            $this->recordConsumerNames($type, $traitNames, $inheritance, $consumption, $consumerNames);
            $imports = $traitNames['methods'];
            $required = array_filter($imports, static fn (array $method): bool => $method['abstract']);
            $concrete = array_filter($inherited, static fn (array $method): bool => ! $method['abstract']);
            $contexts[$name] = [
                'declarations' => $type['methodDeclarations'] ?? [],
                'contracts'    => array_fill_keys(array_keys($inherited + $required), true),
                'occupied'     => array_keys(($type['methodDeclarations'] ?? []) + $imports + $concrete),
                'resolved'     => $this->hasCompleteAncestry($name, $types, $resolved),
            ];
        }

        yield from $this->uniqueSuggestions($project, $this->includeConsumerNames($contexts, $consumerNames));
    }

    /**
     * Preserve override names and reserve the method names bound by known consumers.
     *
     * @param array<string, Context> $contexts
     * @param ConsumerNames          $consumerNames
     *
     * @return array<string, Context>
     */
    private function includeConsumerNames(array $contexts, array $consumerNames): array
    {
        $contracts = $consumerNames['contracts'];
        $destinations = $consumerNames['destinations'];
        foreach ($contexts as $name => $context) {
            $fixed = $contracts[$name] ?? [];
            $context['contracts'] += $fixed;
            array_push($context['occupied'], ...array_keys($fixed + ($destinations[$name] ?? [])));
            $contexts[$name] = $context;
        }

        return $contexts;
    }

    /**
     * PHP cannot install two methods on one owner or two types in one namespace under the same name.
     *
     * @param array<string, Context> $contexts
     *
     * @return iterable<Violation>
     */
    private function uniqueSuggestions(ProjectFacts $project, array $contexts): iterable
    {
        $suggestions = [];
        foreach ($project->files as $file => $metrics) {
            $naming = $metrics['naming'] ?? [];
            if (! array_key_exists('types', $naming)) {
                continue;
            }

            foreach ($this->violations($file, $this->namingContext($naming, $contexts)) as $key => $violation) {
                $suggestions[$key] = array_key_exists($key, $suggestions) ? null : $violation;
            }
        }

        yield from array_values(array_filter($suggestions));
    }

    /**
     * Legacy direct facts retain their local behavior without pretending that project contracts exist.
     *
     * @param NamingFacts|array{} $naming
     *
     * @return iterable<string, Violation>
     */
    private function violations(string $file, array $naming): iterable
    {
        if ($this->threshold <= 0 || $naming === []) {
            return;
        }

        $threshold = $this->normalisedSimilarityThreshold($this->threshold);
        $analyzer = new RedundantNamingAnalyzer($threshold);
        foreach ($analyzer->analyze($naming) as $finding) {
            $owner = $finding['className'];
            $isMethod = $finding['type'] === 'method';
            $similarity = (int) round($finding['similarity']);
            [$current] = explode('(', $finding['current'], 2);
            [$suggested] = explode('(', $finding['suggested'], 2);
            $destination = $isMethod
                ? $owner.'::'.$suggested
                : substr($owner, 0, -strlen($current)).$suggested;

            yield strtolower($destination) => new Violation(
                rule: $this->id(), file: $file, value: $similarity, threshold: (int) $threshold,
                method: $isMethod ? $current : null, class: $isMethod ? $owner : $current, line: $finding['line'],
                message: sprintf('Redundant naming: %s → %s (%d%%)', $current, $suggested, $similarity),
            );
        }
    }

    /**
     * Conditional or duplicated declarations cannot donate native naming contracts to another type.
     *
     * @return Types
     */
    private function typeIndex(ProjectFacts $project): array
    {
        $index = [];
        $excluded = [];
        foreach ($project->files as $metrics) {
            $naming = $metrics['naming'] ?? [];
            foreach ($naming['types'] ?? [] as $type) {
                $name = strtolower($type['name']);
                if (! ($type['unconditional'] ?? false) || ($type['ambiguous'] ?? false) || array_key_exists($name, $index)) {
                    $excluded[$name] = true;
                }

                $index[$name] = $type;
            }
        }

        return array_diff_key($index, $excluded);
    }

    /**
     * A missing or ambiguous ancestor can still require the current public method name.
     *
     * @param Types               $types
     * @param array<string, bool> $resolved
     */
    private function hasCompleteAncestry(string $name, array $types, array &$resolved): bool
    {
        if (array_key_exists($name, $resolved)) {
            return $resolved[$name];
        }

        $resolved[$name] = false;
        $type = $types[$name] ?? null;
        if ($type === null || ! ($type['traitsResolved'] ?? false)) {
            return false;
        }

        foreach ([...$type['inherits'], ...($type['traits'] ?? [])] as $ancestor) {
            if (! $this->hasCompleteAncestry(strtolower($ancestor), $types, $resolved)) {
                return false;
            }
        }

        $resolved[$name] = true;

        return true;
    }

    /**
     * Visible source ancestor declarations constrain names; private parent methods remain separate bindings.
     *
     * @param Types               $types
     * @param array<string, true> $seen
     *
     * @return Methods
     */
    private function inheritedMethods(string $name, array $types, array &$seen = []): array
    {
        $type = $types[$name] ?? null;
        if (array_key_exists($name, $seen) || $type === null) {
            return [];
        }

        $seen[$name] = true;
        $methods = [];
        foreach ($type['inherits'] as $parent) {
            $methods += $this->inheritedMethods(strtolower($parent), $types, $seen);
        }

        $traits = $this->traitNames($type, $types);
        $owned = ($type['methodDeclarations'] ?? []) + $traits['methods'];

        return array_replace($methods, array_filter($owned, static fn (array $declaration): bool => ! $declaration['private']));
    }

    /**
     * Imported methods and aliases occupy names independently of source naming contracts.
     *
     * @param NamingType    $type
     * @param TraitNames    $traitNames
     * @param Edges         $inheritance
     * @param Edges         $consumption
     * @param ConsumerNames $names
     */
    private function recordConsumerNames(array $type, array $traitNames, array $inheritance, array $consumption, array &$names): void
    {
        $traits = $type['traits'] ?? [];
        $imports = array_fill_keys(array_keys($traitNames['methods']), true);
        $declarations = array_fill_keys(array_keys($type['methodDeclarations'] ?? []), true);
        $this->recordConsumerEdges($type['inherits'], $imports, $inheritance, $names['contracts']);
        $this->recordConsumerEdges([...$type['inherits'], ...$traits], $declarations, $consumption, $names['contracts']);

        foreach ($type['traitGroups'] ?? [] as $group) {
            foreach ($group['adaptations'] as $adaptation) {
                $sources = $adaptation['trait'] === null ? $traits : [$adaptation['trait']];
                $this->recordConsumerEdges($sources, [$adaptation['method'] => true], $consumption, $names['contracts']);
            }
        }

        $this->recordConsumerEdges($traits, $imports + $traitNames['aliases'], $consumption, $names['destinations']);
    }

    /**
     * A descendant can depend on the current override or already own the proposed destination.
     *
     * @param list<string>         $parents
     * @param Names                $methods
     * @param Edges                $edges
     * @param array<string, Names> $descendants
     */
    private function recordConsumerEdges(array $parents, array $methods, array $edges, array &$descendants): void
    {
        if ($methods === []) {
            return;
        }

        $seen = [];
        while ($parents !== []) {
            $name = strtolower(array_pop($parents));
            $ancestors = $edges[$name] ?? null;
            if ($ancestors === null || array_key_exists($name, $seen)) {
                continue;
            }

            $seen[$name] = true;
            $descendants[$name] = ($descendants[$name] ?? []) + $methods;
            array_push($parents, ...$ancestors);
        }
    }

    /**
     * A trait's own declarations take precedence over methods from nested imports.
     *
     * @param NamingType          $type
     * @param Types               $types
     * @param array<string, true> $seen
     *
     * @return TraitNames
     */
    private function traitNames(array $type, array $types, array &$seen = []): array
    {
        $seen[strtolower($type['name'])] = true;
        $imports = [];
        $adaptations = array_merge(...array_column($type['traitGroups'] ?? [], 'adaptations'));
        $aliases = array_fill_keys(array_filter(array_column($adaptations, 'alias'), is_string(...)), true);
        foreach ($type['traits'] ?? [] as $trait) {
            $trait = strtolower($trait);
            $source = $types[$trait] ?? null;
            if (array_key_exists($trait, $seen) || $source === null || $source['kind'] !== 'trait') {
                continue;
            }

            $nested = $this->traitNames($source, $types, $seen);
            $imports += ($source['methodDeclarations'] ?? []) + $nested['methods'];
            $aliases += $nested['aliases'];
        }

        return ['methods' => $imports, 'aliases' => $aliases];
    }

    /**
     * New project proofs apply only to the exact direct declaration at the method's source byte position.
     *
     * @param NamingFacts            $naming
     * @param array<string, Context> $contexts
     *
     * @return NamingFacts
     */
    private function namingContext(array $naming, array $contexts): array
    {
        $naming['existingTypes'] = array_keys($contexts);
        $methods = [];
        foreach ($naming['methods'] as $method) {
            $name = strtolower($method['class'] ?? '');
            $context = $contexts[$name] ?? null;
            $declarations = $context['declarations'] ?? [];
            $key = strtolower($method['methodName']);
            $declaration = $declarations[$key] ?? [];
            $start = $method['declarationStart'] ?? -1;
            if ($context !== null && $start >= 0 && ($declaration['start'] ?? null) === $start) {
                $method['hasUnresolvedNameContract'] = ! $context['resolved'];
                $method['hasNativeNameContract'] = array_key_exists($key, $context['contracts']);
                $method['occupiedMethods'] = $context['occupied'];
            }

            $methods[] = $method;
        }

        $naming['methods'] = $methods;

        return $naming;
    }

    /**
     * Convert the configured similarity percentage into a fractional cutoff.
     */
    private function normalisedSimilarityThreshold(int $threshold): float
    {
        $isPercentage = $threshold >= 1 && $threshold <= 100;

        return $isPercentage ? (float) $threshold : 80.0;
    }
}
