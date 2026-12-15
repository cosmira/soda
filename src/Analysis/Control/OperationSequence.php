<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Control;

use Cosmira\Soda\Analysis\CallableIdentity;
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
     */
    public function encode(array $body): ?string
    {
        $operations = [];
        foreach ($body as $node) {
            if (! $node instanceof Node || $node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
                continue;
            }

            // Arguments alone cannot identify a dynamic call's target.
            if ($node instanceof Expr\CallLike) {
                $operation = CallableIdentity::isInvocation($node) ? $this->calledOperation($node) : null;
                if ($operation !== null) {
                    $operations[] = $operation;
                }

                continue;
            }

            array_push($operations, ...$this->nested($node));
        }

        return $operations === [] ? null : implode('|', $operations);
    }

    /**
     * Formatting a validation message is part of the failure. Its arguments can still do work.
     */
    private function isExceptionMessage(Node\Arg $argument): bool
    {
        $call = $argument->value;
        if (! $call instanceof Expr\FuncCall || ! $call->name instanceof Node\Name) {
            return false;
        }

        $name = $call->name;
        $constructor = $argument->getAttribute('parent');

        return $name->isFullyQualified() && $name->toLowerString() === 'sprintf'
            && $constructor instanceof Expr\New_ && $constructor->getAttribute('parent') instanceof Expr\Throw_;
    }

    /**
     * A nullsafe call names the same operation when the receiver exists.
     */
    private function calledOperation(Expr\CallLike $expression): ?string
    {
        if ($expression instanceof Expr\MethodCall || $expression instanceof Expr\NullsafeMethodCall) {
            return $this->instanceMethod($expression);
        }

        if ($expression instanceof Expr\StaticCall && $expression->class instanceof Node\Name && $expression->name instanceof Node\Identifier) {
            return 'static:'.strtolower($expression->class->toString().'::'.$expression->name->toString());
        }

        if ($expression instanceof Expr\FuncCall && $expression->name instanceof Node\Name) {
            return 'function:'.strtolower($expression->name->toString());
        }

        $isNamedConstruction = $expression instanceof Expr\New_ && $expression->class instanceof Node\Name;

        return $isNamedConstruction ? 'new:'.strtolower($expression->class->toString()) : null;
    }

    /**
     * The same method name on two different receivers can identify different operations.
     */
    private function instanceMethod(Expr\MethodCall|Expr\NullsafeMethodCall $call): ?string
    {
        if (! $call->name instanceof Node\Identifier) {
            return null;
        }

        $receiver = (new Standard)->prettyPrintExpr($call->var);

        return 'method:'.$receiver.'::'.strtolower($call->name->toString());
    }

    /**
     * Exception construction is a failure path; evaluated constructor arguments remain operations.
     */
    private function nested(Node $node): array
    {
        if ($node instanceof Expr\Throw_ && $node->expr instanceof Expr\New_) {
            return $this->nested($node->expr);
        }

        if ($node instanceof Node\Arg && $this->isExceptionMessage($node)) {
            return $this->nested($node->value);
        }

        $operations = [];
        foreach ($node->getSubNodeNames() as $field) {
            $child = get_object_vars($node)[$field];
            $children = is_array($child) ? $child : [];
            if ($child instanceof Node) {
                $children = [$child];
            }

            $nested = $this->encode($children);
            if ($nested !== null) {
                $operations[] = $nested;
            }
        }

        return $operations;
    }
}
