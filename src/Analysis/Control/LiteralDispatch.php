<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Control;

use Cosmira\Soda\Analysis\ClassFactsExtractor;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Normalizes literal alternatives without evaluating the selected expression.
 *
 * @phpstan-type Dispatch array{Expr, array<array-key, array{?Expr, Node[]}>}
 */
final class LiteralDispatch
{
    /**
     * Normalize switch, match and equality-based if chains without evaluating expressions.
     *
     * @return ($node is Stmt\Switch_|Expr\Match_ ? Dispatch : Dispatch|null)
     */
    public function of(Node $node): ?array
    {
        if ($node instanceof Stmt\Switch_) {
            return [$node->cond, array_map(static fn (Stmt\Case_ $case): array => [$case->cond, $case->stmts], $node->cases)];
        }

        if ($node instanceof Expr\Match_) {
            $arms = [];
            foreach ($node->arms as $arm) {
                foreach ($arm->conds ?? [null] as $condition) {
                    $arms[] = [$condition, [$arm->body]];
                }
            }

            return [$node->cond, $arms];
        }

        if ($node instanceof Expr\Ternary && $node->if instanceof Expr) {
            return $this->choice($node->cond, [$node->if], [$node->else]);
        }

        return $node instanceof Stmt\If_ ? $this->ifChain($node) : null;
    }

    /**
     * Inequality swaps the literal and default branches only for a two-way choice.
     *
     * @param Node[] $yes
     * @param Node[] $no
     *
     * @return Dispatch|null
     */
    private function choice(Expr $condition, array $yes, array $no): ?array
    {
        $comparison = $this->comparison($condition);
        if ($comparison === null) {
            return null;
        }

        [$selector, $literal, $inverted] = $comparison;

        return [$selector, [[$literal, $inverted ? $no : $yes], [null, $inverted ? $yes : $no]]];
    }

    /**
     * Every equality arm must select the same unmodified variable.
     *
     * @return Dispatch|null
     */
    private function ifChain(Stmt\If_ $node): ?array
    {
        $defaultStatements = $node->else?->stmts;
        if ($node->elseifs === [] && $defaultStatements !== null) {
            return $this->choice($node->cond, $node->stmts, $defaultStatements);
        }

        $selector = null;
        $arms = [];
        foreach ([$node, ...$node->elseifs] as $branch) {
            $comparison = $this->comparison($branch->cond);
            if ($comparison === null) {
                return null;
            }

            [$left, $right, $inverted] = $comparison;
            if ($inverted || ($selector !== null && $this->selectorName($selector) !== $this->selectorName($left))) {
                return null;
            }

            $selector = $left;
            $arms[] = [$right, $branch->stmts];
        }

        if ($defaultStatements !== null) {
            $arms[] = [null, $defaultStatements];
        }

        return [$selector, $arms];
    }

    /**
     * Normalize both operand orders and retain the polarity of the comparison.
     *
     * @return array{Expr\Variable, Expr, bool}|null
     */
    private function comparison(Expr $condition): ?array
    {
        if (! $condition instanceof Expr\BinaryOp || ! in_array($condition->getOperatorSigil(), ['==', '===', '!=', '!=='], true)) {
            return null;
        }

        $left = $condition->left;
        $right = $condition->right;
        if ($this->literal($left) !== null) {
            [$left, $right] = [$right, $left];
        }

        if (! $left instanceof Expr\Variable || $this->selectorName($left) === null || $this->literal($right) === null) {
            return null;
        }

        return [$left, $right, str_starts_with($condition->getOperatorSigil(), '!')];
    }

    /**
     * Compare the binding itself, not the identity of two literal name nodes.
     */
    private function selectorName(Expr\Variable $variable): ?string
    {
        $name = $variable->name instanceof Node\Scalar\String_ ? $variable->name->value : $variable->name;

        return is_string($name) ? $name : null;
    }

    /**
     * Preserve case, scalar type and enum/constant identity in dispatch values.
     */
    public function literal(?Node $node): ?string
    {
        if ($node instanceof Node\Scalar\String_ || $node instanceof Node\Scalar\Int_) {
            return serialize([$node->getType(), $node->value]);
        }

        if ($node instanceof Expr\ClassConstFetch) {
            return $this->classConstant($node);
        }

        if ($node instanceof Expr\ConstFetch) {
            $constant = ClassFactsExtractor::resolvedName($node->name);
            $name = $constant->toLowerString();

            return ! $constant->isRelative() && in_array($name, ['true', 'false', 'null'], true)
                ? $name
                : serialize(['constant', $constant->toCodeString(), (string) $constant->getAttribute('namespacedName')]);
        }

        return null;
    }

    /**
     * Foo::class preserves the spelling of Foo, while Foo::Open looks up the class case-insensitively.
     */
    private function classConstant(Expr\ClassConstFetch $node): ?string
    {
        if ($node->class instanceof Expr || ! $node->name instanceof Node\Identifier) {
            return null;
        }

        $class = ClassFactsExtractor::resolvedName($node->class);
        if ($node->name->toLowerString() === 'class') {
            $name = $class->isSpecialClassName() ? $class->toLowerString() : $class->toCodeString();

            return $name.'::class';
        }

        return strtolower($class->toCodeString()).'::'.$node->name->toString();
    }
}
