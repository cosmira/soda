<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\Composition\BehaviorComposition;
use Cosmira\Soda\Analysis\Dependencies\ComposerTypeSources;
use Cosmira\Soda\Analysis\FactCollector;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\ParserException;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Support\ConfigException;

/**
 * A private declaration or a write does not establish a useful state responsibility.
 *
 * @phpstan-import-type Methods from BehaviorComposition
 * @phpstan-import-type FileMetrics from FileFacts
 */
#[Rule(
    label: 'Unread private state:',
    advice: 'Check whether storage keeps references or resources alive before removing unread private state.',
    severity: 'error',
)]
final class NoUnusedPrivateState extends Check
{
    /**
     * Report private fields and constants without reads or releases in the composed class.
     *
     * @throws ConfigException
     *
     * @return iterable<Violation>
     */
    public function checkProject(ProjectFacts $project): iterable
    {
        $sources = $this->withTraits($project);
        $resolved = (new BehaviorComposition)->project($sources);
        $types = [];
        $methodReads = [];
        foreach ($sources->files as $file => $facts) {
            foreach (array_intersect_key($facts['privateState'] ?? [], $resolved) as $key => $type) {
                $types[$key] = $type + ['file' => $file];
                $methodReads += $type['methodReads'];
            }
        }

        foreach ($resolved as $key => $class) {
            if ($class['kind'] === 'trait') {
                continue;
            }

            $surface = $this->surface($key, $types);
            $reads = $surface['reads'] + $this->selectedReads($class['methods'], $key, $methodReads);
            foreach ($surface['declarations'] as $member => $declaration) {
                $parts = explode(':', $member, 2);
                $kind = $parts[0];
                $name = $parts[1] ?? throw new \LogicException("Invalid private state key: {$member}.");
                if (array_key_exists($member, $reads) || array_key_exists($kind, $reads)) {
                    continue;
                }

                yield new Violation(
                    rule: $this->id(), file: $declaration['file'], value: 1, threshold: 0,
                    class: $class['name'], line: $declaration['line'],
                    message: $surface['missing'] === []
                        ? sprintf('Private %s %s is never read by %s, including its traits.', $kind, $name, $class['name'])
                        : sprintf('No read of private %s %s found in %s. Check unresolved traits before removal: %s.', $kind, $name, $class['name'], implode(', ', $surface['missing'])),
                );
            }
        }
    }

    /**
     * Imported bodies can read local fields, but only scanned declarations are reportable.
     *
     * @throws ConfigException
     */
    private function withTraits(ProjectFacts $project): ProjectFacts
    {
        $expanded = clone $project;
        $types = array_merge(...array_column($project->files, 'privateState'));
        $pending = array_merge(...array_column($types, 'traits'));
        $seen = array_fill_keys(array_keys($types), true);
        $sources = null;
        $collector = null;
        while ($pending !== []) {
            $name = array_pop($pending);
            $key = strtolower($name);
            if (array_key_exists($key, $seen)) {
                continue;
            }

            $seen[$key] = true;
            $match = $this->traitFacts(
                $collector ??= new FactCollector,
                ($sources ??= ComposerTypeSources::discover(array_keys($project->files)))->locate($name),
                $key,
            );
            if ($match === null) {
                continue;
            }

            [$path, $facts, $nested] = $match;
            $existing = $expanded->files[$path] ?? [];
            $expanded->files[$path] = [
                'privateState'  => ($existing['privateState'] ?? []) + ($facts['privateState'] ?? []),
                'classBehavior' => ($existing['classBehavior'] ?? []) + ($facts['classBehavior'] ?? []),
            ] + $facts;
            array_push($pending, ...$nested);
        }

        return $expanded;
    }

    /**
     * Only an unambiguous source declaring the requested trait can establish reads.
     *
     * @param list<string> $paths
     *
     * @throws ConfigException
     *
     * @return array{string, FileMetrics, list<string>}|null
     */
    private function traitFacts(FactCollector $collector, array $paths, string $key): ?array
    {
        $matches = [];
        foreach ($paths as $path) {
            try {
                $facts = $collector->collect($path, $this->requiredAnalyses())->metrics;
            } catch (ParserException $parserException) {
                throw new ConfigException($parserException->getMessage(), 0, $parserException);
            }

            $states = $facts['privateState'] ?? [];
            if (array_key_exists($key, $states)) {
                $matches[] = [$path, $facts, $states[$key]];
            }
        }

        if (count($matches) !== 1) {
            return null;
        }

        [$path, $facts, $trait] = $matches[0];
        if (! $trait['trait']) {
            return null;
        }

        $trait['declarations'] = [];
        $facts['privateState'] = [$key => $trait];
        $facts['classBehavior'] = array_intersect_key($facts['classBehavior'] ?? [], $facts['privateState']);

        return [$path, $facts, $trait['traits']];
    }

    /**
     * Compose only trait state: a parent's private members remain owned by the parent.
     *
     * @param array<string, array{file: string, traits: list<string>, declarations: array<string, int>, reads: array<string, true>, ...}> $types
     * @param array<string, bool>                                                                                                         $seen
     *
     * @return array{declarations: array<string, array{line: int, file: string}>, reads: array<string, true>, missing: list<string>}
     */
    private function surface(string $name, array $types, array &$seen = []): array
    {
        $key = strtolower($name);
        if ($seen[$key] ?? false) {
            return ['declarations' => [], 'reads' => [], 'missing' => []];
        }

        if (array_key_exists($key, $seen) || ! array_key_exists($key, $types)) {
            return ['declarations' => [], 'reads' => [], 'missing' => [$name]];
        }

        $seen[$key] = false;
        $type = $types[$key];
        $reads = $type['reads'];
        $declarations = [];
        $missing = [];
        foreach ($type['declarations'] as $member => $line) {
            $declarations[$member] = ['line' => $line, 'file' => $type['file']];
        }

        foreach ($type['traits'] as $trait) {
            $composed = $this->surface($trait, $types, $seen);
            $declarations += $composed['declarations'];
            $reads += $composed['reads'];
            array_push($missing, ...$composed['missing']);
        }

        $seen[$key] = true;

        return ['declarations' => $declarations, 'reads' => $reads, 'missing' => $missing];
    }

    /**
     * Only the selected bodies in the field owner's lexical scope establish reads of its private slots.
     *
     * @param Methods                            $methods
     * @param array<string, array<string, true>> $methodReads
     *
     * @return array<string, true>
     */
    private function selectedReads(array $methods, string $owner, array $methodReads): array
    {
        $reads = [];
        foreach ($methods as $method) {
            if ($method['scope'] === $owner) {
                $reads += $methodReads[$method['origin']] ?? [];
            }
        }

        return $reads;
    }

    /**
     * Identify this check in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_unused_private_state';
    }

    /**
     * Declare the fact collectors required by this check.
     */
    public function requiredAnalyses(): array
    {
        return ['privateState', 'classBehavior'];
    }
}
