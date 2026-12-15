<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Architecture;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\Composition\BehaviorComposition;
use Cosmira\Soda\Analysis\Composition\TraitUseFacts;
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
 */
final class Cohesion
{
    use CohesionMethods;
    use TraitUseFacts;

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
            $hooks = array_filter($type->getProperties(), fn (Stmt\Property $property): bool => ($property->hooks ?? []) !== []);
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
     */
    public function methodOrigins(array $nodes, array $streams): array
    {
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
                    'abstract' => $method->isAbstract(), 'scope' => null,
                ];
            }

            $types[$name] = [
                'native'  => $type instanceof Stmt\Trait_ ? [] : ParameterInputFacts::nativeSignatures($name, $streams),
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
            'parent' => $type instanceof Stmt\Class_ ? $type->extends?->toString() : null,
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
            $isPromoted = $parameter->flags !== 0 && $parameter->var instanceof Expr\Variable;
            if ($isPromoted) {
                $properties[$parameter->var->name] = self::visibility($parameter->flags);
            }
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
        $types = (new BehaviorComposition)->resolve($this->declaredTypes($files));
        foreach ($files as $path => &$resolvedFile) {
            $resolvedFile = $this->resolveFile($path, $resolvedFile, $types);
        }

        unset($resolvedFile);

        return $files;
    }

    /**
     * Index every project-local declaration, marking duplicate names as unknowns.
     *
     * @param array<string, FileMetrics> $files
     *
     * @return BehaviorTypes
     */
    private function declaredTypes(array $files): array
    {
        $types = [];
        foreach ($files as $path => $file) {
            foreach ($file['cohesion'] ?? [] as $name => $type) {
                $key = $this->typeKey($name, $path);
                if (isset($types[$key])) {
                    $type['unknown'] = [...$type['unknown'], 'duplicate declaration '.$name];
                }

                $type['propertyOrigins'] = array_fill_keys(array_keys($type['properties']), $key);
                $types[$key] = $type;
            }
        }

        return $types;
    }

    /**
     * Attach declared and composed method relations to one file's cohesion facts.
     *
     * @param FileMetrics   $file
     * @param BehaviorTypes $types
     *
     * @return FileMetrics
     */
    private function resolveFile(string $path, array $file, array $types): array
    {
        $views = [];
        $classes = $file['classes'];
        foreach ($file['cohesion'] ?? [] as $name => $type) {
            $key = $this->typeKey($name, $path);
            $declared = $this->connections($type);
            $surface = $types[$key];
            if ($this->hasInheritedPrivateMembers($surface, $types)) {
                $surface['unknown'] = [...$surface['unknown'], 'inherited private member identity requires scope resolution'];
            }

            $composed = $this->connections($surface);
            $views[$name] = array_replace($type, ['declared' => $declared, 'composed' => $composed]);
            if (isset($classes[$name])) {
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
            if (isset($seen[$name]) || ! isset($types[$name])) {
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
     */
    private function connections(array $type): array
    {
        $methods = $type['methods'];
        $edges = array_fill_keys(array_keys($methods), []);
        $state = $this->directEdges($type, $edges);
        $edges = $this->sharedFieldEdges($state['fields'], $state['edges']);
        $unknown = array_values(array_unique([...$type['unknown'], ...$state['unknown']]));
        $groups = $this->components($edges);
        $public = array_filter($methods, fn (array $method): bool => $method['visibility'] === 'public');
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
     * @param array<string, array> $edges Empty adjacency rows pre-created for every method.
     *
     * @return array{edges: array<string, array<string, true>>, fields: array<string, list<string>>, unknown: list<string>}
     */
    private function directEdges(array $type, array $edges): array
    {
        $fields = [];
        $unknown = [];
        $declared = $type['methods'];
        $connected = $edges;
        foreach ($type['methods'] as $name => $method) {
            array_push($unknown, ...$method['unknown']);
            foreach ($method['fields'] as $field) {
                $fields[$field] = [...($fields[$field] ?? []), $name];
                $isKnown = array_key_exists($field, $type['properties']);
                if (! $isKnown) {
                    $unknown[] = 'unresolved property '.$field;
                }
            }

            foreach ($method['calls'] as $target) {
                $isKnown = isset($declared[$target]);
                if (! $isKnown) {
                    $unknown[] = 'unresolved method '.$target;

                    continue;
                }

                $connected = $this->connect($connected, $name, $target);
            }
        }

        return ['edges' => $connected, 'fields' => $fields, 'unknown' => $unknown];
    }

    /**
     * Connect every pair of methods that touch the same instance field directly.
     *
     * @param array<string, list<string>> $fields
     */
    private function sharedFieldEdges(array $fields, array $edges): array
    {
        $connected = $edges;
        foreach ($fields as $members) {
            $first = reset($members);
            foreach ($members as $member) {
                $connected = $this->connect($connected, $first, $member);
            }
        }

        return $connected;
    }

    /**
     * Store undirected connectivity without edge objects or duplicate neighbors.
     */
    private function connect(array $edges, string $left, string $right): array
    {
        $neighbors = $edges[$left];
        $neighbors[$right] = true;
        $edges[$left] = $neighbors;
        $neighbors = $edges[$right];
        $neighbors[$left] = true;
        $edges[$right] = $neighbors;

        return $edges;
    }

    /**
     * Find actual graph components; a fractional lack-of-cohesion formula is not LCOM4.
     *
     * @return list<list<string>>
     */
    private function components(array $edges): array
    {
        $remaining = array_fill_keys(array_keys($edges), true);
        $groups = [];
        while ($remaining !== []) {
            $pending = [array_key_first($remaining)];
            $group = [];
            while ($pending !== []) {
                $method = array_pop($pending);
                $isRemaining = isset($remaining[$method]);
                if (! $isRemaining) {
                    continue;
                }

                unset($remaining[$method]);
                $group[] = $method;
                array_push($pending, ...array_keys($edges[$method]));
            }

            sort($group);
            $groups[] = $group;
        }

        return $groups;
    }

    /**
     * TCC counts public pairs sharing at least one literal field directly, not through calls.
     */
    private function sharedPairs(array $methods): int
    {
        $pairs = 0;
        $remaining = array_fill_keys(array_keys($methods), true);
        foreach ($methods as $name => $method) {
            unset($remaining[$name]);
            foreach (array_keys($remaining) as $otherName) {
                $other = $methods[$otherName];
                $shareState = array_intersect($method['fields'], $other['fields']) !== [];
                if ($shareState) {
                    $pairs++;
                }
            }
        }

        return $pairs;
    }
}
