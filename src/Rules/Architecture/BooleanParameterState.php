<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\Usage\LocalVariableScope;
use Cosmira\Soda\Analysis\Usage\ParameterRead;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt;

/**
 * Recognizes direct state writes in constructors and fluent setters.
 *
 * @internal
 */
trait BooleanParameterState
{
    use LocalVariableScope;

    /**
     * Defines the AST attribute key that links a node to its enclosing parent node.
     */
    private const PARENT_ATTRIBUTE = 'parent';

    /**
     * Only direct input values can represent state.
     */
    private function isState(Node\Param $parameter): bool
    {
        $method = $parameter->getAttribute(self::PARENT_ATTRIBUTE);
        $input = $parameter->var;
        if (! $method instanceof Stmt\ClassMethod || $parameter->byRef || $parameter->variadic || ! $input instanceof Variable) {
            return false;
        }

        if ($method->name->toLowerString() !== '__construct') {
            return $this->isFluentState($input, $method);
        }

        if ($parameter->isPromoted() && ! $this->isReadonlyPromotion($parameter, $method)) {
            return false;
        }

        return $this->isAssignedReadonlyState($parameter, $method);
    }

    /**
     * A readonly class implicitly makes promoted properties readonly.
     */
    private function isReadonlyPromotion(Node\Param $parameter, Stmt\ClassMethod $method): bool
    {
        $class = $method->getAttribute(self::PARENT_ATTRIBUTE);

        return $parameter->isReadonly()
            || ($class instanceof Stmt\Class_ && $class->isReadonly());
    }

    /**
     * A fluent setter stores its only input unchanged and returns the receiver.
     */
    private function isFluentState(Variable $input, Stmt\ClassMethod $method): bool
    {
        $body = array_values(array_filter($method->stmts ?? [], static fn (Node $node): bool => $node->getType() !== 'Stmt_Nop'));
        if ($method->isStatic() || count($method->params) !== 1 || count($body) !== 2) {
            return false;
        }

        $write = reset($body);
        $return = end($body);
        if (! $return instanceof Stmt\Return_ || ! $this->isReceiver($return->expr)) {
            return false;
        }

        return $write instanceof Stmt\Expression && $write->expr instanceof Assign
            && $this->isStateWrite($write->expr, $input);
    }

    /**
     * A computed key, another receiver or a transformed value may encode a choice.
     */
    private function isStateWrite(Assign $write, Variable $input): bool
    {
        if (! $write->expr instanceof Variable || $write->expr->name !== $input->name) {
            return false;
        }

        $target = $write->var;
        if ($target instanceof ArrayDimFetch && $target->dim instanceof Node\Scalar\String_) {
            $target = $target->var;
        }

        return $this->ownProperty($target) !== null;
    }

    /**
     * Literal property names keep their case even when written in braces.
     */
    private function ownProperty(Node $target): ?string
    {
        if (! $target instanceof PropertyFetch || ! $this->isReceiver($target->var)) {
            return null;
        }

        $name = $target->name;
        if ($name instanceof Node\Scalar\String_) {
            return $name->value;
        }

        return $name instanceof Expr ? null : $name->toString();
    }

    /**
     * Both the write and the return must refer to the current object.
     */
    private function isReceiver(?Node $value): bool
    {
        return $value instanceof Variable && $value->name === 'this';
    }

    /**
     * Allow an explicit parameter only when every reference directly initializes readonly state.
     */
    private function isAssignedReadonlyState(Node\Param $parameter, Stmt\ClassMethod $method): bool
    {
        $assigned = $parameter->isPromoted();
        foreach (self::localNodes($method->stmts ?? []) as $node) {
            if ($node instanceof Expr && ParameterRead::isScopeSnapshot($node, $parameter)) {
                return false;
            }

            $reference = self::capturedVariable($node) ?? $node;
            if (! ParameterRead::isVariable($reference, $parameter)) {
                continue;
            }

            if (! $this->isReadonlyAssignment($reference, $method)) {
                return false;
            }

            $assigned = true;
        }

        return $assigned;
    }

    /**
     * Require a direct constructor assignment, not a capture, condition or transformation.
     */
    private function isReadonlyAssignment(Node $reference, Stmt\ClassMethod $method): bool
    {
        $assignment = $reference->getAttribute(self::PARENT_ATTRIBUTE);
        $isDirect = $assignment instanceof Assign && $assignment->expr === $reference;
        if (! $isDirect) {
            return false;
        }

        $statement = $assignment->getAttribute(self::PARENT_ATTRIBUTE);
        $isTopLevel = $statement instanceof Stmt\Expression && $statement->getAttribute(self::PARENT_ATTRIBUTE) === $method;
        if (! $isTopLevel) {
            return false;
        }

        return $this->isReadonlyProperty($assignment->var, $method->getAttribute(self::PARENT_ATTRIBUTE));
    }

    /**
     * Resolve an explicitly declared readonly property on the current class.
     */
    private function isReadonlyProperty(Node $target, mixed $class): bool
    {
        $name = $this->ownProperty($target);
        if ($name === null || ! $class instanceof Stmt\Class_) {
            return false;
        }

        $property = $class->getProperty($name);

        return $property instanceof Stmt\Property && ($property->isReadonly() || $class->isReadonly());
    }
}
