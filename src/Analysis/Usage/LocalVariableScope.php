<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Usage;

use Cosmira\Soda\Analysis\CallableIdentity;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/** @internal */
trait LocalVariableScope
{
    /**
     * Writes to these bindings remain observable outside the current callable.
     */
    private const SUPERGLOBALS = ['GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE', '_SESSION', '_REQUEST', '_ENV'];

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
                $node instanceof Node\FunctionLike, $node instanceof Stmt\ClassLike      => [],
                default                                                                  => self::localNodes(get_object_vars($node)),
            };
            array_push($local, ...$children);
        }

        return $local;
    }

    /**
     * Nested assignments affect the caller only through shared bindings.
     *
     * @param Node[]       $nodes
     * @param list<string> $names
     */
    private static function hasLocalWrite(array $nodes, array $names, int $before = PHP_INT_MAX): bool
    {
        foreach (self::localNodes($nodes) as $node) {
            if ($node->getStartFilePos() >= $before) {
                continue;
            }

            if (self::hasReference([$node], $names)) {
                return true;
            }

            foreach ($names as $name) {
                if (VariableMutation::isMutationOf($node, $name)) {
                    return true;
                }
            }
        }

        return false;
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
     * Creating a callable does not write variables into the current scope.
     *
     * @phpstan-assert-if-true Expr\FuncCall $node
     */
    private static function isExtract(Node $node): bool
    {
        return $node instanceof Expr\FuncCall && ! $node->name instanceof Expr
            && $node->name->toLowerString() === 'extract' && CallableIdentity::isInvocation($node);
    }

    /**
     * Included code and extract flags can introduce references without a variable node.
     */
    private static function canImportReferences(Node $node): bool
    {
        if (in_array($node->getType(), ['Expr_Include', 'Expr_Eval'], true)) {
            return true;
        }

        if (! self::isExtract($node)) {
            return false;
        }

        $args = $node->getArgs();

        return count($args) > 1 || array_filter($args, static fn (Node\Arg $arg): bool => $arg->unpack) !== [];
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

    /**
     * A returned local result and its direct aliases preserve the underlying operation.
     *
     * @param array<array-key, Stmt> $statements
     */
    private static function returnedExpression(?Expr $expression, array &$statements): ?Expr
    {
        $returned = $expression;
        while ($returned instanceof Expr\Variable && $statements !== []) {
            $value = self::assignedValue(end($statements), $returned);
            if (! $value instanceof Expr) {
                break;
            }

            array_pop($statements);
            $returned = $value;
        }

        return $returned;
    }

    /**
     * Match only a direct assignment to the same local variable.
     */
    private static function assignedValue(Node $statement, Expr\Variable $variable): ?Expr
    {
        $assignment = $statement instanceof Stmt\Expression ? $statement->expr : null;

        return $assignment instanceof Expr\Assign && self::localName($assignment->var) === $variable->name ? $assignment->expr : null;
    }

    /**
     * Only direct local variables and ordinary arguments preserve a single binding.
     */
    private static function localName(Expr|Node\Arg $node): ?string
    {
        if ($node instanceof Node\Arg && ($node->unpack || $node->byRef)) {
            return null;
        }

        $variable = $node instanceof Node\Arg ? $node->value : $node;
        if (! $variable instanceof Expr\Variable || ! is_string($variable->name)) {
            return null;
        }

        return $variable->name === 'this' || in_array($variable->name, self::SUPERGLOBALS, true) ? null : $variable->name;
    }

    /**
     * A copy keeps its original input even after the source variable is rebound.
     *
     * @param array<array-key, Stmt> $statements
     * @param array<string, string>  $origins
     *
     * @return array<string, string>|null
     */
    private static function aliases(array $statements, array $origins): ?array
    {
        foreach ($statements as $statement) {
            if (! $statement instanceof Stmt\Expression || ! $statement->expr instanceof Expr\Assign) {
                return null;
            }

            $assignment = $statement->expr;
            $target = self::localName($assignment->var);
            $source = self::localName($assignment->expr);
            if ($target === null || $source === null || ! array_key_exists($source, $origins)) {
                return null;
            }

            $origins[$target] = $origins[$source];
        }

        return $origins;
    }
}
