<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use Cosmira\Soda\Analysis\Composition\BehaviorComposition;
use Cosmira\Soda\Analysis\Usage\FactoryParameterDispatch;
use Cosmira\Soda\Analysis\Usage\ParameterUseAnalysis;
use PhpParser\Modifiers;
use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Resolves mandatory inherited parameter positions across analyzed source files.
 *
 * @phpstan-import-type BehaviorTypes from BehaviorComposition
 *
 * @phpstan-type Contract array{arity: int, private: bool, constructorContract: bool, abstract?: bool, ...}
 * @phpstan-type Signature Contract&array{origin?: string, required?: int, reads?: list<int>, variadicPosition?: ?int, ...}
 * @phpstan-type Inputs array{required: int, reads: list<int>, variadicPosition?: ?int, ...}
 * @phpstan-type MethodSignature Contract&array{overridable: bool, name: string, parameters: array<int, array{name: string, line: int}>, required: int, variadicPosition: ?int, forwardsParent: bool, positional: bool, reads: list<int>, ...}
 * @phpstan-type TraitImport array{method: string, traits: array<int, string>, modifier?: ?int, excluded?: array<string, true>}
 * @phpstan-type TaskLoop array{names: list<string>, property: ?string, arity: int}
 * @phpstan-type TaskCall array{names: list<string>, property: ?string, arity: int, caller: string}
 * @phpstan-type Dispatch array{method: string, arity: int, guards: list<string>, caller: string, property: ?string}
 *   |array{method: string, arity: int, guards: list<string>, type: string, caller?: null, property?: string, pattern?: true}
 * @phpstan-type FieldSource array{type: string, getter?: string}
 * @phpstan-type FieldStore array{source: ?FieldSource, constructor: bool, setter: bool, prefix: array<string, string>}
 * @phpstan-type FieldFlow array{return: ?string, writes: array<string, list<FieldStore>>, blocked: array<string, true>, guards: list<string>, receiverEscapes: bool}
 * @phpstan-type ParameterType array{
 *   name: string, isInterface: bool, hasProperties: bool, isTrait: bool, ambiguous?: bool, parentClass: ?string,
 *   parentNames: list<string>, parents: list<string>, traitNames: list<string>,
 *   traitAliases: array<string, list<TraitImport>>, traitExclusions: array<string, array<string, true>>,
 *   factoryHooks: array<string, true>, factoryDispatch: list<string>, taskDispatch: list<TaskCall>, taskLists: array<string, list<string>>,
 *   parameterDispatch: list<Dispatch>, fieldFlows: array<string, FieldFlow>,
 *   methods: array<string, MethodSignature>, ...
 * }
 * @phpstan-type ParameterTypes array<string, ParameterType>
 */
final readonly class InheritedParameterContracts
{
    use FactoryParameterDispatch;

    /**
     * Method name reserved by PHP for object construction contracts.
     */
    private const CONSTRUCTOR = '__construct';

    /**
     * Every signature packet counts all declared positional entries, including optional ones.
     */
    private const ARITY = 'arity';

    /**
     * Direct descendants keyed by the class or interface they extend or implement.
     *
     * @var array<string, list<string>>
     */
    private array $children;

    /**
     * Store signatures and parent edges without retaining AST nodes.
     *
     * @param Node[] $nodes
     *
     * @throws ParserException
     *
     * @return ParameterTypes
     */
    public static function collect(array $nodes): array
    {
        $types = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, Stmt\ClassLike::class) as $class) {
            $type = self::declaration($class, $nodes);
            $name = strtolower($type['name']);
            $types[$name] = $type + ['ambiguous' => array_key_exists($name, $types)];
        }

        return $types;
    }

    /**
     * Summarize one class-like declaration as scalar facts without retaining nodes.
     *
     * @param Node[] $nodes
     *
     * @throws ParserException
     *
     * @return ParameterType
     */
    private static function declaration(Stmt\ClassLike $class, array $nodes): array
    {
        $methods = [];
        foreach ($class->getMethods() as $method) {
            $methods[$method->name->toLowerString()] = self::methodSignature($class, $method);
        }

        $parentNames = array_map(static fn (Name $parent): string => ClassFactsExtractor::resolvedName($parent)->toString(), self::parents($class));
        [$traits, $aliases, $excluded] = self::traitBindings($class);

        return [
            'name'              => CallableIdentity::type($class),
            'isInterface'       => $class instanceof Stmt\Interface_,
            'isTrait'           => $class instanceof Stmt\Trait_,
            'traitAliases'      => $aliases,
            'traitExclusions'   => $excluded,
            'hasProperties'     => $class->getProperties() !== [],
            'parentClass'       => self::parentClass($class),
            'traitNames'        => $traits,
            'parentNames'       => $parentNames,
            'parents'           => array_map(strtolower(...), $parentNames),
            'methods'           => $methods,
            'factoryHooks'      => self::directHooks($class, $methods),
            'factoryDispatch'   => self::factoryPatterns($class),
            'parameterDispatch' => self::parameterDispatch($class, $nodes),
            'fieldFlows'        => self::fieldFlows($class),
            'taskLists'         => self::taskLists($class),
            'taskDispatch'      => self::taskDispatch($class),
        ];
    }

    /**
     * A consuming class can replace even a private trait method.
     */
    private static function isVirtualHook(Stmt\ClassLike $class, Stmt\ClassMethod $method): bool
    {
        return $class instanceof Stmt\Trait_ || self::isOverridable($class, $method);
    }

    /**
     * A private method only varies through late static binding.
     */
    private static function isOverridable(Stmt\ClassLike $class, Stmt\ClassMethod $target): bool
    {
        return $class instanceof Stmt\Class_ && ! $class->isFinal() && ! $target->isPrivate() && ! $target->isFinal();
    }

    /**
     * A trait's self reference binds to the consuming class, which can replace its methods.
     */
    private static function isReplaceableClassCall(Node $owner, Stmt\ClassLike $class, Stmt\ClassMethod $method): bool
    {
        $name = match (true) {
            $owner instanceof Name                                                      => $owner->toLowerString(),
            ! $method->isStatic() && self::variableName($owner) === self::THIS_VARIABLE => 'static',
            default                                                                     => null,
        };

        if ($name === 'self') {
            return $class instanceof Stmt\Trait_;
        }

        return $name === 'static' && ($class instanceof Stmt\Trait_ || ($class instanceof Stmt\Class_ && ! $class->isFinal()));
    }

    /**
     * Collect direct ancestors, distinguishing interface extension from class inheritance.
     *
     * @return list<Name>
     */
    private static function parents(Stmt\ClassLike $class): array
    {
        if ($class instanceof Stmt\Interface_) {
            return array_values($class->extends);
        }

        $interfaces = $class instanceof Stmt\Class_ || $class instanceof Stmt\Enum_ ? array_values($class->implements) : [];

        return $class instanceof Stmt\Class_ && $class->extends instanceof Name
            ? [$class->extends, ...$interfaces] : $interfaces;
    }

    /**
     * Summarize one method signature, including which inputs its body reads.
     *
     * @return MethodSignature
     */
    private static function methodSignature(Stmt\ClassLike $class, Stmt\ClassMethod $method): array
    {
        $parameters = [];
        $reads = [];
        $required = 0;
        $positional = ! $method->isStatic();
        $variadicPosition = null;
        foreach (array_values($method->params) as $position => $parameter) {
            if ((new ParameterUseAnalysis($parameter))->isUsed($method)) {
                $reads[] = $position;
            }

            $positional = $positional && ! $parameter->byRef && ! $parameter->variadic;
            if ($parameter->variadic) {
                $variadicPosition = $position;

                continue;
            }

            if (! $parameter->default instanceof Node) {
                $required = $position + 1;
            }

            if (is_string($parameter->var->name ?? null)) {
                $parameters[$position] = ['name' => $parameter->var->name, 'line' => $parameter->var->getStartLine()];
            }
        }

        return [
            'name'                => $method->name->toString(),
            'parameters'          => $parameters,
            'arity'               => count($method->params),
            'variadicPosition'    => $variadicPosition,
            'required'            => $required,
            'private'             => $method->isPrivate(),
            'overridable'         => self::isVirtualHook($class, $method),
            'abstract'            => $method->isAbstract(),
            'constructorContract' => $class instanceof Stmt\Interface_ || $method->isAbstract(),
            'forwardsParent'      => self::doesForwardConstructor($method),
            'positional'          => $positional,
            'reads'               => $reads,
        ];
    }

    /**
     * Distinguish a concrete parent edge from implemented interface contracts.
     */
    private static function parentClass(Stmt\ClassLike $class): ?string
    {
        return $class instanceof Stmt\Class_ ? ClassFactsExtractor::namedType($class->extends) : null;
    }

    /**
     * Index source declarations without autoloading application code.
     *
     * @param ParameterTypes $types
     */
    public function __construct(private array $types)
    {
        $children = [];
        foreach ($types as $name => $type) {
            foreach ($type['parents'] as $parent) {
                $children[$parent][] = $name;
            }
        }

        $this->children = $children;
    }

    /**
     * A declared ancestor signature protects only its own existing positions.
     */
    public function arity(?string $class, ?string $method): int
    {
        if ($class === null || $method === null) {
            return 0;
        }

        $owner = strtolower($class);
        $name = strtolower($method);

        return $this->requiredArity($owner, $name);
    }

    /**
     * A child can introduce an interface or a trait requirement. Simply inheriting
     * an implementation does not make that implementation its own contract.
     *
     * @internal
     *
     * @param BehaviorTypes $surfaces
     *
     * @return array<string, int>
     */
    public function originArities(array $surfaces): array
    {
        $arities = [];
        foreach ($surfaces as $class => $surface) {
            $declaration = $this->types[$class] ?? [];
            $parent = $declaration['parentClass'] ?? null;
            $base = $parent === null ? [] : $surfaces[$parent] ?? [];
            $inherited = $base['methods'] ?? [];
            $native = $surface['native'] ?? [];
            foreach ($surface['methods'] as $name => $method) {
                $origin = $method['origin'];
                $previous = $inherited[$name] ?? [];
                $inheritedFrom = ($previous['origin'] ?? null) === $origin ? $parent : null;
                $arities[$origin] = max(
                    $arities[$origin] ?? 0,
                    $native[$name] ?? 0,
                    $this->requiredArity($class, $name, $inheritedFrom),
                );
            }
        }

        return $arities;
    }

    /**
     * A transparent constructor adapter preserves only the actual parent's arity.
     */
    public function forwardedConstructorArity(?string $class): int
    {
        $declaration = $this->types[strtolower($class ?? '')] ?? [];
        $methods = $declaration['methods'] ?? [];
        $constructor = $methods[self::CONSTRUCTOR] ?? [];
        if (! ($constructor['forwardsParent'] ?? false)) {
            return 0;
        }

        $parent = $declaration['parentClass'] ?? null;
        $seen = [];
        while ($parent !== null && ! array_key_exists($parent, $seen)) {
            $seen[$parent] = true;
            $signature = $this->signature($parent, self::CONSTRUCTOR);
            if ($signature !== []) {
                return $signature['private'] ? 0 : $signature['arity'];
            }

            $declaration = $this->types[$parent] ?? [];
            $parent = $declaration['parentClass'] ?? null;
        }

        return 0;
    }

    /**
     * An override may require a variadic tail or read an input ignored by the base implementation.
     */
    public function isUsedByOverride(?string $class, ?string $method, int $position): bool
    {
        if ($class === null || $method === null) {
            return false;
        }

        $owner = strtolower($class);
        $name = strtolower($method);
        $ownSignature = $this->signature($owner, $name);
        if (! array_key_exists('origin', $ownSignature)) {
            return false;
        }

        $variadicPosition = $ownSignature['variadicPosition'] ?? null;
        if ($position === $variadicPosition && $this->isVariadicRequired($owner, $name)) {
            return true;
        }

        if ($ownSignature['private'] || $name === self::CONSTRUCTOR) {
            return false;
        }

        foreach ($this->overrides($owner, $name, $ownSignature['origin']) as $signature) {
            if ($this->isPositionNeeded($position, $variadicPosition, $signature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve the selected trait body before checking the inputs read by an override.
     *
     * @return iterable<Inputs>
     */
    private function overrides(string $owner, string $name, string $origin): iterable
    {
        $cache = [];
        $pending = $this->children[$owner] ?? [];
        $visited = [$owner => true];
        while ($pending !== []) {
            $typeName = array_pop($pending);
            if (array_key_exists($typeName, $visited)) {
                continue;
            }

            $visited[$typeName] = true;
            array_push($pending, ...($this->children[$typeName] ?? []));
            $signature = $this->signature($typeName, $name, $cache);
            if (($signature['private'] ?? true) || ($signature['origin'] ?? $origin) === $origin) {
                continue;
            }

            if (array_key_exists('required', $signature) && array_key_exists('reads', $signature)) {
                yield $signature;
            }
        }
    }

    /**
     * Either signature may collect multiple positions into a single variadic parameter.
     *
     * @param Inputs $signature
     */
    private function isPositionNeeded(int $position, ?int $variadicPosition, array $signature): bool
    {
        if ($position < $signature['required']) {
            return true;
        }

        $reads = $signature['reads'];
        $childPosition = min($position, $signature['variadicPosition'] ?? $position);
        if ($position === $variadicPosition) {
            return $reads !== [] && max($reads) >= $childPosition;
        }

        return in_array($childPosition, $reads, true);
    }

    /**
     * Find an ancestor's effective declaration, including its imported trait methods.
     *
     * @param array<string, Signature|array{}> $cache
     *
     * @return Signature|array{}
     */
    private function signature(string $type, string $method, array &$cache = []): array
    {
        if (! array_key_exists($type, $this->types)) {
            return $this->nativeSignature($type, $method);
        }

        $declaration = $this->types[$type];
        $methods = $declaration['methods'];
        if (array_key_exists($method, $methods)) {
            return ['origin' => $type.'::'.$method] + $methods[$method];
        }

        $matches = $this->importedTraitSignatures($declaration, $method, $cache);
        $concrete = array_filter($matches, static fn (array $signature): bool => ! ($signature['abstract'] ?? false));
        if ($concrete !== []) {
            $origins = array_unique(array_column($concrete, 'origin'));
            $visibility = array_unique(array_column($concrete, 'private'));

            return count($origins) === 1 && count($visibility) === 1 ? reset($concrete) : [];
        }

        return $matches === [] ? [] : $this->abstractSignature($matches);
    }

    /**
     * Loaded internal types expose PHP contracts without invoking an application autoloader.
     *
     * @return Signature|array{}
     */
    private function nativeSignature(string $type, string $method): array
    {
        if (! class_exists($type, false) && ! interface_exists($type, false)) {
            return [];
        }

        $native = new \ReflectionClass($type);
        if (! $native->isInternal() || ! $native->hasMethod($method)) {
            return [];
        }

        $signature = $native->getMethod($method);

        return [
            'arity'               => $signature->getNumberOfParameters(),
            'variadicPosition'    => $signature->isVariadic() ? $signature->getNumberOfParameters() - 1 : null,
            'private'             => $signature->isPrivate(),
            'constructorContract' => $native->isInterface() || $signature->isAbstract(),
        ];
    }

    /**
     * A child can attach an interface to the same inherited implementation.
     *
     * @param array<string, true> $seen
     */
    private function isVariadicRequired(string $class, string $method, ?string $inheritedFrom = null, array &$seen = []): bool
    {
        $seen[$class] = true;
        foreach ($this->requirements($class, $method, $inheritedFrom) as $signature) {
            if (($signature['variadicPosition'] ?? null) !== null) {
                return true;
            }
        }

        if ($this->signature($class, $method)['private'] ?? false) {
            return false;
        }

        foreach ($this->children[$class] ?? [] as $child) {
            if (array_key_exists($child, $seen) || $this->signature($child, $method) !== []) {
                continue;
            }

            if ($this->isVariadicRequired($child, $method, $class, $seen)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fixed positions are counted independently of any required variadic tail.
     */
    private function requiredArity(string $class, string $method, ?string $inheritedFrom = null): int
    {
        $arity = 0;
        foreach ($this->requirements($class, $method, $inheritedFrom) as $signature) {
            $arity = max($arity, $signature['arity']);
        }

        return $arity;
    }

    /**
     * Abstract imports constrain an implementing body even when its class declares the method.
     *
     * @return iterable<Signature>
     */
    private function requirements(string $class, string $method, ?string $inheritedFrom): iterable
    {
        yield from $this->inherited($class, $method, $inheritedFrom);
        foreach ($this->importedTraitSignatures($this->types[$class] ?? [], $method) as $signature) {
            if ($signature['abstract'] ?? false) {
                yield $signature;
            }
        }
    }

    /**
     * An intermediate trait's concrete implementation discharges its exported abstract requirement.
     *
     * @param array<string, Signature|array{}> $cache
     *
     * @return Signature|array{}
     */
    private function traitSignature(string $name, string $method, array &$cache): array
    {
        $type = $this->types[$name] ?? [];
        if (! ($type['isTrait'] ?? false)) {
            return [];
        }

        $key = $name.'::'.$method;
        if (! array_key_exists($key, $cache)) {
            $cache[$key] = [];
            $cache[$key] = $this->signature($name, $method, $cache);
        }

        return $cache[$key];
    }

    /**
     * Renamed imports retain their original use group's sources instead of borrowing another group's method.
     *
     * @param ParameterType|array{}            $type
     * @param array<string, Signature|array{}> $cache
     *
     * @return list<Signature>
     */
    private function importedTraitSignatures(array $type, string $method, array &$cache = []): array
    {
        $signatures = [];
        foreach ($this->traitImports($type, $method) as $import) {
            foreach ($import['traits'] as $trait) {
                $signature = $this->traitSignature(strtolower($trait), $import['method'], $cache);
                $excluded = $import['excluded'] ?? [];
                $isExcludedBody = array_key_exists(strtolower($trait), $excluded) && ! ($signature['abstract'] ?? false);
                if ($signature !== [] && ! $isExcludedBody) {
                    $signatures[] = $this->adaptedTraitSignature($signature, $import['modifier'] ?? null);
                }
            }
        }

        return $signatures;
    }

    /**
     * Visibility-only adaptations replace the original import, while a new alias keeps both names.
     *
     * @param ParameterType|array{} $type
     *
     * @return list<TraitImport>
     */
    private function traitImports(array $type, string $method): array
    {
        $traits = array_map(strtolower(...), $type['traitNames'] ?? []);
        $excluded = ($type['traitExclusions'] ?? [])[$method] ?? [];
        $imports = [];
        foreach (($type['traitAliases'] ?? [])[$method] ?? [] as $alias) {
            if ($alias['method'] === $method) {
                $traits = array_diff($traits, $alias['traits']);
                $alias['excluded'] = $excluded;
            }

            $imports[] = $alias;
        }

        $imports[] = ['traits' => $traits, 'method' => $method, 'excluded' => $excluded];

        return $imports;
    }

    /**
     * Inheritance sees the alias's visibility rather than the original trait method's visibility.
     *
     * @param Signature $signature
     *
     * @return Signature
     */
    private function adaptedTraitSignature(array $signature, ?int $modifier): array
    {
        if ($modifier !== null && ($modifier & Modifiers::VISIBILITY_MASK) !== 0) {
            $signature['private'] = ($modifier & Modifiers::PRIVATE) !== 0;
        }

        return $signature;
    }

    /**
     * Combined abstract declarations require their widest signature and remain private only when all are private.
     *
     * @param non-empty-array<int, Signature> $signatures
     *
     * @return Signature
     */
    private function abstractSignature(array $signatures): array
    {
        $variadics = array_filter(array_column($signatures, 'variadicPosition'), is_int(...));

        return [
            'variadicPosition' => $variadics === [] ? null : min($variadics),
            'arity'            => max(array_column($signatures, self::ARITY)),
            'private'          => ! in_array(false, array_column($signatures, 'private'), true),
            'abstract'         => true, 'constructorContract' => true,
        ];
    }

    /**
     * Traverse inherited contracts with cycle protection for incomplete source.
     *
     * @param array<string, true> $visited
     *
     * @return iterable<Signature>
     */
    private function inherited(string $class, string $method, ?string $inheritedFrom = null, array &$visited = []): iterable
    {
        $visited[$class] = true;
        $declaration = $this->types[$class] ?? [];
        foreach ($declaration['parents'] ?? [] as $parent) {
            if ($parent === $inheritedFrom || array_key_exists($parent, $visited)) {
                continue;
            }

            $signature = $this->signature($parent, $method);
            if ($signature !== [] && ! $signature['private'] && ($method !== self::CONSTRUCTOR || $signature['constructorContract'])) {
                yield $signature;
            }

            yield from $this->inherited($parent, $method, null, $visited);
        }
    }
}
