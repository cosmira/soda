<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Architecture;

use Cosmira\Soda\Analysis\CallableIdentity;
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
 */
final class Cohesion
{
    use CohesionConnections;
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
                    'name'     => $key, 'visibility' => $this->visibility($method->flags),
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
            'uses'   => $this->traitUses($type),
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
                $properties[$item->name->toString()] = $this->visibility($property->flags);
            }
        }

        foreach ($type->getMethod('__construct')->params ?? [] as $parameter) {
            $isPromoted = $parameter->flags !== 0 && $parameter->var instanceof Expr\Variable;
            if ($isPromoted) {
                $properties[$parameter->var->name] = $this->visibility($parameter->flags);
            }
        }

        return $properties;
    }

    /**
     * Decode PHP visibility without interpreting a role or naming convention.
     */
    private function visibility(int $flags): string
    {
        return match (true) {
            ($flags & Stmt\Class_::MODIFIER_PRIVATE) !== 0   => self::PRIVATE_VISIBILITY,
            ($flags & Stmt\Class_::MODIFIER_PROTECTED) !== 0 => 'protected',
            default                                          => 'public',
        };
    }

    /**
     * Keep the exact trait adaptation syntax as scalar facts for project resolution.
     *
     * @return list<TraitGroup>
     */
    private function traitUses(Stmt\ClassLike $type): array
    {
        $uses = [];
        foreach ($type->getTraitUses() as $use) {
            $adaptations = [];
            foreach ($use->adaptations as $adaptation) {
                $row = ['trait' => $adaptation->trait?->toLowerString(), 'method' => $adaptation->method->toLowerString()];
                if ($adaptation instanceof Stmt\TraitUseAdaptation\Alias) {
                    $row += ['kind'  => 'alias', 'alias' => $adaptation->newName?->toLowerString(),
                        'visibility' => $adaptation->newModifier === null ? null : $this->visibility($adaptation->newModifier)];
                }

                if ($adaptation instanceof Stmt\TraitUseAdaptation\Precedence) {
                    $row += ['kind' => 'precedence', 'instead' => array_map(fn (Node\Name $name): string => $name->toLowerString(), $adaptation->insteadof)];
                }

                $adaptations[] = $row;
            }

            $uses[] = ['traits' => array_map(fn (Node\Name $name): string => $name->toLowerString(), $use->traits), 'adaptations' => $adaptations];
        }

        return $uses;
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
}
