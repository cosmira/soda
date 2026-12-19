<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\AstFacts;
use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\Composition\BehaviorComposition;
use Cosmira\Soda\Analysis\Dependencies\ExternalParameterContracts;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\InheritedParameterContracts;
use Cosmira\Soda\Analysis\LogicalLineMap;
use Cosmira\Soda\Analysis\ParserException;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Analysis\Usage\ParameterInputFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Support\ConfigException;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;

/**
 * Reports unused inputs while preserving positions required by known parent contracts.
 *
 * @phpstan-import-type MethodFacts from FileFacts
 * @phpstan-import-type Method from BehaviorComposition
 * @phpstan-import-type Surface from BehaviorComposition
 * @phpstan-import-type BehaviorTypes from BehaviorComposition
 * @phpstan-import-type MethodSignature from InheritedParameterContracts
 * @phpstan-import-type TaskCall from InheritedParameterContracts
 * @phpstan-import-type Dispatch from InheritedParameterContracts
 * @phpstan-import-type FieldSource from InheritedParameterContracts
 * @phpstan-import-type FieldStore from InheritedParameterContracts
 * @phpstan-import-type FieldFlow from InheritedParameterContracts
 * @phpstan-import-type ParameterTypes from InheritedParameterContracts
 * @phpstan-import-type ParameterInput from ParameterInputFacts
 *
 * @phpstan-type Functions array<string, MethodFacts>
 * @phpstan-type TaskTargets array<string, MethodSignature>
 */
#[Rule(
    label: 'Unused parameters:',
    advice: 'Remove unused inputs only when the signature permits it. Known inherited positions and callback slots are preserved; list exact external method contracts.',
    severity: 'error',
)]
final class NoUnusedParameters extends Check
{
    /**
     * External callables keep every input even when local code never reads it.
     *
     * @var array<string, true>
     */
    private readonly array $contracts;

    /**
     * Composed visibility values retain PHP's public and private storage boundaries.
     */
    private const PUBLIC_VISIBILITY = 'public';

    /**
     * Private storage remains accessible only to methods bound to its declaring scope.
     */
    private const PRIVATE_VISIBILITY = 'private';

    /**
     * Register callable contracts whose parameters are required by external consumers.
     *
     * @param list<string> $contracts Exact qualified method/function names with externally fixed signatures.
     */
    public function __construct(array $contracts = [])
    {
        $this->contracts = array_fill_keys(array_map(strtolower(...), $contracts), true);
    }

    /**
     * Direct file checks resolve local declarations; the runner defers to complete project facts.
     *
     * @throws ParserException
     */
    public function checkFile(FileFacts $file): iterable
    {
        if (array_key_exists('parameterInputs', $file->metrics)) {
            return;
        }

        $nodes = (new NodeTraverser(new CloningVisitor))->traverse($file->nodes);
        $project = new ProjectFacts;
        $project->files[$file->path] = AstFacts::collect(array_values($nodes), LogicalLineMap::fromSource($file->source), $this->requiredAnalyses());

        yield from $this->checkContracts($project, $this->localContracts($project));
    }

    /**
     * Resolve contracts after every file's declarations have been collected.
     *
     * @throws ConfigException
     */
    public function checkProject(ProjectFacts $project): iterable
    {
        $types = ExternalParameterContracts::resolve($this->localContracts($project), array_keys($project->files));

        yield from $this->checkContracts($project, $types);
    }

    /**
     * Duplicate declarations cannot establish a unique inherited signature.
     *
     * @return ParameterTypes
     */
    private function localContracts(ProjectFacts $project): array
    {
        $types = [];
        foreach ($project->files as $path => $facts) {
            foreach ($facts['parameterContracts'] ?? [] as $class => $type) {
                $name = CallableIdentity::contractKey($path, $class);
                if (array_key_exists($name, $types)) {
                    $type = $types[$name];
                    $type['ambiguous'] = true;
                }

                $types[$name] = $type;
            }
        }

        return $types;
    }

    /**
     * Both entry points apply the same resolved declarations to every input.
     *
     * @param ParameterTypes $types
     *
     * @return iterable<Violation>
     */
    private function checkContracts(ProjectFacts $project, array $types): iterable
    {
        $middleware = [];
        $functions = [];
        foreach ($project->files as $facts) {
            $middleware += $facts['registeredMiddleware'] ?? [];
            $functions += array_change_key_case($facts['methods']);
        }

        $surfaces = (new BehaviorComposition)->project($project);
        $inherited = new InheritedParameterContracts($types);
        $signatures = $this->composedSignatures($types, $surfaces, $inherited, $functions);
        $imports = [];
        foreach ($surfaces as $class => $surface) {
            foreach ($surface['methods'] as $name => $method) {
                $origin = $method['origin'];
                if ($method['scope'] !== $class || $origin === $class.'::'.$name || $method['visibility'] === self::PRIVATE_VISIBILITY) {
                    continue;
                }

                $imports[$origin][] = [$class, $name];
            }
        }

        foreach ($project->files as $path => $facts) {
            $candidates = $this->localInputs($facts['parameterInputs'] ?? [], $imports, $inherited);
            yield from $this->findings($path, $candidates, $inherited, $middleware, $signatures);
        }
    }

    /**
     * A trait body can be overridden under any of its visible aliases.
     *
     * @param list<ParameterInput>                       $candidates
     * @param array<string, list<array{string, string}>> $imports
     *
     * @return iterable<ParameterInput>
     */
    private function localInputs(array $candidates, array $imports, InheritedParameterContracts $contracts): iterable
    {
        foreach ($candidates as $candidate) {
            foreach ($imports[strtolower($candidate['identity'])] ?? [] as [$class, $name]) {
                if ($contracts->isUsedByOverride($class, $name, $candidate['position'])) {
                    continue 2;
                }
            }

            yield $candidate;
        }
    }

    /**
     * Preserve required positions without exempting extra inputs on the same method.
     *
     * @param iterable<ParameterInput> $candidates
     * @param array<string, true>      $middleware
     * @param array<string, int|null>  $signatures
     *
     * @return iterable<Violation>
     */
    private function findings(string $path, iterable $candidates, InheritedParameterContracts $inherited, array $middleware, array $signatures): iterable
    {
        foreach ($candidates as $candidate) {
            $identity = strtolower($candidate['identity']);
            $owner = CallableIdentity::contractKey($path, $candidate['contractClass'] ?? '');
            $arity = max($signatures[$identity] ?? 0, $inherited->arity($owner, $candidate['method']), $this->middlewareArity($candidate, $middleware));
            $isExternal = array_key_exists($identity, $this->contracts);
            $signature = $candidate['method'] === null ? $identity : strtolower($owner.'::'.$candidate['method']);
            $isUnresolved = array_key_exists($signature, $signatures) && $signatures[$signature] === null;
            if ($isExternal || $candidate['position'] < $arity || $isUnresolved || $inherited->isUsedByOverride($owner, $candidate['method'], $candidate['position'])) {
                continue;
            }

            yield new Violation(
                rule: $this->id(), file: $path, value: 1, threshold: 0,
                method: $candidate['method'], class: $candidate['class'], line: $candidate['line'],
                message: $this->message($candidate),
            );
        }
    }

    /**
     * Laravel passes the request and response to registered middleware after delivery.
     *
     * @param ParameterInput      $candidate
     * @param array<string, true> $middleware
     */
    private function middlewareArity(array $candidate, array $middleware): int
    {
        return $candidate['publicInstance'] && strtolower($candidate['method'] ?? '') === 'terminate'
            && array_key_exists(strtolower($candidate['class'] ?? ''), $middleware) ? 2 : 0;
    }

    /**
     * Only a trailing parameter can be removed without shifting later arguments.
     *
     * @param ParameterInput $candidate
     */
    private function message(array $candidate): string
    {
        $owner = $candidate['identity'] !== '' ? $candidate['identity'] : 'this callable';
        $advice = $candidate['hasNext']
            ? 'Removing it shifts later positional arguments. Update callers together or keep the parameter.'
            : 'Remove it if the signature is owned here; preserve required contract or positional callback parameters.';

        return sprintf('Parameter $%s is never used by %s. %s', $candidate['name'], $owner, $advice);
    }

    /**
     * Inherited positions are known arities; null marks a signature with unresolved ancestors.
     *
     * @param ParameterTypes $types
     * @param BehaviorTypes  $surfaces
     * @param Functions      $functions
     *
     * @return array<string, int|null>
     */
    private function composedSignatures(array $types, array $surfaces, InheritedParameterContracts $contracts, array $functions): array
    {
        $signatures = $contracts->originArities($surfaces);
        $dispatches = $this->dispatchedSignatures($types, $surfaces, $functions);
        foreach ($this->taskSignatures($types, $surfaces) as $origin => $arity) {
            $dispatches[$origin] = max($dispatches[$origin] ?? 0, $arity);
        }

        foreach ($dispatches as $origin => $arity) {
            $signatures[$origin] = max($signatures[$origin] ?? 0, $arity);
        }

        return array_replace($signatures, $this->unresolvedSignatures($types, $surfaces));
    }

    /**
     * A finite shared loop preserves only read prefixes on its selected task implementations.
     *
     * @param ParameterTypes $types
     * @param BehaviorTypes  $surfaces
     *
     * @return array<string, int>
     */
    private function taskSignatures(array $types, array $surfaces): array
    {
        $signatures = [];
        foreach ($this->taskCalls($types) as $call) {
            foreach ($surfaces as $surface) {
                $targets = $this->sharedTasks($call, $surface, $types, $surfaces);
                foreach ($this->taskReadSignatures($targets, $call['arity']) as $origin => $arity) {
                    $signatures[$origin] = max($signatures[$origin] ?? 0, $arity);
                }
            }
        }

        return $signatures;
    }

    /**
     * Ambiguous source owners cannot establish a finite dispatch registration.
     *
     * @param ParameterTypes $types
     *
     * @return iterable<TaskCall>
     */
    private function taskCalls(array $types): iterable
    {
        foreach ($types as $type) {
            if ($type['ambiguous'] ?? false) {
                continue;
            }

            $lists = $type['taskLists'];
            foreach ($type['taskDispatch'] as $call) {
                $field = $call['property'];
                if ($field !== null) {
                    $call['names'] = $lists[$field] ?? [];
                }

                yield $call;
            }
        }
    }

    /**
     * Every protected prefix slot must be read somewhere in this shared positional protocol.
     *
     * @param TaskTargets $targets
     *
     * @return array<string, int>
     */
    private function taskReadSignatures(array $targets, int $supplied): array
    {
        $reads = array_merge([], ...array_column($targets, 'reads'));
        $signatures = [];
        foreach ($targets as $origin => $target) {
            $suppliedReads = array_filter($target['reads'], static fn (int $position): bool => $position < $supplied);
            $arity = max([-1, ...$suppliedReads]) + 1;
            $prefix = $arity === 0 ? [] : range(0, $arity - 1);
            if (array_diff($prefix, $reads) === []) {
                $signatures[$origin] = $arity;
            }
        }

        return $signatures;
    }

    /**
     * A selected caller and the same unmodified property slot bind the literal task names.
     *
     * @param TaskCall       $call
     * @param Surface        $surface
     * @param ParameterTypes $types
     * @param BehaviorTypes  $surfaces
     *
     * @return TaskTargets
     */
    private function sharedTasks(array $call, array $surface, array $types, array $surfaces): array
    {
        if ($surface['unknown'] !== []) {
            return [];
        }

        $callers = array_filter($surface['methods'], static fn (array $method): bool => $method['origin'] === $call['caller']);
        $caller = array_shift($callers);
        if ($caller === null || $caller['scope'] === null) {
            return [];
        }

        $field = $call['property'];
        if ($field !== null) {
            if (! $this->isKnownField($field, $surface, $caller) || ! $this->isUnwrittenTaskField($field, $surface, $types)) {
                return [];
            }

            $origins = $surface['propertyOrigins'] ?? [];
            if (($origins[$field] ?? null) !== $caller['scope']) {
                return [];
            }
        }

        $targets = $this->selectedTasks($call['names'], $surface, $types, $caller, $surfaces[$caller['scope']] ?? []);

        return array_filter($targets, static fn (array $target): bool => $target['required'] > $call['arity']) === [] ? $targets : [];
    }

    /**
     * Every listed body must have an accessible, unambiguous positional source signature.
     *
     * @param list<string>    $names
     * @param Surface         $surface
     * @param ParameterTypes  $types
     * @param Method          $caller
     * @param Surface|array{} $lexical
     *
     * @return TaskTargets
     */
    private function selectedTasks(array $names, array $surface, array $types, array $caller, array $lexical): array
    {
        $targets = [];
        $methods = $surface['methods'];
        $bound = $lexical['methods'] ?? [];
        foreach ($names as $name) {
            $method = $methods[$name] ?? null;
            if ($method === null || ! $this->isAccessibleTask($method, $bound[$name] ?? [], $caller)) {
                return [];
            }

            [$owner, $original] = $this->originParts($method['origin']);
            $type = $types[$owner] ?? [];
            $signature = ($type['methods'] ?? [])[$original] ?? [];
            if (($type['ambiguous'] ?? false) || ! ($signature['positional'] ?? false) || ($signature['abstract'] ?? false)) {
                return [];
            }

            $targets[$method['origin']] = $signature;
        }

        return count($targets) > 1 ? $targets : [];
    }

    /**
     * An inherited caller's private method remains lexical even when a child reuses its name.
     *
     * @param Method         $method
     * @param Method|array{} $bound
     * @param Method         $caller
     */
    private function isAccessibleTask(array $method, array $bound, array $caller): bool
    {
        if ($method['visibility'] === self::PRIVATE_VISIBILITY && $method['scope'] !== $caller['scope']) {
            return false;
        }

        return $bound === [] || $bound['visibility'] !== self::PRIVATE_VISIBILITY || $bound['origin'] === $method['origin'];
    }

    /**
     * Writes or reference escapes anywhere on the composed receiver invalidate a default list.
     *
     * @param Surface        $surface
     * @param ParameterTypes $types
     */
    private function isUnwrittenTaskField(string $field, array $surface, array $types): bool
    {
        foreach ($surface['methods'] as $method) {
            $flow = $this->methodFlow($method, $types);
            $effects = ($flow['blocked'] ?? []) + ($flow['writes'] ?? []);
            if (($flow['receiverEscapes'] ?? false) || array_key_exists($field, $effects) || array_key_exists('*', $effects)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Observed calls constrain only public methods on the declared receiver family.
     *
     * @param ParameterTypes $types
     * @param BehaviorTypes  $surfaces
     * @param Functions      $functions
     *
     * @return array<string, int>
     */
    private function dispatchedSignatures(array $types, array $surfaces, array $functions): array
    {
        $signatures = [];
        $calls = array_merge(...array_column($types, 'parameterDispatch'));
        foreach ($this->propertyDispatches($calls, $types, $surfaces, $functions) as $call) {
            if (array_intersect_key($functions, array_flip($call['guards'])) !== []) {
                continue;
            }

            foreach ($surfaces as $class => $surface) {
                foreach ($this->dispatchTargets($call, $class, $surface, $types) as $method) {
                    $origin = $method['origin'];
                    $signatures[$origin] = max($signatures[$origin] ?? 0, $call['arity']);
                }
            }
        }

        return $signatures;
    }

    /**
     * Trait protocols apply only where their caller and target bodies were selected.
     *
     * @param Dispatch       $call
     * @param Surface        $surface
     * @param ParameterTypes $types
     *
     * @return array<array-key, Method>
     */
    private function dispatchTargets(array $call, string $class, array $surface, array $types): array
    {
        $methods = $surface['methods'];
        $type = $call['type'] ?? null;
        if ($type === null) {
            $caller = $call['caller'] ?? throw new \InvalidArgumentException('A local dispatch must identify its caller.');
            if (! in_array($caller, array_column($methods, 'origin'), true)) {
                return [];
            }

            return array_filter($methods, static fn (array $method, string $name): bool => $method['visibility'] !== self::PRIVATE_VISIBILITY && preg_match($call['method'], $name) === 1, ARRAY_FILTER_USE_BOTH);
        }

        if (($call['pattern'] ?? false) && $this->isReceiverFamily($class, $type, $types)) {
            return array_filter($methods, static fn (array $method, string $name): bool => $method['visibility'] === self::PUBLIC_VISIBILITY && preg_match($call['method'], $name) === 1, ARRAY_FILTER_USE_BOTH);
        }

        $method = $methods[$call['method']] ?? null;
        if ($method === null || $method['visibility'] !== self::PUBLIC_VISIBILITY || ! $this->isReceiverFamily($class, $type, $types)) {
            return [];
        }

        return [$method];
    }

    /**
     * Native collaborator slots are resolved on the selected caller surface before matching receiver families.
     *
     * @param list<Dispatch> $calls
     * @param ParameterTypes $types
     * @param BehaviorTypes  $surfaces
     * @param Functions      $functions
     *
     * @return iterable<Dispatch>
     */
    private function propertyDispatches(array $calls, array $types, array $surfaces, array $functions): iterable
    {
        foreach ($calls as $call) {
            $property = $call['property'] ?? null;
            $origin = $call['caller'] ?? null;
            if ($property === null || $origin === null) {
                yield $call;

                continue;
            }

            foreach ($surfaces as $surface) {
                $callers = array_filter($surface['methods'], static fn (array $method): bool => $method['origin'] === $origin);
                $caller = array_shift($callers);
                if ($caller === null) {
                    continue;
                }

                $bound = $this->propertyBound($property, $surface, $types, $functions, $caller);
                if ($bound === null) {
                    continue;
                }

                foreach ($this->compatibleSources($bound, $surfaces, $types) as $source) {
                    yield array_replace($call, ['caller' => null, 'type' => $source, 'pattern' => true]);
                }
            }
        }
    }

    /**
     * One supported public constructor store must own the collaborator's native storage slot.
     *
     * @param Surface        $surface
     * @param ParameterTypes $types
     * @param Method         $caller
     * @param Functions      $functions
     *
     * @return array{type: string, source: FieldSource}|null
     */
    private function propertyBound(string $field, array $surface, array $types, array $functions, array $caller): ?array
    {
        $bound = ($surface['propertyTypes'] ?? [])[$field] ?? null;
        if ($bound === null || ! $this->isKnownField($field, $surface, $caller)) {
            return null;
        }

        $methods = $surface['methods'];
        $constructor = $methods['__construct'] ?? null;
        if ($constructor === null || $constructor['visibility'] !== self::PUBLIC_VISIBILITY) {
            return null;
        }

        $store = $this->stableConstructorStore($field, $surface, $types, $functions, $constructor['origin']);
        if ($store === null) {
            return null;
        }

        if ($store['source'] === null || ! $this->isWiringCompatible($store['prefix'], $surface, $constructor, $types)) {
            return null;
        }

        return ['type' => $bound, 'source' => $store['source']];
    }

    /**
     * Earlier field types must accept each original input family without narrowing its possible overrides.
     *
     * @param array<string, string> $prefix
     * @param Surface               $surface
     * @param Method                $constructor
     * @param ParameterTypes        $types
     */
    private function isWiringCompatible(array $prefix, array $surface, array $constructor, array $types): bool
    {
        foreach ($prefix as $field => $input) {
            $native = ($surface['propertyTypes'] ?? [])[$field] ?? null;
            if ($native === null || ! $this->isKnownField($field, $surface, $constructor) || ! $this->isReceiverFamily($input, $native, $types)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Only the selected constructor may write the slot, once, without unknown rebinding or reference escapes.
     *
     * @param Surface        $surface
     * @param ParameterTypes $types
     * @param Functions      $functions
     *
     * @return FieldStore|null
     */
    private function stableConstructorStore(string $field, array $surface, array $types, array $functions, string $origin): ?array
    {
        $stores = [];
        foreach ($surface['methods'] as $method) {
            $flow = $this->methodFlow($method, $types);
            $blocked = $flow['blocked'] ?? [];
            if (array_key_exists($field, $blocked) || array_key_exists('*', $blocked) || array_intersect_key($functions, array_flip($flow['guards'] ?? [])) !== []) {
                return null;
            }

            $writes = $flow['writes'] ?? [];
            foreach ([...($writes[$field] ?? []), ...($writes['*'] ?? [])] as $store) {
                if ($method['origin'] !== $origin || ! $store['constructor'] || ! $this->isKnownField($field, $surface, $method)) {
                    return null;
                }

                $stores[] = $store;
            }
        }

        return count($stores) === 1 ? $stores[0] : null;
    }

    /**
     * Static, intercepted or redeclared fields cannot supply a stable native receiver identity.
     *
     * @param Surface $surface
     * @param Method  $method
     */
    private function isKnownField(string $field, array $surface, array $method): bool
    {
        $blocked = ($surface['blockedReads'] ?? []) + ($surface['ambiguousProperties'] ?? []);

        $properties = $surface['properties'];
        $origins = $surface['propertyOrigins'] ?? [];
        $visible = ($properties[$field] ?? '') !== self::PRIVATE_VISIBILITY || ($origins[$field] ?? null) === $method['scope'];

        return array_key_exists($field, $properties) && ! array_key_exists($field, $blocked) && $visible;
    }

    /**
     * Selected method provenance indexes its original source facts, including trait aliases.
     *
     * @param Method         $method
     * @param ParameterTypes $types
     *
     * @return FieldFlow|array{}
     */
    private function methodFlow(array $method, array $types): array
    {
        [$owner, $name] = $this->originParts($method['origin']);
        $flows = ($types[$owner] ?? [])['fieldFlows'] ?? [];

        return $flows[$name] ?? [];
    }

    /**
     * Trait aliases keep the original declaration identity in composed facts.
     *
     * @return array{string, string}
     */
    private function originParts(string $origin): array
    {
        $parts = explode('::', $origin, 3);
        if (array_key_exists(1, $parts) && ! array_key_exists(2, $parts) && ! in_array('', $parts, true)) {
            return [$parts[0], $parts[1]];
        }

        throw new \InvalidArgumentException("Invalid method origin '{$origin}'.");
    }

    /**
     * A getter may expose multiple input families, each constrained by the destination field.
     *
     * @param array{type: string, source: FieldSource} $bound
     * @param BehaviorTypes                            $surfaces
     * @param ParameterTypes                           $types
     *
     * @return iterable<string>
     */
    private function compatibleSources(array $bound, array $surfaces, array $types): iterable
    {
        foreach ($this->openSourceBounds($bound['source'], $surfaces, $types) as $source) {
            if (! $this->isReceiverFamily($source, $bound['type'], $types)) {
                continue;
            }

            yield $source;
        }
    }

    /**
     * A pure public getter can return a native input supplied by a selected public setter.
     *
     * @param FieldSource    $source
     * @param BehaviorTypes  $surfaces
     * @param ParameterTypes $types
     *
     * @return iterable<string>
     */
    private function openSourceBounds(array $source, array $surfaces, array $types): iterable
    {
        if (! array_key_exists('getter', $source)) {
            yield $source['type'];

            return;
        }

        $surface = $surfaces[$source['type']] ?? null;
        if ($surface === null) {
            return;
        }

        $methods = $surface['methods'];
        $getter = $methods[$source['getter']] ?? null;
        if ($getter === null || $getter['visibility'] !== self::PUBLIC_VISIBILITY) {
            return;
        }

        $getterFlow = $this->methodFlow($getter, $types);
        $field = $getterFlow['return'] ?? null;
        if ($field === null || ! $this->isKnownField($field, $surface, $getter)) {
            return;
        }

        yield from $this->openSetterBounds($field, $surface, $types);
    }

    /**
     * A public setter retains only the native input family its selected body actually stores.
     *
     * @param Surface        $surface
     * @param ParameterTypes $types
     *
     * @return iterable<string>
     */
    private function openSetterBounds(string $field, array $surface, array $types): iterable
    {
        foreach ($surface['methods'] as $method) {
            if ($method['visibility'] !== self::PUBLIC_VISIBILITY || ! $this->isKnownField($field, $surface, $method)) {
                continue;
            }

            $flow = $this->methodFlow($method, $types);
            $writes = $flow['writes'] ?? [];
            $stores = $writes[$field] ?? [];
            if (! $this->canInitializeField($stores, $field, $surface)) {
                continue;
            }

            yield from $this->setterInputs($stores, $field, $surface, $types);
        }
    }

    /**
     * Readonly storage admits a single constructor write.
     *
     * @param list<FieldStore> $stores
     * @param Surface          $surface
     */
    private function canInitializeField(array $stores, string $field, array $surface): bool
    {
        $readonly = ($surface['readonly'] ?? false) || (($surface['readonlyProperties'] ?? [])[$field] ?? false);

        return ! $readonly || array_column($stores, 'constructor') === [true];
    }

    /**
     * Native field types restrict the values a setter can store.
     *
     * @param list<FieldStore> $stores
     * @param Surface          $surface
     * @param ParameterTypes   $types
     *
     * @return iterable<string>
     */
    private function setterInputs(array $stores, string $field, array $surface, array $types): iterable
    {
        $native = ($surface['propertyTypes'] ?? [])[$field] ?? null;
        $untyped = ($surface['untypedProperties'] ?? [])[$field] ?? false;
        foreach ($stores as $store) {
            $input = $store['source'];
            if ($input === null || ! $store['setter']) {
                continue;
            }

            if ($untyped || ($native !== null && $this->isReceiverFamily($input['type'], $native, $types))) {
                yield $input['type'];
            }
        }
    }

    /**
     * Real inheritance edges distinguish a receiver family from same-named unrelated methods.
     *
     * @param ParameterTypes      $types
     * @param array<string, true> $seen
     */
    private function isReceiverFamily(string $class, string $bound, array $types, array &$seen = []): bool
    {
        if ($class === $bound) {
            return true;
        }

        if (array_key_exists($class, $seen)) {
            return false;
        }

        $seen[$class] = true;
        foreach (($types[$class] ?? [])['parents'] ?? [] as $parent) {
            if ($this->isReceiverFamily($parent, $bound, $types, $seen)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Preserve shared trait declarations when any consumer has an unresolved signature.
     *
     * @param ParameterTypes $types
     * @param BehaviorTypes  $surfaces
     *
     * @return array<string, null>
     */
    private function unresolvedSignatures(array $types, array $surfaces): array
    {
        $signatures = [];
        foreach ($types as $name => $type) {
            if (! $this->hasUnknownAncestor($name, $types)) {
                continue;
            }

            foreach ($type['methods'] as $method => $signature) {
                if (! $signature['private']) {
                    $signatures[$name.'::'.$method] = null;
                }
            }

            foreach (($surfaces[$name] ?? [])['methods'] ?? [] as $signature) {
                if ($signature['visibility'] !== self::PRIVATE_VISIBILITY) {
                    $signatures[strtolower($signature['origin'])] = null;
                }
            }
        }

        return $signatures;
    }

    /**
     * Source declarations and loaded internal metadata establish complete inheritance edges.
     *
     * @param ParameterTypes      $types
     * @param array<string, true> $seen
     */
    private function hasUnknownAncestor(string $name, array $types, array &$seen = []): bool
    {
        if (array_key_exists($name, $seen)) {
            return false;
        }

        $seen[$name] = true;
        if (! array_key_exists($name, $types)) {
            $loaded = class_exists($name, false) || interface_exists($name, false) || trait_exists($name, false);

            return ! $loaded || ! (new \ReflectionClass($name))->isInternal();
        }

        $type = $types[$name];
        foreach ([...$type['parents'], ...$type['traitNames']] as $parent) {
            if ($this->hasUnknownAncestor(strtolower($parent), $types, $seen)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Identify this check in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_unused_parameters';
    }

    /**
     * Retain scalar input candidates and inheritance signatures for the project pass.
     */
    public function requiredAnalyses(): array
    {
        return ['parameterInputs', 'classBehavior', 'argumentContracts'];
    }
}
