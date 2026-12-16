<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

/**
 * Tarjan's linear-time partition of a directed graph.
 *
 * @phpstan-type Frame array{node: string, next: int, index: int, low: int}
 */
final class StronglyConnectedComponents
{
    /**
     * Discovery order for each visited node.
     *
     * @var array<string, int>
     */
    private array $indices = [];

    /**
     * Nodes awaiting assignment to a component, in discovery order.
     *
     * @var array<string, true>
     */
    private array $active = [];

    /**
     * Completed strongly connected components.
     *
     * @var list<non-empty-list<string>>
     */
    private array $components = [];

    /**
     * Find strongly connected graph components after resetting the traversal state.
     *
     * @param array<string, list<string>> $graph
     *
     * @return list<non-empty-list<string>>
     */
    public function collect(array $graph): array
    {
        $this->indices = [];
        $this->active = [];
        $this->components = [];
        foreach (array_keys($graph) as $node) {
            if (array_key_exists($node, $this->indices)) {
                continue;
            }

            $this->visit($node, $graph);
        }

        return $this->components;
    }

    /**
     * Breadth-first search gives a shortest cycle through the component's first module.
     *
     * @param array<string, list<string>> $graph
     * @param non-empty-list<string>      $component
     *
     * @return non-empty-list<string>
     */
    public static function cyclePath(array $graph, array $component): array
    {
        $start = $component[0];
        $members = array_fill_keys($component, true);
        $parents = [$start => $start];
        $queue = [];
        $index = 0;
        $node = $start;
        while ($node !== null) {
            foreach ($graph[$node] ?? [] as $target) {
                if (! array_key_exists($target, $members)) {
                    continue;
                }

                if ($target === $start) {
                    return self::closePath($parents, $node, $start);
                }

                if (! array_key_exists($target, $parents)) {
                    $parents[$target] = $node;
                    $queue[] = $target;
                }
            }

            $node = $queue[$index] ?? null;
            $index++;
        }

        throw new \LogicException('A strongly connected module component must contain a cycle.');
    }

    /**
     * Reconstruct actual graph edges, then repeat the starting module to close the cycle.
     *
     * @param array<string, string> $parents
     *
     * @return non-empty-list<string>
     */
    private static function closePath(array $parents, string $node, string $start): array
    {
        $path = [$start];
        $current = $node;
        while ($current !== $start) {
            $path[] = $current;
            $current = $parents[$current] ?? throw new \LogicException('Missing predecessor in cycle path.');
        }

        return [$start, ...array_reverse($path)];
    }

    /**
     * Each frame resumes a parent at its next edge after the child has finished.
     *
     * @param array<string, list<string>> $graph
     */
    private function visit(string $start, array $graph): void
    {
        $frames = [];
        $frame = $this->discover($start);
        while ($frame !== null) {
            $targets = $graph[$frame['node']] ?? [];
            $target = $targets[$frame['next']] ?? null;
            if ($target === null) {
                $frame = $this->resume(array_pop($frames), $frame);

                continue;
            }

            $frame['next']++;
            $index = $this->indices[$target] ?? null;
            if ($index === null) {
                $frames[] = $frame;
                $frame = $this->discover($target);

                continue;
            }

            if (array_key_exists($target, $this->active)) {
                $frame['low'] = min($frame['low'], $index);
            }
        }
    }

    /**
     * Propagate the lowest reachable index when returning from a child.
     *
     * @param Frame|null $parent
     * @param Frame      $child
     *
     * @return Frame|null
     */
    private function resume(?array $parent, array $child): ?array
    {
        if ($child['low'] === $child['index']) {
            $this->closeComponent($child['node']);
        }

        if ($parent !== null) {
            $parent['low'] = min($parent['low'], $child['low']);
        }

        return $parent;
    }

    /**
     * A new node initially reaches only its own discovery index.
     *
     * @return Frame
     */
    private function discover(string $node): array
    {
        $index = count($this->indices);
        $this->indices[$node] = $index;
        $this->active[$node] = true;

        return ['node' => $node, 'next' => 0, 'index' => $index, 'low' => $index];
    }

    /**
     * Pop the completed strongly connected component rooted at this node from the stack.
     */
    private function closeComponent(string $root): void
    {
        $component = [];
        do {
            $member = array_key_last($this->active) ?? throw new \LogicException('Missing component root.');
            unset($this->active[$member]);
            $component[] = $member;
        } while ($member !== $root);

        sort($component);
        $this->components[] = $component;
    }
}
