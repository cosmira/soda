<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Architecture;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\ClassFactsExtractor;
use Cosmira\Soda\Analysis\Composition\BehaviorComposition;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\Usage\ParameterInputFacts;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Collects compact method relationships, then resolves declared and composed graphs.
 * No graph node or edge requires a wrapper object, and no AST survives collection.
 *
 * @phpstan-import-type BehaviorTypes from BehaviorComposition
 * @phpstan-import-type Declaration from BehaviorComposition
 * @phpstan-import-type TraitGroup from BehaviorComposition
 * @phpstan-import-type FileMetrics from FileFacts
 *
 * @phpstan-type GraphMethods array<string, array{
 *     name: string, origin: string, abstract: bool, visibility: string, scope: ?string, line: int,
 *     fields: list<string>, calls: list<string>, unknown: list<string>, ...
 * }>
 * @phpstan-type Edges array<string, array<string, true>>
 * @phpstan-type Fields array<string, non-empty-list<string>>
 * @phpstan-type Connections array{
 *     groups: list<list<string>>, edges: Edges, shared_fields: Fields, unknown: list<string>, tcc: ?float,
 *     metrics: array{method_groups: int, cohesion_methods: int, cohesion_unknown: int, tcc_pairs: int, tcc_possible_pairs: int}
 * }
 * @phpstan-type SignatureType array{
 *     native: array<string, int>, kind: 'class'|'trait', parent: ?string, uses: list<TraitGroup>,
 *     methods: array<string, array{name: string, visibility: string, abstract: bool, static: bool, scope: null}>,
 *     properties: array{}, unknown: array{}
 * }
 */
final class Cohesion
{
    use CohesionMethods;

    /**
     * Private members belong to their declaring scope.
     */
    private const PRIVATE_VISIBILITY = 'private';

    /**
     * Collect declarations including traits and anonymous types, independent of legacy counts.
     *
     * @param list<Node> $nodes
     *
     * @return BehaviorTypes
     */
    public function collect(array $nodes): array
    {
        $types = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, Stmt\ClassLike::class) as $type) {
            if ($type instanceof Stmt\Interface_) {
                continue;
            }

            $name = CallableIdentity::type($type);
            $members = [...$type->getProperties(), ...($type->getMethod('__construct')->params ?? [])];
            $hooks = array_filter($members, static fn (Stmt\Property|Node\Param $member): bool => ($member->hooks ?? []) !== []);
            $types[$name] = [
                'name'       => $name, 'line' => $type->getStartLine(),
                ...$this->composition($type),
                'methods'    => $this->methods($type, $name),
                'properties' => $this->properties($type),
                'unknown'    => $hooks === [] ? [] : ['property hooks require accessor edges'],
            ];
        }

        return $types;
    }

    /**
     * For signature checks, keep only the method origins needed for trait composition.
     *
     * @internal
     *
     * @param Node[]             $nodes
     * @param array<string, int> $streams
     *
     * @return array<string, SignatureType>
     */
    public function methodOrigins(array $nodes, array $streams): array
    {
        $byOwner = [];
        foreach ($streams as $identity => $arity) {
            $owner = explode('::', $identity, 2)[0];
            $byOwner[$owner] ??= [];
            $byOwner[$owner] += [$identity => $arity];
        }

        $types = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, Stmt\ClassLike::class) as $type) {
            if ($type instanceof Stmt\Interface_) {
                continue;
            }

            $name = strtolower(CallableIdentity::type($type));
            $methods = [];
            foreach ($type->getMethods() as $method) {
                $key = $method->name->toLowerString();
                $methods[$key] = [
                    'name'     => $key, 'visibility' => self::visibility($method->flags),
                    'abstract' => $method->isAbstract(), 'static' => $method->isStatic(), 'scope' => null,
                ];
            }

            $types[$name] = [
                'native'  => $type instanceof Stmt\Trait_ ? [] : ParameterInputFacts::nativeSignatures($name, $byOwner[$name] ?? []),
                ...$this->composition($type),
                'methods' => $methods, 'properties' => [], 'unknown' => [],
            ];
        }

        return $types;
    }

    /**
     * Both graphs use the same parent and trait adaptations, including anonymous classes.
     *
     * @return array{kind: 'class'|'trait', parent: ?string, uses: list<TraitGroup>}
     */
    private function composition(Stmt\ClassLike $type): array
    {
        return [
            'kind'   => $type instanceof Stmt\Trait_ ? 'trait' : 'class',
            'parent' => $type instanceof Stmt\Class_ ? ClassFactsExtractor::parentType($type) : null,
            'uses'   => self::traitUses($type),
        ];
    }

    /**
     * Record declared instance fields, including constructor promotion.
     *
     * @return array<string, string>
     */
    private function properties(Stmt\ClassLike $type): array
    {
        $properties = [];
        foreach ($type->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }

            foreach ($property->props as $item) {
                $properties[$item->name->toString()] = self::visibility($property->flags);
            }
        }

        foreach ($type->getMethod('__construct')->params ?? [] as $parameter) {
            if (! $parameter->isPromoted() || ! $parameter->var instanceof Expr\Variable || ! is_string($parameter->var->name)) {
                continue;
            }

            $properties[$parameter->var->name] = self::visibility($parameter->flags);
        }

        return $properties;
    }

    /**
     * Build both graph views after the project has supplied all available declarations.
     *
     * @param array<string, FileMetrics> $files
     *
     * @return array<string, FileMetrics>
     */
    public function resolve(array $files): array
    {
        [$declarations, $duplicates] = $this->declaredTypes($files);
        $types = (new BehaviorComposition)->resolve(array_diff_key($declarations, $duplicates));
        foreach ($files as $path => &$resolvedFile) {
            $resolvedFile = $this->resolveFile($path, $resolvedFile, $types, $duplicates);
        }

        unset($resolvedFile);

        return $files;
    }

    /**
     * Index every project-local declaration, marking duplicate names as unknowns.
     *
     * @param array<string, FileMetrics> $files
     *
     * @return array{BehaviorTypes, array<string, int>}
     */
    private function declaredTypes(array $files): array
    {
        $types = [];
        $names = [];
        foreach ($files as $path => $file) {
            $local = $file['cohesion'] ?? [];
            array_push($names, ...($file['typeDeclarations'] ?? array_map(strtolower(...), array_keys($local))));
            foreach ($local as $name => $type) {
                $key = $this->typeKey($name, $path);
                $type['propertyOrigins'] = array_fill_keys(array_keys($type['properties']), $key);
                $types[$key] = $type;
            }
        }

        return [$types, array_filter(array_count_values($names), static fn (int $count): bool => $count > 1)];
    }

    /**
     * Attach declared and composed method relations to one file's cohesion facts.
     *
     * @param FileMetrics        $file
     * @param BehaviorTypes      $types
     * @param array<string, int> $duplicates
     *
     * @return FileMetrics
     */
    private function resolveFile(string $path, array $file, array $types, array $duplicates): array
    {
        $views = [];
        $classes = $file['classes'];
        foreach ($file['cohesion'] ?? [] as $name => $type) {
            $key = $this->typeKey($name, $path);
            $declared = $this->connections($type);
            $surface = array_key_exists($key, $duplicates)
                ? ['unknown' => [...$type['unknown'], 'duplicate declaration '.$name]] + $type
                : $types[$key] ?? throw new \LogicException('Missing composed declaration '.$key);
            if ($this->hasInheritedPrivateMembers($surface, $types)) {
                $surface['unknown'][] = 'inherited private member identity requires scope resolution';
            }

            $composed = $this->connections($surface);
            $views[$name] = array_replace($type, ['declared' => $declared, 'composed' => $composed]);
            if (array_key_exists($name, $classes)) {
                $classes[$name] = array_replace($classes[$name], $composed['metrics']);
            }
        }

        $file['classes'] = $classes;
        $file['cohesion'] = $views;

        return $file;
    }

    /**
     * A child can shadow an ancestor's private member without replacing its identity.
     *
     * @param Declaration   $type
     * @param BehaviorTypes $types
     */
    private function hasInheritedPrivateMembers(array $type, array $types): bool
    {
        $ancestor = $type;
        $seen = [];
        while ($ancestor['parent'] !== null) {
            $name = strtolower($ancestor['parent']);
            if (array_key_exists($name, $seen) || ! array_key_exists($name, $types)) {
                break;
            }

            $seen[$name] = true;
            $ancestor = $types[$name];
            if (in_array(self::PRIVATE_VISIBILITY, $ancestor['properties'], true) || in_array(self::PRIVATE_VISIBILITY, array_column($ancestor['methods'], 'visibility'), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Source-local anonymous names must not collide between files in project aggregation.
     */
    private function typeKey(string $name, string $path): string
    {
        return str_starts_with($name, '{anonymous}') ? $path.'#'.$name : strtolower($name);
    }

    /**
     * Shared state and direct local calls connect methods; unknown links remain separate evidence.
     *
     * @param Declaration $type
     *
     * @return Connections
     */
    private function connections(array $type): array
    {
        /** @var GraphMethods $methods Composition preserves the relations collected for each method. */
        $methods = $type['methods'];
        $state = $this->directEdges($methods, $type['properties']);
        $edges = $this->sharedFieldEdges($state['fields'], $state['edges']);
        $unknown = array_values(array_unique([...$type['unknown'], ...$state['unknown']]));
        $groups = $this->components($edges);
        $public = array_filter($methods, static fn (array $method): bool => $method['visibility'] === 'public');
        $pairs = $this->sharedPairs($public);
        $possible = intdiv(count($public) * (count($public) - 1), 2);

        return [
            'groups'  => $groups, 'edges' => $edges, 'shared_fields' => $state['fields'], 'unknown' => $unknown,
            'tcc'     => $possible === 0 ? null : $pairs / $possible,
            'metrics' => ['method_groups' => count($groups), 'cohesion_methods' => count($methods),
                'cohesion_unknown'        => count($unknown), 'tcc_pairs' => $pairs, 'tcc_possible_pairs' => $possible],
        ];
    }

    /**
     * Record each method's field touches and direct calls, flagging unresolved targets.
     *
     * @param GraphMethods          $methods
     * @param array<string, string> $properties
     *
     * @return array{edges: Edges, fields: Fields, unknown: list<string>}
     */
    private function directEdges(array $methods, array $properties): array
    {
        $fields = [];
        $unknown = [];
        $connected = array_fill_keys(array_keys($methods), []);
        foreach ($methods as $name => $method) {
            array_push($unknown, ...$method['unknown']);
            foreach ($method['fields'] as $field) {
                if (array_key_exists($field, $fields)) {
                    $members = &$fields[$field];
                    $members[] = $name;

                    continue;
                }

                $fields[$field] = [$name];
                if (! array_key_exists($field, $properties)) {
                    $unknown[] = 'unresolved property '.$field;
                }
            }

            foreach ($method['calls'] as $target) {
                if (! array_key_exists($target, $methods)) {
                    $unknown[] = 'unresolved method '.$target;

                    continue;
                }

                $this->connect($connected, $name, $target);
            }
        }

        return ['edges' => $connected, 'fields' => $fields, 'unknown' => $unknown];
    }

    /**
     * One shared endpoint connects all readers and writers of a field.
     *
     * @param Fields $fields
     * @param Edges  $edges
     *
     * @return Edges
     */
    private function sharedFieldEdges(array $fields, array $edges): array
    {
        foreach ($fields as $members) {
            $first = $members[0];
            foreach (array_slice($members, 1) as $member) {
                $this->connect($edges, $first, $member);
            }
        }

        return $edges;
    }

    /**
     * Update both adjacency sets in place, including when a method calls itself.
     *
     * @param Edges $edges
     */
    private function connect(array &$edges, string $left, string $right): void
    {
        $outgoing = &$edges[$left];
        $incoming = &$edges[$right];
        $outgoing[$right] = true;
        $incoming[$left] = true;
    }

    /**
     * Find actual graph components; a fractional lack-of-cohesion formula is not LCOM4.
     *
     * @param Edges $edges
     *
     * @return list<list<string>>
     */
    private function components(array $edges): array
    {
        $remaining = $edges;
        $groups = [];
        while ($remaining !== []) {
            $pending = [array_key_first($remaining)];
            $group = [];
            while ($pending !== []) {
                $method = array_pop($pending);
                $neighbors = $remaining[$method] ?? null;
                if ($neighbors === null) {
                    continue;
                }

                unset($remaining[$method]);
                $group[] = $method;
                array_push($pending, ...array_keys($neighbors));
            }

            sort($group);
            $groups[] = $group;
        }

        return $groups;
    }

    /**
     * TCC counts public pairs sharing at least one literal field directly, not through calls.
     *
     * @param GraphMethods $methods
     */
    private function sharedPairs(array $methods): int
    {
        $pairs = 0;
        $readers = [];
        foreach ($methods as $name => $method) {
            $peers = [];
            foreach ($method['fields'] as $field) {
                $readers[$field] ??= [];
                $readers[$field] += [$name => true];
                $peers = $peers === [] ? $readers[$field] : $peers + $readers[$field];
            }

            // Every non-empty union includes the current method exactly once.
            $pairs += max(0, count($peers) - 1);
        }

        return $pairs;
    }
}
