<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Design;

use Cosmira\Soda\Analysis\Design\OwnerStateEvidence;

/**
 * Groups proved local relationships without interpreting components as responsibilities.
 *
 * @phpstan-import-type OwnerMethod from OwnerStateEvidence
 * @phpstan-import-type OwnerType from OwnerStateEvidence
 *
 * @phpstan-type Group array<string, OwnerMethod>
 * @phpstan-type Concern array{owner: string, fields: list<string>, rows: list<array{name: string, file: string, line: int}>}
 *
 * @internal
 */
trait OwnerGroups
{
    /**
     * Return groups only when all declared instance relationships are known.
     *
     * @param OwnerType $type
     *
     * @return list<Group>
     */
    private function groups(array $type): array
    {
        $remaining = $this->ownerEdges($type);
        if ($remaining === null) {
            return [];
        }

        $methods = $type['methods'];
        $groups = [];
        while ($remaining !== []) {
            $pending = [array_key_first($remaining)];
            $members = [];
            while ($pending !== []) {
                $name = array_pop($pending);
                $neighbors = $remaining[$name] ?? null;
                if ($neighbors === null) {
                    continue;
                }

                unset($remaining[$name]);
                $members[$name] = true;
                array_push($pending, ...array_keys($neighbors));
            }

            $groups[] = array_intersect_key($methods, $members);
        }

        return $groups;
    }

    /**
     * Prove connections through shared fields and resolved direct local calls.
     *
     * @param OwnerType $type
     *
     * @return array<string, array<string, true>>|null
     */
    private function ownerEdges(array $type): ?array
    {
        if (! $type['eligible']) {
            return null;
        }

        $methods = $type['methods'];
        $firstReader = [];
        $edges = array_fill_keys(array_keys($methods), []);
        foreach ($methods as $name => $method) {
            if ($method['unknown'] || $method['static']) {
                return null;
            }

            foreach ($method['calls'] as $target) {
                if (! array_key_exists($target, $methods)) {
                    return null;
                }

                $edges[$name] += [$target => true];
                $edges[$target] += [$name => true];
            }

            // One link to the first reader connects every method sharing this field.
            foreach ($method['fields'] as $field) {
                $firstReader[$field] ??= $name;
                $first = $firstReader[$field];
                $edges[$name] += [$first => true];
                $edges[$first] += [$name => true];
            }
        }

        return $edges;
    }

    /**
     * Require state-changing behavior and a decision, not a group of trivial accessors.
     *
     * @param Group $methods
     */
    private function isConcern(array $methods, int $minimum): bool
    {
        $writes = false;
        $decisions = 0;
        $public = 0;
        foreach ($methods as $method) {
            $writes = $writes || $method['writes'] !== [];
            $decisions += (int) $method['meaningful'];
            $public += (int) $method['public'];
            if ($method['foreign'] !== []) {
                return false;
            }
        }

        return count($methods) >= $minimum && $writes && $decisions > 0 && $public >= 2;
    }

    /**
     * Preserve all participating member locations and required owner fields.
     *
     * @param OwnerType&array{file: string, ...} $type
     * @param Group                              $methods
     *
     * @return Concern
     */
    private function concernEvidence(array $type, array $methods): array
    {
        $fields = [];
        $rows = [];
        foreach ($methods as $method) {
            array_push($fields, ...$method['fields']);
            $rows[] = ['name' => $type['name'].'::'.$method['name'].'()', 'file' => $type['file'], 'line' => $method['line']];
        }

        $fields = array_values(array_unique($fields));
        sort($fields);

        return ['owner' => $type['name'], 'fields' => $fields, 'rows' => $rows];
    }
}
