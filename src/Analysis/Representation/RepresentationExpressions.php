<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Representation;

/**
 * Expression transfer rules belonging to the bounded representation interpreter.
 *
 * @phpstan-import-type IndexedRoutine from RepresentationFlow
 * @phpstan-import-type Declaration from RepresentationFacts
 * @phpstan-import-type Site from RepresentationFlow
 * @phpstan-import-type Frame from RepresentationFlow
 * @phpstan-import-type CallSite from RepresentationFacts
 * @phpstan-import-type Operand from RepresentationFacts
 * @phpstan-import-type Item from RepresentationFacts
 * @phpstan-import-type Input from RepresentationFacts
 * @phpstan-import-type Expression from RepresentationFacts
 * @phpstan-import-type Point from RepresentationFlow
 * @phpstan-import-type Value from RepresentationFlow
 * @phpstan-import-type Instance from RepresentationFlow
 * @phpstan-import-type Argument from RepresentationFlow
 *
 * @phpstan-type Profile array{kind: string, min: int, names: list<string>, source: string}
 */
trait RepresentationExpressions
{
    /**
     * Processing alone does not establish a change of concept.
     */
    private const PROCESSED = 'processed';

    /**
     * Native type name of an unresolved value contract.
     */
    private const TYPE_UNKNOWN = 'unknown';

    /**
     * Native type name of a text value.
     */
    private const TYPE_STRING = 'string';

    /**
     * Native type name of an integer value.
     */
    private const TYPE_INT = 'int';

    /**
     * Native type name of a floating point value.
     */
    private const TYPE_FLOAT = 'float';

    /**
     * Native type name of a boolean value.
     */
    private const TYPE_BOOL = 'bool';

    /**
     * Native type name of a native container value.
     */
    private const TYPE_ARRAY = 'array';

    /**
     * Native type name of an object value with declared fields.
     */
    private const TYPE_OBJECT = 'object';

    /**
     * Native type name of an absent value.
     */
    private const TYPE_NULL = 'null';

    /**
     * Budget name of the interpreted operation work limit.
     */
    private const LIMIT_STEPS = 'maxSteps';

    /**
     * Research gap status marking an exhausted budget.
     */
    private const STATUS_TRUNCATED = 'truncated';

    /**
     * Core profile kind of a container reindexing.
     */
    private const PROFILE_VALUES = 'values';

    /**
     * Distinguish objects and invocations even when declarations and types coincide.
     */
    private int $serial = 0;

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
     * Expressions and statements consume the same operation budget.
     */
    private readonly int $maxSteps;

    /**
     * A call resumes statement execution in a fresh frame.
     *
     * @param IndexedRoutine $callable
     * @param list<Argument> $args
     * @param Value|null     $receiver
     * @param Frame          $frame
     * @param Site           $site
     *
     * @return Value
     */
    abstract private function invoke(array $callable, array $args, ?array $receiver, array $frame, array $site): array;

    /**
     * Only the enclosing flow can correlate construction with an earlier extraction.
     *
     * @param Instance $object
     * @param Frame    $frame
     * @param Site     $site
     *
     * @return Instance
     */
    abstract private function reconstructed(array $object, array $frame, array $site, string $name): array;

    /**
     * Evaluate one scalar IR expression without executing application code.
     *
     * @param Expression           $node
     * @param Frame                $frame
     * @param array<string, Value> $env
     *
     * @return Value
     */
    private function expression(array $node, array &$env, array $frame): array
    {
        if (! $this->trySpend()) {
            return $this->unknown('Expression work budget exhausted.', $this->point($frame, $node), self::LIMIT_STEPS);
        }

        $named = false;
        foreach ($node['args'] ?? [] as $argument) {
            if ($named && $argument['name'] === null) {
                return $this->unknown('Positional argument after a named argument.', $this->point($frame, $node));
            }

            $named = $argument['name'] !== null;
        }

        return $this->evaluateExpression($node, $env, $frame);
    }

    /**
     * Dispatch the collected expression protocol after its work budget is charged.
     *
     * @param Expression           $node
     * @param Frame                $frame
     * @param array<string, Value> $env
     *
     * @return Value
     */
    private function evaluateExpression(array $node, array &$env, array $frame): array
    {
        return match ($node['op']) {
            'variable'       => $this->binding($node, $env, $frame),
            'literal'        => $this->value($node['type']),
            'property'       => $this->property($node, $env, $frame),
            'call'           => $this->call($node, $env, $frame),
            'new'            => $this->construct($node, $env, $frame),
            'binary'         => $this->binary($node, $env, $frame),
            'cast'           => $this->cast($node, $env, $frame),
            self::TYPE_ARRAY => $this->arrayValue($node, $env, $frame),
            default          => $this->unsupportedExpression($node, $frame),
        };
    }

    /**
     * Keep the collector reason and source point for unsupported expression protocols.
     *
     * @param array{line: int, reason: string, ...} $node
     * @param Frame                                 $frame
     *
     * @return Value
     */
    private function unsupportedExpression(array $node, array $frame): array
    {
        return $this->unknown($node['reason'], $this->point($frame, $node));
    }

    /**
     * Resolve one local binding while retaining an explicit unresolved origin.
     *
     * @param array{line: int, name: string, ...} $node
     * @param Frame                               $frame
     * @param array<string, Value>                $env
     *
     * @return Value
     */
    private function binding(array $node, array $env, array $frame): array
    {
        return $env[$node['name']] ?? $this->unknown('Local binding is unknown.', $this->point($frame, $node));
    }

    /**
     * Fresh objects have no initialized fields until promotion or constructor writes.
     *
     * @return Instance
     */
    private function instance(string $class, string $origin): array
    {
        return [
            'class' => $class, 'origin' => $origin.':'.++$this->serial, 'exact' => true, 'fields' => [],
        ] + $this->value(self::TYPE_OBJECT);
    }

    /**
     * Seed an entry contract with independent origins and known native field types.
     *
     * @return Value
     */
    private function seed(?string $type, string $origin, int $depth = 0): array
    {
        $types = $this->types;
        $declaration = $types[$type ?? ''] ?? null;
        if (! $this->trySpend()) {
            $location = $declaration['file'] ?? '';
            $this->gap(self::STATUS_TRUNCATED, 'Entry state budget exhausted.', ['file' => $location, 'line' => 1, 'callable' => $origin, 'operation' => 'entry state'], self::LIMIT_STEPS);

            return $this->value(self::TYPE_UNKNOWN);
        }

        if ($type === null || $depth > 4) {
            return $this->value(self::TYPE_UNKNOWN);
        }

        if ($declaration === null) {
            return $this->value(in_array($type, [self::TYPE_STRING, self::TYPE_INT, self::TYPE_FLOAT, self::TYPE_BOOL, self::TYPE_ARRAY, self::TYPE_NULL], true) ? $type : self::TYPE_UNKNOWN);
        }

        $object = $this->instance($type, $origin);
        $object['exact'] = $declaration['final'];
        $fields = [];
        $properties = $declaration['eligible'] ? $declaration['properties'] : [];
        foreach ($properties as $name => $fieldType) {
            $fields[$name] = $this->seed($fieldType, $object['origin'].':'.$name, $depth + 1);
        }

        $object['fields'] = $fields;

        return $object;
    }

    /**
     * Create an abstract native value with bounded evidence containers.
     *
     * @return Value
     */
    private function value(string $type): array
    {
        return ['type' => $type, 'traces' => [], 'history' => [], 'descriptor' => $type === self::TYPE_ARRAY ? self::TYPE_UNKNOWN : $type];
    }

    /**
     * Only instance() builds object values. An open entry type can still have subclasses.
     *
     * @param Value $value
     *
     * @phpstan-assert-if-true Instance $value
     */
    private function isExactInstance(array $value): bool
    {
        return $value['type'] === self::TYPE_OBJECT && ($value['exact'] ?? false);
    }

    /**
     * Obtain the representation descriptor without equating unknown element contracts.
     *
     * @param Value $value
     */
    private function descriptor(array $value): string
    {
        if ($value['type'] === self::TYPE_OBJECT) {
            return $this->isExactInstance($value) ? 'object:'.$value['class'] : self::TYPE_UNKNOWN;
        }

        if ($value['type'] === self::TYPE_ARRAY && $value['descriptor'] !== self::TYPE_UNKNOWN) {
            return hash('sha256', $value['descriptor']);
        }

        return $value['descriptor'];
    }

    /**
     * Attach a proven field extraction while retaining earlier nested representation paths.
     *
     * @param array{line: int, name: string, receiver: Operand, ...} $node
     * @param Frame                                                  $frame
     * @param array<string, Value>                                   $env
     *
     * @return Value
     */
    private function property(array $node, array &$env, array $frame): array
    {
        $receiver = $this->expression($node['receiver'], $env, $frame);
        $type = $this->types[$receiver['class'] ?? ''] ?? null;
        if ($type === null || ! $type['eligible'] || ! $this->isExactInstance($receiver)) {
            return $this->unknown('Property receiver, hooks or field storage are unresolved.', $this->point($frame, $node));
        }

        if ($receiver['class'] !== $frame['class'] && ! in_array($node['name'], $type['publicProperties'], true)) {
            return $this->unknown('Field visibility cannot be established outside its declaring class.', $this->point($frame, $node));
        }

        $point = $this->point($frame, $node, 'extract '.$type['name'].'::$'.$node['name']);
        $stored = $receiver['fields'];
        $value = $stored[$node['name']] ?? null;
        $fields = array_map($this->descriptor(...), $stored);
        if ($value === null || count($fields) !== count($type['properties'])) {
            return $this->unknown('Some declared fields are uninitialized.', $point);
        }

        $trace = ['origin' => $receiver['origin'], 'representation' => $receiver['class'], 'field' => $node['name'],
            'fields'       => $fields, 'extraction' => $point, 'path' => [...$receiver['history'], $point],
            'effect'       => null, 'epoch' => $this->epoch];
        $value['traces'][] = $trace;

        return $this->visit($value, $point);
    }

    /**
     * Resolve exact dispatch or explicit core contracts before transferring argument evidence.
     *
     * @param CallSite             $node
     * @param Frame                $frame
     * @param array<string, Value> $env
     *
     * @return Value
     */
    private function call(array $node, array &$env, array $frame): array
    {
        $receiver = $node['receiver'] === null ? null : $this->expression($node['receiver'], $env, $frame);
        $args = $this->arguments($node['args'], $env, $frame);
        if ($args === null) {
            return $this->value(self::TYPE_UNKNOWN);
        }

        if ($node['kind'] === 'function') {
            $callables = $this->callables;
            $callable = $callables[$node['name']] ?? null;
            if ($callable !== null) {
                return $this->invoke($callable, $args, null, $frame, $node);
            }

            return $this->core($node, $args, $frame);
        }

        if ($node['name'] === '__construct') {
            return $this->unknown('Explicit constructor calls can change existing objects.', $this->point($frame, $node));
        }

        return $this->methodCall($node, $args, $receiver, $frame);
    }

    /**
     * Validate receiver dispatch and declaration eligibility before interpreting a method.
     *
     * @param CallSite       $node
     * @param Frame          $frame
     * @param Value|null     $receiver
     * @param list<Argument> $args
     *
     * @return Value
     */
    private function methodCall(array $node, array $args, ?array $receiver, array $frame): array
    {
        $typeId = $node['class'] ?? $receiver['class'] ?? null;
        $types = $this->types;
        $callables = $this->callables;
        $type = $types[$typeId ?? ''] ?? null;
        $methods = $type['methods'] ?? [];
        $id = $methods[$node['name']] ?? null;
        $callable = $callables[$id ?? ''] ?? null;
        if ($type === null || ! $type['eligible'] || $callable === null) {
            return $this->unknown('Method target or composed contract is unknown.', $this->point($frame, $node));
        }

        $exact = $receiver['exact'] ?? false;
        $fixed = $type['final'] || $callable['final'] || $callable['visibility'] === 'private' || $exact;
        $invalidStatic = $node['kind'] === 'static' && ! $callable['static'];
        if (! $fixed || $invalidStatic) {
            return $this->unknown('Virtual dispatch is not proven.', $this->point($frame, $node));
        }

        return $this->invoke($callable, $args, $receiver, $frame, $node);
    }

    /**
     * An opaque input can pass through mixed. A failed evaluation invalidates the call.
     *
     * @param Expression           $node
     * @param array<string, Value> $env
     * @param Frame                $frame
     *
     * @return Value|null
     */
    private function argumentValue(array $node, array &$env, array $frame): ?array
    {
        $epoch = $this->epoch;
        $value = $this->expression($node, $env, $frame);

        return $epoch === $this->epoch ? $value : null;
    }

    /**
     * Evaluate each argument at its own source location before binding named inputs.
     *
     * @param Frame                $frame
     * @param array<string, Value> $env
     * @param list<Input>          $arguments
     *
     * @return list<Argument>|null
     */
    private function arguments(array $arguments, array &$env, array $frame): ?array
    {
        $args = [];
        foreach ($arguments as $argument) {
            $value = $this->argumentValue($argument['value'], $env, $frame);
            if ($value === null) {
                return null;
            }

            $args[] = [...$argument, 'value' => $value];
        }

        return $args;
    }

    /**
     * Reconstruct declared fields only through the actual known constructor body.
     *
     * @param array{line: int, class: ?string, args: list<Input>, ...} $node
     * @param Frame                                                    $frame
     * @param array<string, Value>                                     $env
     *
     * @return Value
     */
    private function construct(array $node, array &$env, array $frame): array
    {
        $args = $this->arguments($node['args'], $env, $frame);
        if ($args === null) {
            return $this->value(self::TYPE_UNKNOWN);
        }

        $class = $node['class'];
        $type = $this->types[$class ?? ''] ?? null;
        if ($class === null || $type === null || ! $type['eligible']) {
            return $this->unknown('Constructor or representation declaration is unknown.', $this->point($frame, $node));
        }

        if ($type['abstract']) {
            return $this->unknown('Cannot instantiate abstract class '.$type['name'].'.', $this->point($frame, $node));
        }

        $id = $type['constructor'];
        if ($id === null && array_filter($args, static fn (array $arg): bool => $arg['name'] !== null || $arg['unpack']) !== []) {
            return $this->unknown('Cannot bind named or unpacked arguments without a constructor.', $this->point($frame, $node));
        }

        $object = $this->instance($class, $frame['id'].':new');
        if ($id !== null) {
            $callable = $this->callables[$id] ?? throw new \LogicException('Missing constructor facts for '.$id);
            $object = $this->invoke($callable, $args, $object, $frame, $node);
        }

        if ($object['type'] !== self::TYPE_OBJECT) {
            return $object;
        }

        $object = $this->visit($object, $this->point($frame, $node, 'create '.$type['name']));

        return $this->reconstructed($object, $frame, $node, $type['name']);
    }

    /**
     * Apply versioned pure core profiles to exact global function names only.
     *
     * @param CallSite       $node
     * @param Frame          $frame
     * @param list<Argument> $args
     *
     * @return Value
     */
    private function core(array $node, array $args, array $frame): array
    {
        $contract = $this->coreContract($node['name']);
        if ($contract === null) {
            return $this->unknown('No applicable exact core profile for '.$node['name'].'.', $this->point($frame, $node));
        }

        $bound = $this->suppliedArguments($contract['names'], $args, $frame, $node);
        if ($bound === null) {
            return $this->value(self::TYPE_UNKNOWN);
        }

        $source = $bound[$contract['source']] ?? null;
        if ($source === null || count($bound) < $contract['min']) {
            return $this->unknown('A required argument is missing.', $this->point($frame, $node));
        }

        $point = $this->point($frame, $node, 'profile php-core-v1:'.$node['name']);

        return $this->profileValue($contract['kind'], $source, $bound, $point);
    }

    /**
     * Describe exact global core profiles with named argument and result contracts.
     *
     * @return Profile|null
     */
    private function coreContract(string $name): ?array
    {
        $text = ['kind' => self::TYPE_STRING, 'min' => 1, 'names' => [self::TYPE_STRING], 'source' => self::TYPE_STRING];
        $trim = [...$text, 'names' => [self::TYPE_STRING, 'characters']];
        $array = ['kind' => self::TYPE_ARRAY, 'min' => 1, 'names' => [self::TYPE_ARRAY], 'source' => self::TYPE_ARRAY];
        $contracts = [
            'trim'          => $trim, 'ltrim' => $trim, 'rtrim' => $trim,
            'strtolower'    => $text, 'strtoupper' => $text,
            'str_replace'   => ['kind' => 'replace', 'min' => 3, 'names' => ['search', 'replace', 'subject'], 'source' => 'subject'],
            'strlen'        => [...$text, 'kind' => 'changed:int'],
            'md5'           => [...$text, 'kind' => 'changed:string'], 'sha1' => [...$text, 'kind' => 'changed:string'],
            'hash'          => ['kind' => 'hash', 'min' => 2, 'names' => ['algo', 'data'], 'source' => 'data'],
            'array_reverse' => [...$array, 'names' => ['array', 'preserve_keys']],
            'array_values'  => [...$array, 'kind' => self::PROFILE_VALUES], 'array_filter' => $array,
        ];

        return $contracts[$name] ?? null;
    }

    /**
     * Positional and named arguments must bind distinct declared slots.
     *
     * @param list<string>   $names
     * @param list<Argument> $args
     * @param Frame          $frame
     * @param Site           $site
     *
     * @return array<string, Value>|null
     */
    private function suppliedArguments(array $names, array $args, array $frame, array $site): ?array
    {
        $env = [];
        $declared = array_flip($names);
        foreach ($args as $position => $argument) {
            if ($argument['unpack']) {
                $this->unknown('Argument unpacking is unsupported.', $this->point($frame, $site));

                return null;
            }

            $name = $argument['name'] ?? $names[$position] ?? null;
            if ($name === null || ! array_key_exists($name, $declared) || array_key_exists($name, $env)) {
                $this->unknown('Argument binding is unknown or ambiguous.', $this->point($frame, $site));

                return null;
            }

            $env[$name] = $argument['value'];
        }

        return $env;
    }

    /**
     * Keep concept-changing profiles separate from ordinary text or container processing.
     *
     * @param Value                $source
     * @param array<string, Value> $bound
     * @param Point                $point
     *
     * @return Value
     */
    private function profileValue(string $kind, array $source, array $bound, array $point): array
    {
        $arrayOperation = in_array($kind, [self::TYPE_ARRAY, self::PROFILE_VALUES], true);
        $expected = $arrayOperation ? self::TYPE_ARRAY : self::TYPE_STRING;
        if ($source['type'] !== $expected || ! $this->hasProfileInputs($bound)) {
            return $this->unknown('Core profile input representation is unresolved.', $point);
        }

        $changed = str_starts_with($kind, 'changed:') || $kind === 'hash';
        $changedType = $kind === 'changed:int' ? self::TYPE_INT : self::TYPE_STRING;
        $type = $changed ? $changedType : $source['type'];
        $value = $source;
        $value['type'] = $type;
        if ($source['type'] !== self::TYPE_ARRAY) {
            $value['descriptor'] = $type;
        }

        if ($kind === self::PROFILE_VALUES) {
            $value['descriptor'] = preg_replace('/^array;keys=[^;]+/', 'array;keys=int', $value['descriptor']) ?? self::TYPE_UNKNOWN;
        }

        return $this->visit($value, $point, $changed ? 'changed' : self::PROCESSED);
    }

    /**
     * Validate every optional profile input without implicit scalar or object coercion.
     *
     * @param array<string, Value> $bound
     */
    private function hasProfileInputs(array $bound): bool
    {
        foreach ($bound as $name => $value) {
            $expected = match ($name) {
                self::TYPE_ARRAY => self::TYPE_ARRAY,
                'preserve_keys'  => self::TYPE_BOOL,
                default          => self::TYPE_STRING,
            };
            if ($value['type'] !== $expected) {
                return false;
            }
        }

        return true;
    }

    /**
     * Transfer dependencies through eager native arithmetic and concatenation only.
     *
     * @param array{line: int, operator: string, left: Operand, right: Operand, ...} $node
     * @param Frame                                                                  $frame
     * @param array<string, Value>                                                   $env
     *
     * @return Value
     */
    private function binary(array $node, array &$env, array $frame): array
    {
        if (! in_array($node['operator'], ['.', '+', '-', '*'], true)) {
            return $this->unknown('Conditional, division, modulo or exponent contract is unresolved.', $this->point($frame, $node));
        }

        $left = $this->expression($node['left'], $env, $frame);
        $right = $this->expression($node['right'], $env, $frame);
        if (! $this->checkBinaryOperands($node['operator'], $left, $right)) {
            return $this->unknown('Binary operand or integer overflow contract is unresolved.', $this->point($frame, $node));
        }

        $type = $node['operator'] === '.' ? self::TYPE_STRING : self::TYPE_FLOAT;
        $value = $this->value($type);
        if (! $this->trySpend(count($left['traces']) + count($right['traces']))) {
            return $this->unknown('Binary dependency budget exhausted.', $this->point($frame, $node), self::LIMIT_STEPS);
        }

        $value['traces'] = [...$left['traces'], ...$right['traces']];

        return $this->visit($value, $this->point($frame, $node, 'binary '.$node['operator']), self::PROCESSED);
    }

    /**
     * Prove concatenation or floating arithmetic without assuming bounds for integer overflow.
     *
     * @param Value $left
     * @param Value $right
     */
    private function checkBinaryOperands(string $operator, array $left, array $right): bool
    {
        if ($operator === '.') {
            return $left['type'] === self::TYPE_STRING && $right['type'] === self::TYPE_STRING;
        }

        $numeric = in_array($left['type'], [self::TYPE_INT, self::TYPE_FLOAT], true) && in_array($right['type'], [self::TYPE_INT, self::TYPE_FLOAT], true);
        $floating = $left['type'] === self::TYPE_FLOAT || $right['type'] === self::TYPE_FLOAT;

        return $numeric && $floating;
    }

    /**
     * Preserve native dependencies across supported casts without invoking object conversion.
     *
     * @param array{op: 'cast', line: int, type: string, value: Operand} $node
     * @param Frame                                                      $frame
     * @param array<string, Value>                                       $env
     *
     * @return Value
     */
    private function cast(array $node, array &$env, array $frame): array
    {
        $value = $this->expression($node['value'], $env, $frame);
        if (! in_array($value['type'], [self::TYPE_STRING, self::TYPE_INT, self::TYPE_FLOAT, self::TYPE_BOOL], true) || ! in_array($node['type'], [self::TYPE_STRING, self::TYPE_INT, self::TYPE_FLOAT, self::TYPE_BOOL], true)) {
            return $this->unknown('Cast contract or object conversion is unresolved.', $this->point($frame, $node));
        }

        $effect = $value['type'] === $node['type'] ? null : self::PROCESSED;
        $value['type'] = $node['type'];
        $value['descriptor'] = $node['type'];

        return $this->visit($value, $this->point($frame, $node, 'cast '.$node['type']), $effect);
    }

    /**
     * Describe literal array key and element types without losing slot dependencies.
     *
     * @param array{line: int, items: list<Item>, ...} $node
     * @param Frame                                    $frame
     * @param array<string, Value>                     $env
     *
     * @return Value
     */
    private function arrayValue(array $node, array &$env, array $frame): array
    {
        $value = $this->value(self::TYPE_ARRAY);
        $keys = [];
        $elements = [];
        foreach ($node['items'] as $item) {
            $key = $item['key'] === null ? $this->value(self::TYPE_INT) : $this->expression($item['key'], $env, $frame);
            $element = $this->expression($item['value'], $env, $frame);
            if (! $this->trySpend(count($element['traces']))) {
                return $this->unknown('Array dependency budget exhausted.', $this->point($frame, $node), self::LIMIT_STEPS);
            }

            $keys[] = $key['type'];
            $elements[] = $this->descriptor($element);
            array_push($value['traces'], ...$element['traces']);
        }

        sort($keys);
        sort($elements);
        $value['descriptor'] = in_array(self::TYPE_UNKNOWN, $elements, true) ? self::TYPE_UNKNOWN : 'array;keys='.implode('|', array_unique($keys)).';elements='.implode('|', array_unique($elements));

        return $value;
    }

    /**
     * Append bounded locations through calls, processing and object construction.
     *
     * @param Value                      $value
     * @param Point                      $point
     * @param 'processed'|'changed'|null $effect
     *
     * @return Value
     */
    private function visit(array $value, array $point, ?string $effect = null): array
    {
        if (count($value['history']) < $this->maxSteps) {
            $value['history'][] = $point;
        }

        foreach ($value['traces'] as &$trace) {
            if ($effect !== null && $trace['effect'] !== 'changed') {
                $trace['effect'] = $effect;
            }

            if (count($trace['path']) >= $this->maxSteps) {
                $this->gap(self::STATUS_TRUNCATED, 'Witness path budget exhausted.', $point, self::LIMIT_STEPS);

                continue;
            }

            if (end($trace['path']) !== $point) {
                $trace['path'][] = $point;
            }
        }

        return $value;
    }

    /**
     * A single operation can copy many dependencies when both operands reuse a value.
     */
    private function trySpend(int $steps = 1): bool
    {
        if ($steps > $this->maxSteps - $this->work) {
            return false;
        }

        $this->work += $steps;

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
