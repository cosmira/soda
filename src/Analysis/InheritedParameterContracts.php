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
 * @phpstan-type MethodSignature Contract&array{name: string, parameters: array<int, array{name: string, line: int}>, required: int, variadicPosition: ?int, forwardsParent: bool, positional: bool, reads: list<int>, ...}
 * @phpstan-type TraitImport array{method: string, traits: array<int, string>, modifier?: ?int, excluded?: array<string, true>}
 * @phpstan-type TaskLoop array{names: list<string>, property: ?string, arity: int}
 * @phpstan-type TaskCall array{names: list<string>, property: ?string, arity: int, caller: string}
 * @phpstan-type Dispatch array{method: string, arity: int, guards: list<string>, caller: string, property: ?string}
 *   |array{method: string, arity: int, guards: list<string>, type: string, caller?: null, property?: string, pattern?: true}
 * @phpstan-type FieldSource array{type: string, getter?: string}
 * @phpstan-type FieldStore array{source: ?FieldSource, constructor: bool, setter: bool, prefix: array<string, string>, origin?: string}
 * @phpstan-type FieldFlow array{return: ?string, writes: array<string, list<FieldStore>>, blocked: array<string, true>, guards: list<string>, receiverEscapes: bool}
 * @phpstan-type ParameterType array{
 *   name: string, isInterface: bool, hasProperties: bool, isTrait: bool, ambiguous?: bool, parentClass: ?string,
 *   parentNames: list<string>, parents: list<string>, traitNames: list<string>,
 *   traitAliases: array<string, list<TraitImport>>, traitExclusions: array<string, array<string, true>>,
 *   factoryDispatch: list<string>, taskDispatch: list<TaskCall>, taskLists: array<string, list<string>>,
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
            $methods[strtolower($method->name->toString())] = self::methodSignature($class, $method);
        }

        $parentNames = array_map(static fn (Name $parent): string => $parent->toString(), self::parents($class));

        return [
            'name'              => CallableIdentity::type($class),
            'isInterface'       => $class instanceof Stmt\Interface_,
            'isTrait'           => $class instanceof Stmt\Trait_,
            'traitAliases'      => self::traitAliases($class),
            'traitExclusions'   => self::traitExclusions($class),
            'hasProperties'     => $class->getProperties() !== [],
            'parentClass'       => self::parentClass($class),
            'traitNames'        => self::traitNames($class),
            'parentNames'       => $parentNames,
            'parents'           => array_map(strtolower(...), $parentNames),
            'methods'           => $methods,
            'factoryDispatch'   => self::factoryPatterns($class),
            'parameterDispatch' => self::parameterDispatch($class, $nodes),
            'fieldFlows'        => self::fieldFlows($class),
            'taskLists'         => self::taskLists($class),
            'taskDispatch'      => self::taskDispatch($class),
        ];
    }

    /**
     * Late static binding can select a descendant's same-named method even when this declaration is private.
     */
    private static function canVaryByReceiver(Stmt\ClassLike $class, string $name, bool $lateBound): bool
    {
        $target = $class->getMethod($name);
        if (! $target instanceof Node) {
            return false;
        }

        if ($class instanceof Stmt\Trait_) {
            return true;
        }

        return self::isOverridable($class, $target, $lateBound);
    }

    /**
     * A private method only varies through late static binding.
     */
    private static function isOverridable(Stmt\ClassLike $class, Stmt\ClassMethod $target, bool $lateBound): bool
    {
        return $class instanceof Stmt\Class_ && ! $class->isFinal() && ($target->isPrivate() ? $lateBound : ! $target->isFinal());
    }

    /**
     * A trait's self reference binds to the consuming class, which can replace its methods.
     */
    private static function isReplaceableClassCall(?Node $owner, Stmt\ClassLike $class): bool
    {
        if (! $owner instanceof Name) {
            return false;
        }

        $name = $owner->toLowerString();

        return $name === 'static' || ($class instanceof Stmt\Trait_ && $name === 'self');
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
            'abstract'            => $method->isAbstract(),
            'constructorContract' => $class instanceof Stmt\Interface_ || $method->isAbstract(),
            'forwardsParent'      => self::doesForwardConstructor($method),
            'positional'          => $positional,
            'reads'               => $reads,
        ];
    }

    /**
     * Collect the plain names of traits imported by this declaration.
     *
     * @return list<string>
     */
    private static function traitNames(Stmt\ClassLike $class): array
    {
        $traitNames = [];
        foreach ($class->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                $traitNames[] = $trait->toString();
            }
        }

        return $traitNames;
    }

    /**
     * Excluding a concrete trait body cannot discharge an abstract requirement exported in its place.
     *
     * @return array<string, array<string, true>>
     */
    private static function traitExclusions(Stmt\ClassLike $class): array
    {
        $excluded = [];
        foreach ($class->getTraitUses() as $use) {
            foreach ($use->adaptations as $adaptation) {
                if ($adaptation instanceof Stmt\TraitUseAdaptation\Precedence) {
                    $name = $adaptation->method->toLowerString();
                    $excluded[$name] = ($excluded[$name] ?? []) + array_fill_keys(array_map(static fn (Name $trait): string => $trait->toLowerString(), $adaptation->insteadof), true);
                }
            }
        }

        return $excluded;
    }

    /**
     * Distinguish a concrete parent edge from implemented interface contracts.
     */
    private static function parentClass(Stmt\ClassLike $class): ?string
    {
        return $class instanceof Stmt\Class_ ? $class->extends?->toLowerString() : null;
    }

    /**
     * Index source declarations without autoloading application code.
     *
     * @param ParameterTypes $types
     */
    public function __construct(private array $types) {}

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

        return max($this->inherited($owner, $name), $this->traitRequirement($owner, $name));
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
                    $this->inherited($class, $name, $inheritedFrom),
                    $this->traitRequirement($class, $name),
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
        while ($parent !== null && ! isset($seen[$parent])) {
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
     * A base implementation may ignore input used by a polymorphic implementation.
     */
    public function isUsedByOverride(?string $class, ?string $method, int $position): bool
    {
        if ($class === null || $method === null || strtolower($method) === self::CONSTRUCTOR) {
            return false;
        }

        $owner = strtolower($class);
        $name = strtolower($method);
        $ownSignature = $this->signature($owner, $name);
        if (($ownSignature['private'] ?? true) || ! array_key_exists('origin', $ownSignature)) {
            return false;
        }

        $variadicPosition = $ownSignature['variadicPosition'] ?? null;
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
        foreach ($this->types as $typeName => $type) {
            if ($type['parents'] === []) {
                continue;
            }

            $signature = $this->signature($typeName, $name, $cache);
            if (($signature['private'] ?? true) || ($signature['origin'] ?? $origin) === $origin || ! $this->hasAncestor($typeName, $owner)) {
                continue;
            }

            if (isset($signature['required'], $signature['reads'])) {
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
     * Follow real inheritance edges rather than matching unrelated method names.
     */
    private function hasAncestor(string $type, string $ancestor): bool
    {
        $pending = [$type];
        $visited = [];
        while ($pending !== []) {
            $name = array_pop($pending);
            if (isset($visited[$name])) {
                continue;
            }

            $visited[$name] = true;
            $declaration = $this->types[$name] ?? [];
            $parents = $declaration['parents'] ?? [];
            if (in_array($ancestor, $parents, true)) {
                return true;
            }

            array_push($pending, ...$parents);
        }

        return false;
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
        if (! isset($this->types[$type])) {
            return $this->nativeSignature($type, $method);
        }

        $declaration = $this->types[$type];
        $methods = $declaration['methods'];
        if (isset($methods[$method])) {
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
            'private'             => $signature->isPrivate(),
            'constructorContract' => $native->isInterface() || $signature->isAbstract(),
        ];
    }

    /**
     * Abstract imports constrain an implementing body even when that body's class has its own declaration.
     */
    private function traitRequirement(string $class, string $method): int
    {
        $signatures = $this->importedTraitSignatures($this->types[$class] ?? [], $method);
        $required = array_filter($signatures, static fn (array $signature): bool => $signature['abstract'] ?? false);

        return max([0, ...array_column($required, self::ARITY)]);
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
                $isExcludedBody = isset($excluded[strtolower($trait)]) && ! ($signature['abstract'] ?? false);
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
        return [
            'arity'    => max(array_column($signatures, self::ARITY)),
            'private'  => ! in_array(false, array_column($signatures, 'private'), true),
            'abstract' => true, 'constructorContract' => true,
        ];
    }

    /**
     * Traverse inherited contracts with cycle protection for incomplete source.
     *
     * @param array<string, true> $visited
     */
    private function inherited(string $class, string $method, ?string $inheritedFrom = null, array &$visited = []): int
    {
        $visited[$class] = true;
        $arity = 0;
        $declaration = $this->types[$class] ?? [];
        foreach ($declaration['parents'] ?? [] as $parent) {
            if ($parent === $inheritedFrom || array_key_exists($parent, $visited)) {
                continue;
            }

            $signature = $this->signature($parent, $method);
            if ($signature !== [] && ! $signature['private'] && ($method !== self::CONSTRUCTOR || $signature['constructorContract'])) {
                $arity = max($arity, $signature['arity']);
            }

            $arity = max($arity, $this->inherited($parent, $method, null, $visited));
        }

        return $arity;
    }
}
