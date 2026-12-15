<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

/**
 * Tarjan's linear-time partition of a directed graph.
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
     * Nodes awaiting assignment to a component.
     *
     * @var list<string>
     */
    private array $stack = [];

    /**
     * Membership of the pending component stack.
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
     * Next discovery index.
     */
    private int $next = 0;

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
        $this->stack = [];
        $this->active = [];
        $this->components = [];
        $this->next = 0;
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
        $parents = [$start => null];
        $queue = [$start];
        $index = 0;
        while (array_key_exists($index, $queue)) {
            $node = $queue[$index++];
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
        }

        throw new \LogicException('A strongly connected module component must contain a cycle.');
    }

    /**
     * Reconstruct actual graph edges, then repeat the starting module to close the cycle.
     *
     * @param array<string, string|null> $parents
     *
     * @return non-empty-list<string>
     */
    private static function closePath(array $parents, string $node, string $start): array
    {
        $path = [$start];
        $current = $node;
        while ($current !== $start) {
            $path[] = $current;
            $current = $parents[$current];
        }

        $path[] = $start;

        return array_reverse($path);
    }

    /**
     * Visit outgoing edges, then remove a completed strongly connected component from the stack.
     *
     * @param array<string, list<string>> $graph
     */
    private function visit(string $node, array $graph): int
    {
        $discovered = $this->next++;
        $this->indices[$node] = $discovered;
        $low = $discovered;
        $this->stack[] = $node;
        $this->active[$node] = true;
        foreach ($graph[$node] ?? [] as $target) {
            if (! array_key_exists($target, $this->indices)) {
                $low = min($low, $this->visit($target, $graph));

                continue;
            }

            if (array_key_exists($target, $this->active)) {
                $low = min($low, $this->indices[$target]);
            }
        }

        if ($low === $discovered) {
            $this->closeComponent($node);
        }

        return $low;
    }

    /**
     * Pop the completed strongly connected component rooted at this node from the stack.
     */
    private function closeComponent(string $root): void
    {
        $component = [];
        do {
            $member = array_pop($this->stack);
            unset($this->active[$member]);
            $component[] = $member;
        } while ($member !== $root);

        sort($component);
        $this->components[] = $component;
    }
}
