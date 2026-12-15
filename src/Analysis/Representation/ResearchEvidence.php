<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Representation;

/**
 * Owns canonical research witnesses, bounded gaps and the denominators of a run.
 *
 * @phpstan-import-type Point from RepresentationFlow
 *
 * @phpstan-type Limits array{maxDepth: int, maxSteps: int, maxCandidates: int}
 * @phpstan-type Candidate array{
 *   status: string, representation: string, data_dependency: string, concept_preservation: string,
 *   compatibility: string, effects: string, path: list<Point>, extraction: Point, reconstruction: Point, message: string
 * }
 * @phpstan-type Exclusion array{status: string, path: list<Point>, reason: string}
 * @phpstan-type Gap array{file: string, line: int, callable: string, operation: string, status: string, reason: string, limit: ?string, path: list<Point>}
 * @phpstan-type Checkpoint array{candidates: array<string, Candidate>, excluded: array<string, Exclusion>, raw_signals: int}
 * @phpstan-type Coverage array{
 *   callables: int, roots: int, operations: int, resolved_calls: int, raw_signals: int, retained_signals: int,
 *   incomplete: bool, truncated: bool, limitations: list<string>
 * }
 * @phpstan-type Report array{
 *   candidates: list<Candidate>, partial: list<Gap>, excluded: list<Exclusion>,
 *   coverage: Coverage, limits: Limits, profiles: list<string>
 * }
 */
final class ResearchEvidence
{
    /**
     * Gap status marking an exhausted budget instead of an unresolved operation.
     */
    private const STATUS_TRUNCATED = 'truncated';

    /**
     * Confirmed structural paths keyed by their extraction and reconstruction declarations.
     *
     * @var array<string, Candidate>
     */
    private array $candidates = [];

    /**
     * Explicit uncertainty and truncation keyed by cause and source position.
     *
     * @var array<string, Gap>
     */
    private array $partial = [];

    /**
     * Paths excluded because a known operation changes the concept.
     *
     * @var array<string, Exclusion>
     */
    private array $excluded = [];

    /**
     * Coverage measures without pretending absent findings prove application consistency.
     *
     * @var Coverage
     */
    private array $coverage = [
        'callables'   => 0, 'roots' => 0, 'operations' => 0, 'resolved_calls' => 0,
        'raw_signals' => 0, 'retained_signals' => 0, 'incomplete' => false, 'truncated' => false,
        'limitations' => ['straight-line bodies', 'exact dispatch', 'native scalar slots',
            'unqualified namespaced core calls need proven global resolution',
            'generic contracts and architectural purpose require review'],
    ];

    /**
     * Capture the effective settings so every research result declares its budgets.
     *
     * @param Limits $limits
     */
    public function __construct(
        /**
         * Effective depth, work and witness caps of the interpreter.
         */
        private readonly array $limits,
    ) {}

    /**
     * Capture bounded witness state while an invocation establishes its complete contract.
     *
     * @return Checkpoint
     */
    public function checkpoint(): array
    {
        return ['candidates' => $this->candidates, 'excluded' => $this->excluded,
            'raw_signals'    => $this->coverage['raw_signals']];
    }

    /**
     * Discard provisional witnesses from an unresolved frame while retaining its explicit gaps.
     *
     * @param Checkpoint $checkpoint
     */
    public function rollback(array $checkpoint): void
    {
        $this->candidates = $checkpoint['candidates'];
        $this->excluded = $checkpoint['excluded'];
        $this->coverage['raw_signals'] = $checkpoint['raw_signals'];
    }

    /**
     * Publish a measured count after collection or interpretation.
     *
     * @param 'operations'|'callables' $name
     */
    public function measure(string $name, int $value): void
    {
        $this->coverage[$name] = $value;
    }

    /**
     * Count an observed root, call or pre-deduplication witness.
     *
     * @param 'roots'|'resolved_calls'|'raw_signals' $name
     */
    public function count(string $name): void
    {
        $this->coverage[$name]++;
    }

    /**
     * Keep one canonical witness while disclosing omissions caused by the retention cap.
     *
     * @param Candidate $candidate
     */
    public function candidate(string $key, array $candidate): void
    {
        $this->count('raw_signals');
        if (array_key_exists($key, $this->candidates)) {
            return;
        }

        if (count($this->candidates) >= $this->limits['maxCandidates']) {
            $this->gap(self::STATUS_TRUNCATED, 'Retained witness budget exhausted.', $candidate['reconstruction'], 'maxCandidates', $candidate['path']);

            return;
        }

        $this->candidates[$key] = $candidate;
    }

    /**
     * Record concept-changing paths separately from consistency review candidates.
     *
     * @param list<Point> $path
     */
    public function exclude(string $key, array $path): void
    {
        if (array_key_exists($key, $this->excluded)) {
            return;
        }

        if (count($this->excluded) >= $this->limits['maxCandidates']) {
            $last = end($path);
            $point = $last === false ? ['file' => '', 'line' => 1, 'callable' => '', 'operation' => 'excluded'] : $last;
            $this->gap(self::STATUS_TRUNCATED, 'Excluded witness budget exhausted.', $point, 'maxCandidates');

            return;
        }

        $this->excluded[$key] = ['status' => 'changed_concept', 'path' => $path,
            'reason'                      => 'A core operation produces a different concept.'];
    }

    /**
     * Preserve explicit gaps, including global exhaustion before a witness exists.
     *
     * @param Point       $point
     * @param list<Point> $path
     */
    public function gap(string $status, string $reason, array $point, ?string $limit = null, array $path = []): void
    {
        $this->coverage['incomplete'] = true;
        if ($status === self::STATUS_TRUNCATED) {
            $this->coverage['truncated'] = true;
        }

        $key = $status.':'.$reason.':'.$point['file'].':'.$point['line'];
        if (array_key_exists($key, $this->partial)) {
            return;
        }

        if (count($this->partial) >= $this->limits['maxSteps']) {
            $this->coverage['truncated'] = true;

            return;
        }

        $this->partial[$key] = [...$point, 'status' => $status, 'reason' => $reason, 'limit' => $limit, 'path' => $path];
    }

    /**
     * Serialize only arrays and scalars, with exact profile and budget metadata.
     *
     * @return Report
     */
    public function result(): array
    {
        $this->coverage['retained_signals'] = count($this->candidates);

        return ['candidates' => array_values($this->candidates), 'partial' => array_values($this->partial),
            'excluded'       => array_values($this->excluded), 'coverage' => $this->coverage, 'limits' => $this->limits,
            'profiles'       => ['php-core-v1:trim,ltrim,rtrim,str_replace,strtolower,strtoupper',
                'php-core-v1:strlen,md5,sha1,hash', 'php-core-v1:array_reverse,array_values,array_filter']];
    }
}
