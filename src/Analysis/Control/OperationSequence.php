<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Control;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\ClassFactsExtractor;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\PrettyPrinter\Standard;

/**
 * Describes operations performed by a dispatch arm independently of its selected data.
 */
final class OperationSequence
{
    /**
     * Collect operation sequences in an arm; scalar data selection is allowed.
     *
     * @param Node[] $body
     */
    public function encode(array $body): ?string
    {
        $operations = array_filter(array_map($this->operation(...), $body), static fn (?string $operation): bool => $operation !== null);

        return $operations === [] ? null : implode('|', $operations);
    }

    /**
     * Arguments alone cannot identify a dynamic target. Only thrown constructors expose their arguments.
     */
    private function operation(Node $node): ?string
    {
        return match (true) {
            $node instanceof Node\FunctionLike, $node instanceof Stmt\ClassLike => null,
            $node instanceof Expr\CallLike                                      => CallableIdentity::isInvocation($node) ? $this->calledOperation($node) : null,
            $node instanceof Expr\Throw_ && $node->expr instanceof Expr\New_    => $this->encode($this->exceptionArguments($node->expr)),
            default                                                             => $this->encode($this->children($node)),
        };
    }

    /**
     * Formatting a validation message is part of the failure. Its arguments can still do work.
     *
     * @phpstan-assert-if-true Expr\FuncCall $call
     */
    private function isExceptionMessage(Node $call): bool
    {
        if (! $call instanceof Expr\FuncCall || $call->name instanceof Expr || ! CallableIdentity::isInvocation($call)) {
            return false;
        }

        $name = ClassFactsExtractor::resolvedName($call->name);

        return $name->isFullyQualified() && $name->toLowerString() === 'sprintf';
    }

    /**
     * A nullsafe call names the same operation when the receiver exists.
     */
    private function calledOperation(Expr\CallLike $expression): ?string
    {
        if ($expression instanceof Expr\MethodCall || $expression instanceof Expr\NullsafeMethodCall || $expression instanceof Expr\StaticCall) {
            return $this->methodOperation($expression);
        }

        if ($expression instanceof Expr\FuncCall && ! $expression->name instanceof Expr) {
            return 'function:'.ClassFactsExtractor::resolvedName($expression->name)->toLowerString();
        }

        return $expression instanceof Expr\New_ && ! $expression->class instanceof Expr && ! $expression->class instanceof Stmt\ClassLike
            ? 'new:'.ClassFactsExtractor::resolvedName($expression->class)->toLowerString() : null;
    }

    /**
     * Calls on different receivers can identify different operations.
     */
    private function methodOperation(Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $call): ?string
    {
        $method = $call->name instanceof Expr ? $this->literalMethod($call->name) : $call->name->toLowerString();
        if ($method === null) {
            return null;
        }

        if ($call instanceof Expr\StaticCall) {
            return $call->class instanceof Expr ? null : 'static:'.ClassFactsExtractor::resolvedName($call->class)->toLowerString().'::'.$method;
        }

        return 'method:'.(new Standard)->prettyPrintExpr($call->var).'::'.$method;
    }

    /**
     * Strings outside the PHP identifier grammar can only target magic calls.
     */
    private function literalMethod(Expr $name): ?string
    {
        return $name instanceof Node\Scalar\String_ && preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/D', $name->value)
            ? strtolower($name->value) : null;
    }

    /**
     * Exception construction is a failure path; evaluated constructor arguments remain operations.
     *
     * @return list<Node>
     */
    private function exceptionArguments(Expr\New_ $constructor): array
    {
        if (! CallableIdentity::isInvocation($constructor)) {
            return [];
        }

        $arguments = [];
        foreach ($constructor->getArgs() as $argument) {
            $value = $argument->value;
            if ($this->isExceptionMessage($value)) {
                array_push($arguments, ...array_values($value->getArgs()));

                continue;
            }

            $arguments[] = $value;
        }

        return $arguments;
    }

    /**
     * Preserve parser field order while excluding attributes and scalar data.
     *
     * @return Node[]
     */
    private function children(Node $node): array
    {
        $keys = array_fill_keys($node->getSubNodeNames(), null);
        $fields = array_replace($keys, array_intersect_key(get_object_vars($node), $keys));
        $groups = array_map(
            static fn (mixed $value): array => array_values(array_filter(is_array($value) ? $value : [$value], static fn (mixed $child): bool => $child instanceof Node)),
            $fields,
        );

        return array_merge(...array_values($groups));
    }
}
