<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\ParserException;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeVisitorAbstract;

/**
 * One AST walk; checks depend on {@see ListOnlyArrayStrictness}.
 *
 * @internal
 */
final class ListOnlyArrayCollectingVisitor extends NodeVisitorAbstract
{
    /**
     * Source lines containing array access selected by the strictness policy.
     *
     * @var array<int, true>
     */
    private array $byLine = [];

    /**
     * Bind the strictness policy deciding which accesses are recorded.
     *
     * @param ListOnlyArrayStrictness $strictness Selection policy for nested array access.
     */
    public function __construct(
        private readonly ListOnlyArrayStrictness $strictness,
    ) {}

    /**
     * Inspect documented array shapes only under the strict policy.
     *
     * @throws ParserException
     */
    public function enterNode(Node $node): null
    {
        if ($node instanceof ArrayDimFetch) {
            $this->captureArrayDimFetch($node);
        }

        if ($this->strictness === ListOnlyArrayStrictness::Strict) {
            $this->captureDocBlockShape($node);
        }

        return null;
    }

    /**
     * Return distinct nested array-access locations in source line order.
     *
     * @return list<int>
     */
    public function lines(): array
    {
        ksort($this->byLine, SORT_NUMERIC);

        return array_keys($this->byLine);
    }

    /**
     * Capture array dim fetch while visiting the syntax tree.
     */
    private function captureArrayDimFetch(ArrayDimFetch $fetch): void
    {
        if (! $fetch->dim instanceof Expr && $this->strictness === ListOnlyArrayStrictness::Pragmatic) {
            return;
        }

        $isNested = $fetch->var instanceof ArrayDimFetch;
        $isStrictKey = $this->strictness === ListOnlyArrayStrictness::Strict && $fetch->dim instanceof String_;
        if ($isNested || $isStrictKey) {
            $this->remember($fetch->getStartLine());
        }
    }

    /**
     * A failed match cannot establish that the declaration has no array shape.
     *
     * @throws ParserException
     */
    private function captureDocBlockShape(Node $node): void
    {
        $doc = $node->getDocComment();
        if (! $doc instanceof Doc) {
            return;
        }

        $shape = preg_match('/array\s*\{/i', $doc->getText());
        if ($shape === false) {
            throw new ParserException('Cannot parse PHPDoc: '.preg_last_error_msg());
        }

        if ($shape === 1) {
            $this->remember($node->getStartLine());
        }
    }

    /**
     * Remember using the current analysis state.
     */
    private function remember(int $line): void
    {
        if ($line <= 0) {
            return;
        }

        $this->byLine[$line] = true;
    }
}
