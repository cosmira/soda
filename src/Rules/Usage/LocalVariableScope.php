<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use PhpParser\Node;
use PhpParser\Node\Expr;

/** @internal */
trait LocalVariableScope
{
    /**
     * Nested callables expose only their captures to the enclosing scope.
     *
     * @param array<array-key, mixed> $nodes
     *
     * @return list<Node>
     */
    private static function localNodes(array $nodes): array
    {
        $local = [];
        foreach ($nodes as $node) {
            if (is_array($node)) {
                array_push($local, ...self::localNodes($node));

                continue;
            }

            if (! $node instanceof Node) {
                continue;
            }

            $local[] = $node;
            $children = match (true) {
                $node instanceof Expr\ArrowFunction                                      => self::arrowCaptures($node),
                $node instanceof Expr\Closure                                            => $node->uses,
                $node instanceof Node\FunctionLike, $node instanceof Node\Stmt\ClassLike => [],
                default                                                                  => self::localNodes(get_object_vars($node)),
            };
            array_push($local, ...$children);
        }

        return $local;
    }

    /**
     * Arrow parameters shadow outer names even inside nested captures.
     *
     * @return list<Node\ClosureUse>
     */
    private static function arrowCaptures(Expr\ArrowFunction $arrow): array
    {
        $parameters = [];
        foreach ($arrow->params as $param) {
            if (! $param->var instanceof Expr\Variable) {
                continue;
            }

            $parameters[] = $param->var->name;
        }

        $captures = [];
        foreach (self::localNodes([$arrow->expr]) as $node) {
            $variable = self::capturedVariable($node) ?? $node;
            if ($variable instanceof Expr\Variable && ! in_array($variable->name, $parameters, true)) {
                $captures[] = new Node\ClosureUse($variable);
            }
        }

        return $captures;
    }

    /**
     * A capture reads the enclosing binding when the closure is created.
     */
    private static function capturedVariable(Node $node): ?Expr\Variable
    {
        return $node instanceof Node\ClosureUse ? $node->var : null;
    }

    /**
     * Reference parameters and captures can expose writes outside the current call.
     *
     * @param list<Node>   $nodes
     * @param list<string> $names
     */
    private static function hasReference(array $nodes, array $names): bool
    {
        foreach ($nodes as $node) {
            if (! $node instanceof Node\Param && ! $node instanceof Node\ClosureUse) {
                continue;
            }

            if ($node->byRef && $node->var instanceof Expr\Variable && in_array($node->var->name, $names, true)) {
                return true;
            }
        }

        return false;
    }
}
