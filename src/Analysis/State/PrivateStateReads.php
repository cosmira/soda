<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\State;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Collects lexical private-state reads with conservative receiver flow across branches.
 */
final class PrivateStateReads
{
    /**
     * Start a lexical scope with its own receiver map; no syntax escapes this analysis.
     *
     * @param array<Node>         $nodes
     * @param array<string, bool> $receivers
     *
     * @return array<string, true>
     */
    public function collect(array $nodes, string $owner, array $receivers = ['this' => true]): array
    {
        return $this->branch($nodes, $owner, $receivers)['reads'];
    }

    /**
     * Assignments evaluate the old receiver on their right before changing the target identity.
     *
     * @param array<string, bool> $receivers
     *
     * @return array<string, true>
     */
    private function node(Node $node, string $owner, array &$receivers): array
    {
        if ($node instanceof Node\FunctionLike) {
            $scope = StateReceivers::callableReceivers($node, $owner, $receivers);

            return $this->children($node, $owner, $scope);
        }

        if ($node instanceof Stmt\Expression) {
            return $this->node($node->expr, $owner, $receivers);
        }

        if ($node instanceof Expr\Assign && $node->var instanceof Expr\Variable && is_string($node->var->name)) {
            $isReceiver = StateReceivers::isReceiver($node->expr, $owner, $receivers);
            $reads = $this->node($node->expr, $owner, $receivers);
            $receivers[$node->var->name] = $isReceiver;

            return $reads;
        }

        return $this->children($node, $owner, $receivers);
    }

    /**
     * Collect the current access and join receiver effects from conditional child paths.
     *
     * @param array<string, bool> $receivers
     *
     * @return array<string, true>
     */
    private function children(Node $node, string $owner, array &$receivers): array
    {
        $member = $node instanceof Expr\Cast\Array_ && StateReceivers::isReceiver($node->expr, $owner, $receivers)
            ? 'property'
            : PrivateStateAccess::member($node, $owner, $receivers);
        $reads = $member === null ? [] : [$member => true];
        $keys = array_fill_keys($node->getSubNodeNames(), null);
        $fields = array_replace($keys, array_intersect_key(get_object_vars($node), $keys));
        $groups = array_map(
            static fn (mixed $value): array => array_filter(is_array($value) ? $value : [$value], static fn (mixed $child): bool => $child instanceof Node),
            $fields,
        );

        foreach ($groups as $children) {
            $effects = $this->branch($children, $owner, $receivers);
            $reads += $effects['reads'];
            $receivers = array_replace($receivers, array_filter($effects['receivers']));
        }

        return $reads;
    }

    /**
     * A branch may establish a same-class alias; retain that possible receiver for later reads.
     *
     * @param array<Node>         $nodes
     * @param array<string, bool> $receivers
     *
     * @return array{reads: array<string, true>, receivers: array<string, bool>}
     */
    private function branch(array $nodes, string $owner, array $receivers): array
    {
        $reads = [];
        foreach ($nodes as $node) {
            if ($node instanceof Stmt\ClassLike || $node instanceof Stmt\Function_) {
                continue;
            }

            $reads += $this->node($node, $owner, $receivers);
        }

        return ['reads' => $reads, 'receivers' => $receivers];
    }
}
