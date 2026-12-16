<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Representation;

use Cosmira\Soda\Analysis\ProjectFacts;

/**
 * Executes bounded scalar callable facts with a separate environment for every invocation.
 *
 * @phpstan-import-type Expression from RepresentationFacts
 * @phpstan-import-type Parameter from RepresentationFacts
 * @phpstan-import-type Routine from RepresentationFacts
 * @phpstan-import-type Declaration from RepresentationFacts
 * @phpstan-import-type Statement from RepresentationFacts
 * @phpstan-import-type Collected from RepresentationFacts
 *
 * @phpstan-type IndexedRoutine Routine&array{file: string, ...}
 * @phpstan-type Frame array{file: string, line: int, name: string, id: string, class: ?string, depth: int, ...}
 * @phpstan-type Site array{line: int, ...}
 * @phpstan-type Point array{file: string, line: int, callable: string, operation: string}
 * @phpstan-type Trace array{
 *   origin: string, representation: string, field: string, fields: array<string, string>,
 *   extraction: Point, path: list<Point>, processed: bool, concept: string, epoch: int
 * }
 * @phpstan-type Value array{type: string, descriptor: string, traces: list<Trace>, history: list<Point>, class?: string, exact?: bool, origin?: string, ...}
 * @phpstan-type Argument array{name: ?string, value: Value, unpack: bool, byRef: bool}
 * @phpstan-type Instance array{
 *   type: string, descriptor: string, traces: list<Trace>, history: list<Point>,
 *   class: string, origin: string, exact: bool, fields: array<string, Value>, ...
 * }
 *
 * @phpstan-import-type Report from ResearchEvidence
 * @phpstan-import-type Checkpoint from ResearchEvidence
 */
final class RepresentationFlow
{
    use RepresentationExpressions;

    /**
     * Suffix identifying constructor callables in their declaration identity.
     */
    private const CONSTRUCTOR_SUFFIX = '::__construct';

    /**
     * Indexed declarations, with source paths attached after file collection.
     *
     * @var array<string, Declaration&array{file: string, ambiguous?: bool, ...}>
     */
    private array $types = [];

    /**
     * Callable IR indexed separately from type declarations.
     *
     * @var array<string, IndexedRoutine>
     */
    private array $callables = [];

    /**
     * Research findings and coverage; none are quality violations.
     */
    private ResearchEvidence $evidence;

    /**
     * Number of expanded statements and expressions in this run.
     */
    private int $work = 0;

    /**
     * Invalidate evidence preceding an unresolved potentially mutating operation.
     */
    private int $epoch = 0;

    /**
     * Active declarations used to stop recursive expansion.
     *
     * @var array<string, true>
     */
    private array $stack = [];

    /**
     * Configure finite work and evidence limits without claiming optimal budgets.
     */
    public function __construct(
        /**
         * Maximum call depth.
         */
        private readonly int $maxDepth,
        /**
         * Maximum interpreted operations.
         */
        private readonly int $maxSteps,
        /**
         * Maximum retained round-trip witnesses.
         */
        private readonly int $maxCandidates,
    ) {}

    /**
     * Analyze deterministic declaration order and retain no source or AST.
     *
     * @return Report
     */
    public function analyze(ProjectFacts $project): array
    {
        $this->resetState();
        $this->evidence = new ResearchEvidence(['maxDepth' => $this->maxDepth, 'maxSteps' => $this->maxSteps, 'maxCandidates' => $this->maxCandidates]);
        $this->index($project);
        foreach ($this->callables as $callable) {
            if ($this->work >= $this->maxSteps) {
                $this->gap(self::STATUS_TRUNCATED, 'Global interpretation budget exhausted.', $this->point($callable), self::LIMIT_STEPS);
                break;
            }

            $this->evidence->count('roots');
            $env = [];
            foreach ($callable['parameters'] as $parameter) {
                $env[$parameter['name']] = $this->seed($parameter['type'], $callable['id'].':'.$parameter['name']);
            }

            if ($callable['class'] !== null && ! $callable['static']) {
                $env['this'] = str_ends_with($callable['id'], self::CONSTRUCTOR_SUFFIX)
                    ? $this->instance($callable['class'], $callable['id'])
                    : $this->seed($callable['class'], $callable['id'].':this');
            }

            $this->execute($callable, $env, 0);
        }

        $this->evidence->measure('operations', $this->work);

        return $this->evidence->result();
    }

    /**
     * Isolate declarations, origin identities and budgets when the interpreter is reused.
     */
    private function resetState(): void
    {
        $this->types = [];
        $this->callables = [];
        $this->work = 0;
        $this->epoch = 0;
        $this->serial = 0;
        $this->stack = [];
    }

    /**
     * Attach file identity to compact declarations and expose collection truncation.
     */
    private function index(ProjectFacts $project): void
    {
        foreach ($project->files as $file => $metrics) {
            if (array_key_exists('representationFlow', $metrics)) {
                $this->indexFile($file, $metrics['representationFlow']);
            }
        }

        foreach ($this->callables as $id => $callable) {
            $type = $this->types[$callable['class'] ?? ''] ?? [];
            if (($type['ambiguous'] ?? false) === true) {
                $this->quarantine($id, $callable['line'], 'Ambiguous duplicate type declaration.');
            }
        }

        ksort($this->types);
        ksort($this->callables);
        $this->evidence->measure('callables', count($this->callables));
    }

    /**
     * File-local identities need a source path before they can participate in a project trace.
     *
     * @param Collected $flow
     */
    private function indexFile(string $file, array $flow): void
    {
        foreach ($flow['types'] as $id => $type) {
            $this->indexType($id, $type, $file);
        }

        foreach ($flow['callables'] as $id => $callable) {
            if (isset($this->callables[$id])) {
                $this->quarantine($id, $callable['line'], 'Ambiguous duplicate declaration.');

                continue;
            }

            $this->callables[$id] = ['file' => $file] + $callable;
        }

        foreach ($flow['truncated'] as $row) {
            $this->quarantine($row['callable'], $row['line'], 'Collector facts were truncated.');

            $point = ['file' => $file, 'line' => $row['line'], 'callable' => $row['callable'], 'operation' => 'collection'];
            $this->gap(self::STATUS_TRUNCATED, $row['reason'], $point, 'collector');
        }
    }

    /**
     * Keep the first type identity and invalidate its proofs when another file redeclares it.
     *
     * @param Declaration $type
     */
    private function indexType(string $id, array $type, string $file): void
    {
        $existing = $this->types[$id] ?? null;
        if ($existing === null) {
            $this->types[$id] = ['file' => $file] + $type;

            return;
        }

        $existing['eligible'] = false;
        $existing['ambiguous'] = true;
        $this->types[$id] = $existing;
        $this->gap(self::TYPE_UNKNOWN, 'Ambiguous duplicate type declaration.',
            ['file' => $file, 'line' => 1, 'callable' => $type['name'], 'operation' => 'declaration']);
    }

    /**
     * Replace an ambiguous or truncated declaration body with an explicit analysis barrier.
     */
    private function quarantine(string $id, int $line, string $reason): void
    {
        $callable = $this->callables[$id] ?? null;
        if ($callable === null) {
            return;
        }

        $callable['statements'] = [['op' => 'barrier', 'line' => $line, 'reason' => $reason]];
        $this->callables[$id] = $callable;
    }

    /**
     * Evaluate one invocation with isolated argument bindings and sequential local versions.
     *
     * @param IndexedRoutine       $callable
     * @param array<string, Value> $env
     *
     * @return Value
     */
    private function execute(array $callable, array $env, int $depth): array
    {
        $frame = ['depth' => $depth] + $callable;
        if ($depth > $this->maxDepth || isset($this->stack[$callable['id']])) {
            return $this->unknown('Call expansion is truncated or recursive.', $this->point($frame), 'maxDepth');
        }

        if ($callable['byRef'] || array_filter($callable['parameters'], static fn (array $p): bool => $p['byRef']) !== []) {
            return $this->unknown('By-reference callable binding is unsupported.', $this->point($frame));
        }

        $checkpoint = $this->evidence->checkpoint();
        $this->stack[$callable['id']] = true;
        $value = $this->evaluateBody($callable['statements'], $env, $frame);

        unset($this->stack[$callable['id']]);

        return $this->completeFrame($callable, $env, $value, $checkpoint);
    }

    /**
     * Commit only complete native return contracts and known constructor initialization.
     *
     * @param IndexedRoutine       $callable
     * @param array<string, Value> $env
     * @param Checkpoint           $checkpoint
     * @param Value                $value
     *
     * @return Value
     */
    private function completeFrame(array $callable, array $env, array $value, array $checkpoint): array
    {
        $known = $value['type'] !== self::TYPE_UNKNOWN;
        if (! $known || ! $this->checkReturnContract($callable, $value)) {
            $rejected = $known ? $this->unknown('Returned representation does not satisfy a proven return contract.', $this->point($callable)) : $value;
            $this->evidence->rollback($checkpoint);

            return $rejected;
        }

        if (str_ends_with($callable['id'], self::CONSTRUCTOR_SUFFIX)) {
            return $env['this'] ?? $value;
        }

        return $value;
    }

    /**
     * Match declared result types conservatively while allowing known void and constructor bodies.
     *
     * @param IndexedRoutine $callable
     * @param Value          $value
     */
    private function checkReturnContract(array $callable, array $value): bool
    {
        if (str_ends_with($callable['id'], self::CONSTRUCTOR_SUFFIX)) {
            return true;
        }

        if ($callable['returnType'] === 'void') {
            return $value['type'] === self::TYPE_NULL;
        }

        return $this->isCompatibleType($callable['returnType'], $value);
    }

    /**
     * Interpret statements in order and stop the frame when any operation is unresolved.
     *
     * @param Frame                $frame
     * @param array<string, Value> $env
     * @param list<Statement>      $statements
     *
     * @return Value
     */
    private function evaluateBody(array $statements, array &$env, array $frame): array
    {
        foreach ($statements as $statement) {
            if (! $this->checkStep($frame, $statement)) {
                return $this->unknown('Interpretation budget exhausted.', $this->point($frame, $statement), self::LIMIT_STEPS);
            }

            $terminal = $this->statementResult($statement, $env, $frame);
            if ($terminal !== null) {
                return $terminal;
            }
        }

        return $this->value(self::TYPE_NULL);
    }

    /**
     * Execute one statement protocol; a value terminates the frame and null continues it.
     *
     * @param Frame                $frame
     * @param array<string, Value> $env
     * @param Statement            $statement
     *
     * @return Value|null
     */
    private function statementResult(array $statement, array &$env, array $frame): ?array
    {
        if ($statement['op'] === 'barrier') {
            return $this->unknown($statement['reason'], $this->point($frame, $statement));
        }

        $value = $statement['value'] === null ? $this->value(self::TYPE_NULL) : $this->expression($statement['value'], $env, $frame);
        $returned = $statement['op'] === 'return';
        if ($value['type'] === self::TYPE_UNKNOWN || $returned) {
            return $returned ? $this->visit($value, $this->point($frame, $statement, 'return')) : $value;
        }

        if ($statement['op'] === 'assign' && ! $this->checkAssign($statement['target'], $value, $env, $frame)) {
            return $this->unknown('Assignment target or property contract is unresolved.', $this->point($frame, $statement));
        }

        return null;
    }

    /**
     * Support local rebinding and constructor initialization without heap alias claims.
     *
     * @param Frame                $frame
     * @param array<string, Value> $env
     * @param Value                $value
     * @param Expression           $target
     */
    private function checkAssign(array $target, array $value, array &$env, array $frame): bool
    {
        if ($target['op'] === 'variable') {
            $env[$target['name']] = $value;

            return true;
        }

        $initializing = str_ends_with($frame['id'], self::CONSTRUCTOR_SUFFIX);
        $receiver = $target['receiver'] ?? [];
        $ownField = $target['op'] === 'property' && $receiver['op'] === 'variable' && $receiver['name'] === 'this';
        $object = $env['this'] ?? [];
        if (! $initializing || ! $ownField || ! isset($object['fields'])) {
            return false;
        }

        $fields = $object['fields'];
        $name = $target['name'];
        $type = $this->types[$frame['class'] ?? ''] ?? null;
        if ($type === null || ! $this->canWriteField($type, $name, $value, $fields)) {
            return false;
        }

        $fields[$name] = $value;
        $object['fields'] = $fields;
        $env['this'] = $object;

        return true;
    }

    /**
     * Promotion counts as the first write to a readonly property.
     *
     * @param Declaration          $type
     * @param Value                $value
     * @param array<string, Value> $fields
     */
    private function canWriteField(array $type, string $name, array $value, array $fields): bool
    {
        $properties = $type['properties'];

        if (! array_key_exists($name, $properties) || ! $this->isCompatibleType($properties[$name], $value)) {
            return false;
        }

        return ! array_key_exists($name, $fields)
            || (! $type['readonly'] && ! in_array($name, $type['readonlyProperties'], true));
    }

    /**
     * Bind positional and named arguments for exactly one resolved invocation.
     *
     * @param IndexedRoutine $callable
     * @param Frame          $frame
     * @param Site           $site
     * @param Value|null     $receiver
     * @param list<Argument> $args
     *
     * @return Value
     */
    private function invoke(array $callable, array $args, ?array $receiver, array $frame, array $site): array
    {
        if (! $this->checkVisibility($callable, $frame)) {
            return $this->unknown('Method visibility is not accessible from the calling declaration.', $this->point($frame, $site));
        }

        $env = $this->invocationBindings($callable['parameters'], $args, $frame, $site);
        if ($env === null) {
            return $this->value(self::TYPE_UNKNOWN);
        }

        if (! $this->checkParameterValues($callable['parameters'], $env)) {
            return $this->unknown('Argument representation does not satisfy a proven parameter contract.', $this->point($frame, $site));
        }

        if ($receiver !== null && ! $callable['static']) {
            $env['this'] = $receiver;
        }

        $this->evidence->count('resolved_calls');

        return $this->visit($this->execute($callable, $env, $frame['depth'] + 1), $this->point($frame, $site, 'call '.$callable['name']));
    }

    /**
     * Allow public calls and same-class access without inferring inheritance visibility.
     *
     * @param IndexedRoutine $callable
     * @param Frame          $frame
     */
    private function checkVisibility(array $callable, array $frame): bool
    {
        return $callable['visibility'] === 'public' || $callable['class'] === null || $callable['class'] === $frame['class'];
    }

    /**
     * Resolve an invocation environment from positional, named and default argument contracts.
     *
     * @param Frame           $frame
     * @param Site            $site
     * @param list<Parameter> $parameters
     * @param list<Argument>  $args
     *
     * @return array<string, Value>|null
     */
    private function invocationBindings(array $parameters, array $args, array $frame, array $site): ?array
    {
        $env = [];
        $position = 0;
        foreach ($args as $argument) {
            if ($argument['unpack']) {
                $this->unknown('Argument unpacking is unsupported.', $this->point($frame, $site));

                return null;
            }

            $parameter = $this->parameter($parameters, $argument['name'], $position);
            if ($parameter === null || isset($env[$parameter['name']])) {
                $this->unknown('Argument binding is unknown or ambiguous.', $this->point($frame, $site));

                return null;
            }

            $env[$parameter['name']] = $argument['value'];
            $position++;
        }

        foreach ($parameters as $parameter) {
            if (array_key_exists($parameter['name'], $env)) {
                continue;
            }

            if ($parameter['default'] === null) {
                $this->unknown('A required argument is missing.', $this->point($frame, $site));

                return null;
            }

            $env[$parameter['name']] = $this->expression($parameter['default'], $env, $frame);
        }

        return $env;
    }

    /**
     * Reject impossible typed calls and unsupported type relations before interpreting their bodies.
     *
     * @param list<Parameter>      $parameters
     * @param array<string, Value> $env
     */
    private function checkParameterValues(array $parameters, array $env): bool
    {
        foreach ($parameters as $parameter) {
            if (! $this->isCompatibleType($parameter['type'], $env[$parameter['name']])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Match strict native types or exact declared classes; mixed inputs retain unknown domain meaning.
     *
     * @param Value $value
     */
    private function isCompatibleType(?string $type, array $value): bool
    {
        if ($type === null || $type === 'mixed') {
            return true;
        }

        $members = explode('|', str_replace('?', 'null|', $type));
        if ($value['type'] !== self::TYPE_OBJECT) {
            return $value['type'] !== self::TYPE_UNKNOWN && in_array($value['type'], $members, true);
        }

        $class = $value['class'] ?? null;
        $declaration = $this->types[$class ?? ''] ?? null;

        return $declaration !== null && $declaration['eligible'] && ($value['exact'] ?? false) && in_array($class, $members, true);
    }

    /**
     * Locate an argument by declared name or positional slot.
     *
     * @param list<Parameter> $parameters
     *
     * @return Parameter|null
     */
    private function parameter(array $parameters, ?string $name, int $position): ?array
    {
        if ($name === null) {
            return $parameters[$position] ?? null;
        }

        foreach ($parameters as $parameter) {
            if ($parameter['name'] === $name) {
                return $parameter;
            }
        }

        return null;
    }

    /**
     * Compare jointly correlated reconstruction slots before retaining a structural witness.
     *
     * @param Frame    $frame
     * @param Site     $site
     * @param Instance $object
     *
     * @return Instance
     */
    private function reconstructed(array $object, array $frame, array $site, string $name): array
    {
        $traces = $this->reconstructionTraces($object);
        foreach ($traces as $trace) {
            $point = $this->point($frame, $site, 'reconstruct '.$object['class']);
            if ($trace['concept'] === 'changed') {
                $key = $point['file'].':'.$point['line'].':'.$trace['origin'];
                $this->evidence->exclude($key, [...$trace['path'], $point]);

                continue;
            }

            if (! $trace['processed']) {
                continue;
            }

            if ($trace['epoch'] !== $this->epoch || ! $this->checkCompatible($object, $trace)) {
                $this->gap(self::TYPE_UNKNOWN, 'Reconstruction slots, elements or effects cannot be jointly matched.', $point, null, $trace['path']);

                continue;
            }

            $this->candidate($trace, $point, $name);
        }

        return $object;
    }

    /**
     * A concept change excludes the origin even when a later field passes through unchanged.
     *
     * @param Instance $object
     *
     * @return array<string, Trace>
     */
    private function reconstructionTraces(array $object): array
    {
        $traces = [];
        foreach ($object['fields'] as $value) {
            foreach ($value['traces'] as $trace) {
                if ($trace['representation'] !== $object['class']) {
                    continue;
                }

                $origin = $trace['origin'];
                $previous = $traces[$origin] ?? null;
                if ($previous === null || $trace['concept'] === 'changed' || (! $previous['processed'] && $trace['processed'])) {
                    $traces[$origin] = $trace;
                }
            }
        }

        return $traces;
    }

    /**
     * Require field identity, original instance correlation and known native representations.
     *
     * @param Instance $object
     * @param Trace    $trace
     */
    private function checkCompatible(array $object, array $trace): bool
    {
        foreach ($trace['fields'] as $field => $descriptor) {
            $fields = $object['fields'];
            $value = $fields[$field] ?? $this->value(self::TYPE_UNKNOWN);
            if ($descriptor === self::TYPE_UNKNOWN || $this->descriptor($value) !== $descriptor) {
                return false;
            }

            $correlated = false;
            foreach ($value['traces'] as $slot) {
                if ($slot['origin'] === $trace['origin'] && $slot['field'] === $field && $slot['epoch'] === $this->epoch) {
                    $correlated = true;
                }
            }

            if (! $correlated) {
                return false;
            }
        }

        return true;
    }

    /**
     * Deduplicate declaration transitions while retaining a complete canonical path.
     *
     * @param Trace $trace
     * @param Point $point
     */
    private function candidate(array $trace, array $point, string $name): void
    {
        $extraction = $trace['extraction'];
        $key = $trace['representation'].':'.$extraction['file'].':'.$extraction['line'].':'.$extraction['callable'].':'.$point['file'].':'.$point['line'].':'.$point['callable'];
        $candidate = [
            'status'               => 'structural', 'representation' => $name, 'data_dependency' => 'confirmed',
            'concept_preservation' => self::TYPE_UNKNOWN, 'compatibility' => 'confirmed', 'effects' => 'known',
            'path'                 => [...$trace['path'], $point], 'extraction' => $extraction, 'reconstruction' => $point,
            'message'              => 'Extraction and reconstruction of '.$name.' are connected through processing contracts. Meaning and boundary purpose remain unknown; inspect the operations before considering representation changes.',
        ];
        $this->evidence->candidate($key, $candidate);
    }

    /**
     * Count every interpreted operation and disclose global exhaustion.
     *
     * @param Frame $frame
     * @param Site  $site
     */
    private function checkStep(array $frame, array $site): bool
    {
        if ($this->work >= $this->maxSteps) {
            $this->gap(self::STATUS_TRUNCATED, 'Global interpretation budget exhausted.', $this->point($frame, $site), self::LIMIT_STEPS);

            return false;
        }

        $this->work++;

        return true;
    }

    /**
     * Make unresolved operations visible and invalidate all possibly affected evidence.
     *
     * @param Point $point
     *
     * @return Value
     */
    private function unknown(string $reason, array $point, ?string $limit = null): array
    {
        $this->epoch++;
        $this->gap($limit === null ? self::TYPE_UNKNOWN : self::STATUS_TRUNCATED, $reason, $point, $limit);

        return $this->value(self::TYPE_UNKNOWN);
    }

    /**
     * Record bounded, deduplicated gaps including exhaustion before any witness exists.
     *
     * @param Point       $point
     * @param list<Point> $path
     */
    private function gap(string $status, string $reason, array $point, ?string $limit = null, array $path = []): void
    {
        $this->evidence->gap($status, $reason, $point, $limit, $path);
    }

    /**
     * Associate every evidence step with its declaration and expression position.
     *
     * @param array{file: string, line: int, name: string, ...} $frame
     * @param Site|array{}                                      $site
     *
     * @return Point
     */
    private function point(array $frame, array $site = [], string $operation = 'processing'): array
    {
        return ['file' => $frame['file'], 'line' => $site['line'] ?? $frame['line'],
            'callable' => $frame['name'], 'operation' => $operation];
    }
}
