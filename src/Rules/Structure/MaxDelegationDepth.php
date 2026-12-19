<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Structure;

use Cosmira\Soda\Analysis\Composition\BehaviorComposition;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;

/**
 * Limits consecutive calls forwarding unchanged arguments.
 *
 * @phpstan-import-type ProjectTypes from BehaviorComposition
 * @phpstan-import-type ProjectDeclaration from BehaviorComposition
 * @phpstan-import-type ProjectMethod from BehaviorComposition
 *
 * @phpstan-type Edges array<string, array{target: ?string, line: int, file: string, class: string, method: string}>
 */
#[Rule(
    label: 'Delegation depth:',
    advice: 'Remove transparent forwarding chains; moving each call into another method does not simplify the operation.',
    severity: 'error',
    default: 3,
)]
final class MaxDelegationDepth extends Check
{
    /**
     * Private members bind to the method's lexical class even on a child receiver.
     */
    private const PRIVATE_VISIBILITY = 'private';

    /**
     * Set the maximum number of consecutive forwarding methods.
     *
     * @param int $limit Maximum accepted value of this metric.
     */
    public function __construct(private readonly int $limit = 3)
    {
        throw_if($limit < 1, \InvalidArgumentException::class, 'Delegation limit must be positive.');
    }

    /**
     * Report chains with source evidence; a forwarding cycle is always an error.
     */
    public function checkProject(ProjectFacts $project): iterable
    {
        $types = (new BehaviorComposition)->project($project);
        $methods = $this->methods($types);
        $reportedCycles = [];
        foreach ($methods as $start => $method) {
            if (array_key_exists($start, $reportedCycles)) {
                continue;
            }

            [$path, $cursor] = $this->path($start, $methods);
            $cycle = array_key_exists($cursor, $path);
            if ($cycle && $cursor !== $start) {
                continue;
            }

            if (! $cycle && count($path) <= $this->limit) {
                continue;
            }

            if ($cycle) {
                $reportedCycles += $path;
            }

            $names = array_keys($path);
            yield new Violation(
                rule: $this->id(), file: $method['file'],
                value: count($path), threshold: $cycle ? 0 : $this->limit, method: $method['method'], class: $method['class'], line: $method['line'],
                message: ($cycle ? 'Transparent delegation cycle: ' : 'Transparent delegation chain: ').implode(' -> ', [...$names, $cursor]).'. Remove forwarding steps that add no operation.',
            );
        }
    }

    /**
     * Build one outgoing forwarding edge per composed method, retaining source locations.
     *
     * @param ProjectTypes $types
     *
     * @return Edges
     */
    private function methods(array $types): array
    {
        $methods = [];
        foreach ($types as $class => $type) {
            if ($type['kind'] !== 'class') {
                continue;
            }

            foreach ($type['methods'] as $name => $method) {
                $methods[$class.'::'.$name] = [
                    'target' => $this->target($method, $class, $type, $types),
                    'line'   => $method['line'], 'file' => $method['file'],
                    'class'  => $type['name'], 'method' => $name,
                ];
            }
        }

        return $methods;
    }

    /**
     * Follow the transparent prefix until a real operation, unknown target or repeated method.
     *
     * @param Edges $methods
     *
     * @return array{array<string, true>, string}
     */
    private function path(string $start, array $methods): array
    {
        $path = [];
        $cursor = $start;
        $method = $methods[$cursor] ?? [];
        while (($method['target'] ?? null) !== null && ! array_key_exists($cursor, $path)) {
            $path[$cursor] = true;
            $cursor = $method['target'];
            $method = $methods[$cursor] ?? [];
        }

        return [$path, $cursor];
    }

    /**
     * Resolve virtual receivers in the host class and private accesses in their lexical scope.
     *
     * @param ProjectMethod      $method
     * @param ProjectDeclaration $host
     * @param ProjectTypes       $types
     */
    private function target(array $method, string $class, array $host, array $types): ?string
    {
        $forward = $method['target'] ?? null;
        if ($forward === null) {
            return null;
        }

        $parts = explode('::', $forward, 3);
        if (! array_key_exists(1, $parts) || array_key_exists(2, $parts) || in_array('', $parts, true)) {
            throw new \InvalidArgumentException("Invalid forwarding target '{$forward}' in ".$method['file']);
        }

        [$receiver, $name] = $parts;
        $scope = $method['scope'] ?? $class;
        $owner = $this->receiver($receiver, $name, $scope, $types[$scope] ?? $host, $host);
        if ($owner === null) {
            return null;
        }

        $key = strtolower($owner);
        $private = $this->privateScope($types[$key] ?? [], $name);

        return $private === null || $private === $scope ? $key.'::'.$name : null;
    }

    /**
     * Inherited private methods remain callable only from their declaring class.
     *
     * @param ProjectDeclaration|array{} $type
     */
    private function privateScope(array $type, string $name): ?string
    {
        $methods = $type['methods'] ?? [];
        $method = $methods[$name] ?? null;

        return $method !== null && $method['visibility'] === self::PRIVATE_VISIBILITY ? $method['scope'] : null;
    }

    /**
     * Resolve symbolic receivers in the declaring scope before checking access.
     *
     * @param ProjectDeclaration $lexical
     * @param ProjectDeclaration $host
     */
    private function receiver(string $receiver, string $name, string $scope, array $lexical, array $host): ?string
    {
        return match (true) {
            $receiver === '@self'                    => $this->privateScope($lexical, $name) ?? $host['name'],
            $receiver === '@static'                  => $host['name'],
            $receiver === '@scope'                   => $scope,
            $receiver === '@parent'                  => $lexical['parent'],
            str_starts_with($receiver, '@property:') => $this->propertyReceiver(substr($receiver, strlen('@property:')), $scope, $lexical, $host),
            default                                  => $receiver,
        };
    }

    /**
     * Resolve a dependency field against its lexical private slot or effective public receiver.
     *
     * @param ProjectDeclaration $lexical
     * @param ProjectDeclaration $host
     */
    private function propertyReceiver(string $property, string $scope, array $lexical, array $host): ?string
    {
        $properties = $lexical['properties'];
        $origins = $lexical['propertyOrigins'];
        $isPrivate = ($properties[$property] ?? null) === self::PRIVATE_VISIBILITY && ($origins[$property] ?? null) === $scope;
        $owner = $isPrivate ? $lexical : $host;
        $visibility = $owner['properties'];
        if (! $isPrivate && ($visibility[$property] ?? null) === self::PRIVATE_VISIBILITY) {
            return null;
        }

        $blocked = $owner['blockedReads'];
        if ($blocked[$property] ?? false) {
            return null;
        }

        $types = $owner['propertyTypes'];

        return $types[$property] ?? null;
    }

    /**
     * Return the stable rule identifier.
     */
    public function id(): string
    {
        return 'max_delegation_depth';
    }

    /**
     * Request compact direct-call facts for the project graph.
     */
    public function requiredAnalyses(): array
    {
        return ['classBehavior'];
    }
}
