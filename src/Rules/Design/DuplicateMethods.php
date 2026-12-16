<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Design;

use Cosmira\Soda\Analysis\Design\DesignEvidence;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Support\FnmatchPathExclusion;
use InvalidArgumentException;

/**
 * Find copied decision logic even when methods and local variables were renamed.
 *
 * @phpstan-type Copy array{file: string, name: string, key: string, names: list<string>, size: int, usesOwner: bool, class: string, method: string, line: int}
 * @phpstan-type Group array{copies: non-empty-list<Copy>, score: int}
 */
#[Rule(
    label: 'Duplicate methods:',
    advice: 'Check whether these implementations should change together before sharing their logic.',
)]
final class DuplicateMethods extends Check
{
    /**
     * Filter declarations before counting occurrences and compare every pair in a group.
     *
     * @param list<string> $ignore Class or Class::method masks, matched case-insensitively.
     */
    public function __construct(
        /**
         * Minimum percentage of matching syntax nodes.
         */
        private readonly int $similarity = 90,
        /**
         * Minimum syntax nodes per method.
         */
        private readonly int $minNodes = 15,
        /**
         * Minimum declarations including the first occurrence.
         */
        private readonly int $minOccurrences = 2,
        /**
         * Class and qualified method patterns omitted from the index.
         */
        private readonly array $ignore = [],
    ) {
        throw_if($similarity < 1 || $similarity > 100, InvalidArgumentException::class, 'similarity must be between 1 and 100.');
        throw_if($minNodes < 1 || $minOccurrences < 2, InvalidArgumentException::class, 'minNodes must be positive and minOccurrences at least 2.');
        foreach ($ignore as $mask) {
            throw_if(! is_string($mask) || trim($mask) === '' || ! FnmatchPathExclusion::isValidOperand($mask), InvalidArgumentException::class, 'Invalid class or method mask in ignore.');
        }
    }

    /**
     * Identify the optional project check in reports.
     */
    public function id(): string
    {
        return 'duplicate_methods';
    }

    /**
     * Request fingerprints only when this check runs.
     */
    public function requiredAnalyses(): array
    {
        return ['methodFingerprints'];
    }

    /**
     * Report one warning for each group that survives the configured exclusions.
     */
    public function checkProject(ProjectFacts $project): iterable
    {
        foreach ($this->candidates($project) as $bucket) {
            if (count($bucket) < $this->minOccurrences) {
                continue;
            }

            foreach ($this->groups($bucket) as $group) {
                $copies = $group['copies'];
                $copy = $copies[$this->minOccurrences - 1] ?? null;
                if ($copy === null) {
                    continue;
                }

                yield new Violation(
                    rule: $this->id(), file: $copy['file'], value: count($copies) - 1, threshold: $this->minOccurrences - 2,
                    method: $copy['method'], class: $copy['class'], line: $copy['line'],
                    message: $this->description($copies, $group['score']),
                );
            }
        }
    }

    /**
     * Show each variation against the first declaration without printing source code.
     *
     * @param non-empty-list<Copy> $copies
     */
    private function description(array $copies, int $score): string
    {
        $first = $copies[0];
        $original = $first['names'];
        $changes = [];
        foreach ($copies as $copy) {
            foreach (array_diff_assoc($copy['names'], $original) as $index => $name) {
                $changes[] = $original[$index].' → '.$name;
            }
        }

        $details = $changes === [] ? '' : ' Differences: '.implode(', ', array_unique($changes)).'.';

        return sprintf('Minimum pairwise similarity: %d%%.%s %s %s', $score, $details, $this->advice($copies), DesignEvidence::locations($copies));
    }

    /**
     * A shared implementation needs a shared reason to change.
     *
     * @param non-empty-list<Copy> $copies
     */
    private function advice(array $copies): string
    {
        if (count(array_unique(array_column($copies, 'class'))) === 1) {
            return 'If these decisions change together, keep them in one private method here.';
        }

        if (in_array(true, array_column($copies, 'usesOwner'), true)) {
            return 'Compare the owner contracts before choosing a trait.';
        }

        return 'Check which results each caller uses and which effects matter.';
    }

    /**
     * Partition by control flow before comparing replaceable names.
     *
     * @return array<string, non-empty-list<Copy>>
     */
    private function candidates(ProjectFacts $project): array
    {
        $buckets = [];
        foreach ($project->files as $file => $metrics) {
            foreach ($metrics['methodFingerprints'] ?? [] as $row) {
                $name = $row['class'].'::'.$row['method'];
                if ($row['size'] < $this->minNodes || $this->isIgnored($row['class'], $name)) {
                    continue;
                }

                $buckets[$row['key']][] = [...$row, 'file' => $file, 'name' => $name];
            }
        }

        return $buckets;
    }

    /**
     * Namespace separators are literal even when a mask includes wildcards.
     */
    private function isIgnored(string $class, string $method): bool
    {
        foreach ($this->ignore as $mask) {
            $name = str_contains($mask, '::') ? $method : $class;
            throw_unless(FnmatchPathExclusion::isValidOperand($name), InvalidArgumentException::class, 'Invalid class or method name for glob matching.');
            if (fnmatch(strtolower(ltrim($mask, '\\')), strtolower($name), FNM_NOESCAPE)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fill the first group in scan order, then retry rejected methods together.
     * Identical name lists have the same score against every member of this bucket.
     *
     * @param non-empty-list<Copy> $bucket
     *
     * @return iterable<Group>
     */
    private function groups(array $bucket): iterable
    {
        $pending = $bucket;
        while ($pending !== []) {
            $first = array_shift($pending);
            $copies = [$first];
            $variants = [serialize($first['names']) => $first];
            $score = 100;
            $rejected = [];
            foreach ($pending as $candidate) {
                $key = serialize($candidate['names']);
                $minimum = array_key_exists($key, $variants)
                    ? $score
                    : min(array_map(fn (array $member): int => $this->pairScore($candidate, $member), $variants));
                if ($minimum < $this->similarity) {
                    $rejected[] = $candidate;

                    continue;
                }

                $score = min($score, $minimum);
                $variants[$key] = $candidate;
                $copies[] = $candidate;
            }

            yield ['copies' => $copies, 'score' => $score];
            $pending = $rejected;
        }
    }

    /**
     * Repeated names must occupy the same positions. A shared name cannot switch roles.
     *
     * @param Copy $candidate
     * @param Copy $member
     */
    private function pairScore(array $candidate, array $member): int
    {
        $left = $candidate['names'];
        $right = $member['names'];

        $leftPositions = array_flip($left);
        $rightPositions = array_flip($right);
        $changes = 0;
        foreach ($left as $index => $name) {
            $other = $right[$index];
            if ($leftPositions[$name] !== $rightPositions[$other]) {
                return 0;
            }

            if ($name === $other) {
                continue;
            }

            if (array_key_exists($name, $rightPositions) || array_key_exists($other, $leftPositions)) {
                return 0;
            }

            $changes++;
        }

        return intdiv(100 * ($candidate['size'] - $changes), $candidate['size']);
    }
}
