<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use Cosmira\Soda\Analysis\Complexity\StatementLists;
use Cosmira\Soda\Analysis\Usage\LocalReturns;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Recognizes one operation with unchanged inputs, including disposable local aliases.
 */
final class ForwardedCall
{
    use LocalReturns;

    /**
     * Return a normalized copy while preserving the source AST and parameter binding.
     */
    public function of(Stmt\ClassMethod $method): Expr\MethodCall|Expr\StaticCall|null
    {
        if ($method->byRef) {
            return null;
        }

        $statements = StatementLists::executable($method->stmts ?? []);
        $last = array_pop($statements);
        $expression = $last instanceof Stmt\Return_ || $last instanceof Stmt\Expression ? $last->expr : null;
        $expression = self::returnedExpression($expression, $statements);
        if (! $expression instanceof Expr\MethodCall && ! $expression instanceof Expr\StaticCall) {
            return null;
        }

        $arguments = $this->arguments($method->params, $expression->args, $statements);
        if ($arguments === null) {
            return null;
        }

        $call = clone $expression;
        $call->args = $arguments;
        $call->name = $this->identifier($call->name);
        if ($call instanceof Expr\MethodCall && $call->var instanceof Expr\PropertyFetch) {
            $call->var = clone $call->var;
            $call->var->name = $this->identifier($call->var->name);
        }

        return $call;
    }

    /**
     * Only literal names that can appear in a declaration identify a fixed member.
     */
    private function identifier(Node\Identifier|Expr $name): Node\Identifier|Expr
    {
        if ($name instanceof Node\Scalar\String_ && preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/D', $name->value)) {
            return new Node\Identifier($name->value, $name->getAttributes());
        }

        return $name;
    }

    /**
     * Promotion writes a property before the body runs. References and variadics change binding.
     *
     * @param array<array-key, Node\Param> $parameters
     *
     * @return array<string, string>|null
     */
    private function inputs(array $parameters): ?array
    {
        $inputs = [];
        foreach ($parameters as $parameter) {
            if ($parameter->isPromoted() || $parameter->byRef || $parameter->variadic) {
                return null;
            }

            $name = self::localName($parameter->var);
            if ($name === null || array_key_exists($name, $inputs)) {
                return null;
            }

            $inputs[$name] = $name;
        }

        return $inputs;
    }

    /**
     * Compare positions in iteration order, independent of the original AST array keys.
     *
     * @param array<array-key, Node\Param> $parameters
     * @param array<array-key, Node>       $arguments
     * @param array<array-key, Stmt>       $statements
     *
     * @return list<Node\Arg>|null
     */
    private function arguments(array $parameters, array $arguments, array $statements): ?array
    {
        $inputs = $this->inputs($parameters);
        if ($inputs === null || count($inputs) !== count($arguments)) {
            return null;
        }

        $origins = self::aliases($statements, $inputs);
        if ($origins === null) {
            return null;
        }

        $ordered = array_values($arguments);
        $normalized = [];
        foreach (array_values($inputs) as $position => $expected) {
            $argument = $ordered[$position] ?? null;
            if (! $argument instanceof Node\Arg) {
                return null;
            }

            $name = self::localName($argument);
            if ($name === null || ($origins[$name] ?? null) !== $expected) {
                return null;
            }

            $copy = clone $argument;
            $copy->value = new Expr\Variable($expected);
            $normalized[] = $copy;
        }

        return $normalized;
    }

    /**
     * Require unchanged arguments and a single direct call; policy or conversion ends a chain.
     */
    public function target(Stmt\ClassMethod $method): ?string
    {
        $call = $this->of($method);
        if ($call === null || ! $call->name instanceof Node\Identifier) {
            return null;
        }

        $name = $call->name->toLowerString();
        $receiver = $this->receiver($call);

        return $receiver === null ? null : $receiver.'::'.$name;
    }

    /**
     * Distinguish the lexical static receiver from a virtual instance dependency.
     */
    private function receiver(Expr\MethodCall|Expr\StaticCall $call): ?string
    {
        if ($call instanceof Expr\StaticCall) {
            return $this->staticReceiver($call);
        }

        if ($call->var instanceof Expr\Variable && $call->var->name === 'this') {
            return '@self';
        }

        $property = $call->var;
        $isDirectProperty = $property instanceof Expr\PropertyFetch && $property->var instanceof Expr\Variable;
        if (! $isDirectProperty || $property->var->name !== 'this' || ! $property->name instanceof Node\Identifier) {
            return null;
        }

        return '@property:'.$property->name->toString();
    }

    /**
     * Keep relative class names symbolic until the full inheritance graph is available.
     */
    private function staticReceiver(Expr\StaticCall $call): ?string
    {
        if (! $call->class instanceof Node\Name) {
            return null;
        }

        $class = ClassFactsExtractor::resolvedName($call->class)->toLowerString();

        return match ($class) {
            'self'  => '@scope', 'static' => '@static', 'parent' => '@parent',
            default => $class,
        };
    }
}
