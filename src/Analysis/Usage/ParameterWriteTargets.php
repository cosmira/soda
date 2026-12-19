<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Usage;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Extracts direct binding writes without treating array offsets or object state as rebinding.
 *
 * @internal
 */
final class ParameterWriteTargets
{
    /**
     * Output-only slots by zero-based position and PHP argument name.
     */
    private const OUTPUTS = [
        'preg_match'                  => [2, 'matches'],
        'preg_match_all'              => [2, 'matches'],
        'similar_text'                => [2, 'percent'],
        'parse_str'                   => [1, 'result'],
        'str_replace'                 => [3, 'count'],
        'str_ireplace'                => [3, 'count'],
        'preg_replace'                => [4, 'count'],
        'preg_filter'                 => [4, 'count'],
        'preg_replace_callback'       => [4, 'count'],
        'preg_replace_callback_array' => [3, 'count'],
    ];

    /**
     * Select explicit writes and output arguments of resolved native functions.
     *
     * @return list<Node>
     */
    public static function from(Node $node): array
    {
        $assignment = self::assignment($node);
        if ($assignment instanceof Expr) {
            return [$assignment->var];
        }

        $isUpdate = in_array($node->getType(), ['Expr_PreInc', 'Expr_PostInc', 'Expr_PreDec', 'Expr_PostDec'], true);
        if ($isUpdate && property_exists($node, 'var') && $node->var instanceof Node) {
            return [$node->var];
        }

        return $node instanceof Expr\FuncCall ? self::outputs($node) : self::declarationBindings($node);
    }

    /**
     * Assignment nodes expose both the destination and the value being assigned.
     *
     * @return Expr\Assign|Expr\AssignRef|Expr\AssignOp|null
     */
    public static function assignment(Node $node): ?Expr
    {
        return AssignmentSyntax::isAssignment($node) ? $node : null;
    }

    /**
     * A namespaced fallback can resolve to user code. Only resolved native calls prove a write.
     *
     * @return list<Expr>
     */
    private static function outputs(Expr\FuncCall $call): array
    {
        $name = ParameterRead::functionName($call);
        if (! $name instanceof Node\Name || ! $name->isFullyQualified()) {
            return [];
        }

        $slot = self::OUTPUTS[$name->toLowerString()] ?? null;
        if ($slot === null) {
            return [];
        }

        foreach (array_values($call->getArgs()) as $index => $argument) {
            if ($argument->unpack) {
                continue;
            }

            if (in_array($argument->name?->toString() ?? $index, $slot, true)) {
                return [$argument->value];
            }
        }

        return [];
    }

    /**
     * Select bindings introduced by statements rather than assignment expressions.
     *
     * @return list<Node>
     */
    private static function declarationBindings(Node $node): array
    {
        return match (true) {
            $node instanceof Stmt\Unset_, $node instanceof Stmt\Global_ => array_values($node->vars),
            $node instanceof Stmt\Static_                               => array_column($node->vars, 'var'),
            $node instanceof Stmt\Foreach_                              => array_values(array_filter([$node->keyVar, $node->valueVar])),
            $node instanceof Stmt\Catch_                                => $node->var instanceof Expr\Variable ? [$node->var] : [],
            default                                                     => [],
        };
    }

    /**
     * Flatten destructuring targets and retain variable lines for diagnostics.
     *
     * @return array<string, int>
     */
    public static function bindings(Node $node): array
    {
        if ($node instanceof Expr\Variable) {
            $name = $node->name instanceof Node\Scalar\String_ ? $node->name->value : $node->name;

            return is_string($name) ? [$name => $node->getStartLine()] : [];
        }

        if (! $node instanceof Expr\List_ && ! $node instanceof Expr\Array_) {
            return [];
        }

        $bindings = [];
        foreach ($node->items as $item) {
            if ($item === null) {
                continue;
            }

            $bindings += self::bindings($item->value);
        }

        return $bindings;
    }
}
