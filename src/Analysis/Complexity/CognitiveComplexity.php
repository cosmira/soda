<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Complexity;

use Cosmira\Soda\Analysis\CallableIdentity;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Soda PHP cognitive v1: independent callable scopes with explainable increments.
 *
 * @phpstan-type CognitiveRow array{name: string, line: int, cognitive_complexity: int, cognitive_contributions: list<array{line: int, increment: int, reason: string}>}
 */
final class CognitiveComplexity
{
    use CognitiveControlFlow;

    /**
     * Contributions belong to the current callable only and retain no AST nodes.
     *
     * @var list<array{line: int, increment: int, reason: string}>
     */
    private array $contributions = [];

    /**
     * The current resolved callable name is used for syntactic direct recursion.
     */
    private string $name = '';

    /**
     * A callable incurs one direct-recursion point regardless of call-site count.
     */
    private bool $recursive = false;

    /**
     * Calculate each callable independently, including closures and anonymous methods.
     *
     * @param list<Node> $nodes
     *
     * @return array<string, CognitiveRow>
     */
    public function collect(array $nodes): array
    {
        $result = [];
        $callables = (new NodeFinder)->findInstanceOf($nodes, FunctionLike::class);
        foreach ($callables as $callable) {
            $this->name = CallableIdentity::name($callable);
            $this->contributions = [];
            $this->recursive = false;
            $this->scanBody($callable);

            $key = CallableIdentity::metricKey($callable, $this->name, $result);
            $result[$key] = [
                'name'                    => $this->name, 'line' => $callable->getStartLine(),
                'cognitive_complexity'    => array_sum(array_column($this->contributions, 'increment')),
                'cognitive_contributions' => $this->contributions,
            ];
        }

        return $result;
    }

    /**
     * Explain the exact source of each point without retaining the syntax tree.
     */
    private function record(Node $node, int $increment, string $reason): void
    {
        $this->contributions[] = ['line' => $node->getStartLine(), 'increment' => $increment, 'reason' => $reason];
    }

    /**
     * Walk executable syntax while preserving independent nested callable boundaries.
     */
    private function scan(Node $node, int $depth): void
    {
        $isBoundary = $node instanceof FunctionLike || $node instanceof Stmt\ClassLike;
        if ($isBoundary) {
            return;
        }

        if ($node instanceof Stmt\If_) {
            $this->scanIf($node, $depth);

            return;
        }

        $isBoolean = $this->operator($node) !== null;
        if ($isBoolean) {
            $this->scanBoolean($node, $depth);

            return;
        }

        $increment = $this->structuralIncrement($node, $depth);
        if ($increment > 0) {
            $this->record($node, $increment, $node->getType());
        }

        $this->recordJump($node);
        $this->recordRecursion($node);
        $bodyDepth = $increment > 0 ? $depth + 1 : $depth;
        $this->scanChildren($node, $depth, $bodyDepth);
    }

    /**
     * Score headers at the current depth and executable branch bodies at their nested depth.
     */
    private function scanChildren(Node $node, int $depth, int $bodyDepth): void
    {
        $keys = array_fill_keys($node->getSubNodeNames(), null);
        $fields = array_replace($keys, array_intersect_key(get_object_vars($node), $keys));
        $groups = array_map(
            static fn (mixed $value): array => array_filter(is_array($value) ? $value : [$value], static fn (mixed $child): bool => $child instanceof Node),
            $fields,
        );

        foreach ($groups as $field => $children) {
            $childDepth = in_array($field, ['stmts', 'cases', 'arms', 'if', 'else'], true) ? $bodyDepth : $depth;
            foreach ($children as $child) {
                $this->scan($child, $childDepth);
            }
        }
    }

    /**
     * Add one recursion contribution per callable, rather than one per call site.
     */
    private function recordRecursion(Node $node): void
    {
        if ($this->recursive || ! CallableIdentity::isInvocation($node) || ! $this->isDirectCall($node)) {
            return;
        }

        $this->record($node, 1, 'syntactic direct recursion');
        $this->recursive = true;
    }

    /**
     * Resolve named functions and literal self/this calls without guessing dynamic targets.
     */
    private function isDirectCall(Node $node): bool
    {
        $isFunction = $node instanceof Expr\FuncCall && $node->name instanceof Node\Name;
        if ($isFunction) {
            return strtolower(CallableIdentity::name($node)) === strtolower($this->name);
        }

        $calledMethod = $this->localMethodName($node);
        if ($calledMethod === null) {
            return false;
        }

        $separator = strrpos($this->name, '::');

        return $separator !== false && strtolower(substr($this->name, $separator + 2)) === $calledMethod;
    }

    /**
     * Accept literal this/self receivers and literal method names only.
     */
    private function localMethodName(Node $node): ?string
    {
        $name = match (true) {
            $node instanceof Expr\MethodCall, $node instanceof Expr\NullsafeMethodCall => $this->isLocalReceiver($node->var) ? $node->name : null,
            $node instanceof Expr\StaticCall                                           => $this->isLocalReceiver($node->class) ? $node->name : null,
            default                                                                    => null,
        };

        return match (true) {
            $name instanceof Node\Identifier     => $name->toLowerString(),
            $name instanceof Node\Scalar\String_ => strtolower($name->value),
            default                              => null,
        };
    }

    /**
     * A literal variable name can name the same receiver as $this.
     */
    private function isLocalReceiver(Node $receiver): bool
    {
        if ($receiver instanceof Node\Name) {
            return $receiver->toLowerString() === 'self';
        }

        if (! $receiver instanceof Expr\Variable) {
            return false;
        }

        $name = $receiver->name instanceof Node\Scalar\String_ ? $receiver->name->value : $receiver->name;

        return $name === 'this';
    }
}
