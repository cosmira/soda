<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\Composition\BehaviorComposition;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;

/**
 * A private declaration or a write does not establish a useful state responsibility.
 *
 * @phpstan-import-type Methods from BehaviorComposition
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
     * @return iterable<Violation>
     */
    public function checkProject(ProjectFacts $project): iterable
    {
        $types = [];
        $methodReads = [];
        $resolved = (new BehaviorComposition)->project($project);
        foreach ($project->files as $file => $facts) {
            foreach ($facts['privateState'] ?? [] as $key => $type) {
                $types[$key] = $type + ['file' => $file];
                $methodReads += $type['methodReads'];
            }
        }

        foreach ($types as $key => $type) {
            if ($type['trait']) {
                continue;
            }

            $surface = $this->surface($key, $types);
            $class = $resolved[$key] ?? ['methods' => []];
            $reads = $surface['reads'] + $this->selectedReads($class['methods'], $key, $methodReads);
            foreach ($surface['declarations'] as $member => $declaration) {
                [$kind, $name] = explode(':', $member, 2);
                $dynamic = $kind.':*';
                if (array_key_exists($member, $reads) || array_key_exists($dynamic, $reads)) {
                    continue;
                }

                yield new Violation(
                    rule: $this->id(), file: $declaration['file'], value: 1, threshold: 0,
                    class: $type['name'], line: $declaration['line'],
                    message: sprintf('Private %s %s is never read by %s, including its traits.', $kind, $name, $type['name']),
                );
            }
        }
    }

    /**
     * Compose only trait state: a parent's private members remain owned by the parent.
     *
     * @param array<string, array{file: string, traits: list<string>, declarations: array<string, int>, reads: array<string, true>, ...}> $types
     * @param array<string, true>                                                                                                         $seen
     *
     * @return array{declarations: array<string, array{line: int, file: string}>, reads: array<string, true>}
     */
    private function surface(string $key, array $types, array $seen = []): array
    {
        if (array_key_exists($key, $seen) || ! array_key_exists($key, $types)) {
            return ['declarations' => [], 'reads' => []];
        }

        $seen[$key] = true;
        $type = $types[$key];
        $reads = $type['reads'];
        $declarations = [];
        foreach ($type['declarations'] as $member => $line) {
            $declarations[$member] = ['line' => $line, 'file' => $type['file']];
        }

        foreach ($type['traits'] as $trait) {
            $composed = $this->surface($trait, $types, $seen);
            $declarations += $composed['declarations'];
            $reads += $composed['reads'];
        }

        return ['declarations' => $declarations, 'reads' => $reads];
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
