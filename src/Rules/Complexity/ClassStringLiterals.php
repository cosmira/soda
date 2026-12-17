<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;

/**
 * Collects expression string literals owned by one class-like declaration.
 *
 * @internal
 */
final class ClassStringLiterals extends NodeVisitorAbstract
{
    /**
     * Literal occurrences grouped by exact decoded bytes.
     *
     * @var array<string, array{value: string, lines: list<int>}>
     */
    private array $groups = [];

    /**
     * Nested offsets visit the innermost key first, so pending exclusions form a stack.
     *
     * @var list<Node>
     */
    private array $excluded = [];

    /**
     * Keep data-shape keys outside the ordinary repeated-value policy.
     */
    public function __construct(
        /**
         * Include literal array keys in the strict repeated-expression policy.
         */
        private readonly bool $includeArrayKeys = false,
    ) {}

    /**
     * Scan class behavior while excluding nested classes and declarative defaults.
     *
     * @return list<array{value: string, lines: list<int>}>
     */
    public function collect(Stmt\ClassLike $class): array
    {
        $this->groups = [];
        $this->excluded = [];
        (new NodeTraverser($this))->traverse($class->stmts);

        return array_values($this->groups);
    }

    /**
     * Count full constant strings, preserving expression-level closures and excluding metadata.
     */
    public function enterNode(Node $node): ?int
    {
        if (end($this->excluded) === $node) {
            array_pop($this->excluded);

            return NodeVisitor::DONT_TRAVERSE_CHILDREN;
        }

        if ($this->isExcluded($node)) {
            return NodeVisitor::DONT_TRAVERSE_CHILDREN;
        }

        $excluded = $this->excludedChild($node);
        if ($excluded instanceof Node) {
            $this->excluded[] = $excluded;
        }

        if ($node instanceof Node\Scalar\String_) {
            $key = 'literal:'.$node->value;
            $this->groups[$key] ??= ['value' => $node->value, 'lines' => []];
            $group = &$this->groups[$key];
            $group['lines'][] = $node->getStartLine();
        }

        return null;
    }

    /**
     * A promoted parameter can contain executable hooks. A computed key can contain ordinary values.
     */
    private function excludedChild(Node $node): ?Node
    {
        if ($node instanceof Node\Param) {
            return $node->default;
        }

        $key = match (true) {
            $node instanceof Node\ArrayItem          => $node->key,
            $node instanceof Node\Expr\ArrayDimFetch => $node->dim,
            default                                  => null,
        };

        return ! $this->includeArrayKeys && $key instanceof Node\Scalar\String_ ? $key : null;
    }

    /**
     * Recognize independently owned declarations, defaults and interpolated text.
     */
    private function isExcluded(Node $node): bool
    {
        return $node instanceof Stmt\ClassLike || $node instanceof Stmt\Function_
            || $node instanceof Stmt\ClassConst || $node instanceof Node\PropertyItem
            || $node instanceof Stmt\EnumCase
            || $node instanceof Node\Attribute || $node instanceof Node\Scalar\InterpolatedString;
    }
}
