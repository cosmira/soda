<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Usage;

use Cosmira\Soda\Analysis\Composition\FactoryDispatchPatterns;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Proves native guards and excludes opaque execution around observed receiver bindings.
 *
 * @internal
 */
trait NativeBindingGuards
{
    use FactoryDispatchPatterns;

    /**
     * Resolve a field only on the current instance.
     */
    abstract private static function ownProperty(?Node $property): ?string;

    /**
     * Ignore the original binding when checking for subsequent writes.
     */
    abstract private static function isBindingWrite(Node $variable, ?Expr\Assign $assignment): bool;

    /**
     * Keep nested anonymous classes separate from the caller.
     */
    abstract private static function isSameClassScope(Node $node, Stmt\ClassMethod $method): bool;

    /**
     * Native existence checks short-circuit their fallback for every declared target.
     */
    private const EXISTENCE_FUNCTION = 'method_exists';

    /**
     * NameResolver records the namespaced function that may shadow a native fallback.
     */
    private const NAMESPACED_NAME = 'namespacedName';

    /**
     * A static call has no object receiver to bind.
     *
     * @phpstan-assert-if-true Expr\MethodCall|Expr\NullsafeMethodCall $node
     */
    private static function isInstanceCall(mixed $node): bool
    {
        return $node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall;
    }

    /**
     * A local selector on this instance distinguishes dispatch from collaborator calls.
     */
    private static function dispatchVariable(Expr\MethodCall|Expr\NullsafeMethodCall $call, Stmt\ClassMethod $method): ?string
    {
        if ($method->isStatic() || self::variableName($call->var) !== self::THIS_VARIABLE || ! self::isInvokedBy($call, $method)) {
            return null;
        }

        return self::variableName($call->name);
    }

    /**
     * A native method_exists guard cannot rebind its object argument.
     */
    private static function variableGuard(Node $variable, ?Expr\Assign $assignment, ?Node $invocation = null): ?string
    {
        $fallback = $invocation instanceof Node ? self::skippedExistenceFallback($variable, $invocation) : null;
        if ($fallback !== null) {
            return $fallback;
        }

        if (self::isBindingWrite($variable, $assignment)) {
            return null;
        }

        $argument = self::parentOf($variable);
        if (! $argument instanceof Node\Arg) {
            return '';
        }

        return self::guardShadow(self::parentOf($argument));
    }

    /**
     * Null rejects a non-native call. An empty name means no namespace can shadow it.
     */
    private static function guardShadow(?Node $call): ?string
    {
        if (! $call instanceof FuncCall || count($call->args) !== 2) {
            return null;
        }

        $name = ParameterRead::functionName($call);
        if (! $name instanceof Name || $name->toLowerString() !== self::EXISTENCE_FUNCTION) {
            return null;
        }

        $slots = [];
        foreach ($call->getArgs() as $argument) {
            if ($argument->unpack || $argument->byRef) {
                return null;
            }

            $slots[] = $argument->name?->toString();
        }

        $object = 'object_or_class';
        $method = 'method';
        if (! in_array($slots, [[null, null], [null, $method], [$object, $method], [$method, $object]], true)) {
            return null;
        }

        /** @var Name|null $shadow */
        $shadow = $name->getAttribute(self::NAMESPACED_NAME);

        return $shadow?->toLowerString() ?? '';
    }

    /**
     * A declared target exists before the OR fallback can receive or rebind its selector.
     */
    private static function skippedExistenceFallback(Node $reference, Node $invocation): ?string
    {
        if (! self::isInstanceCall($invocation)) {
            return null;
        }

        $child = $reference;
        for ($owner = self::parentOf($reference); $owner instanceof Node; $owner = self::parentOf($owner)) {
            if ($owner instanceof Expr\BinaryOp && $owner->right === $child && in_array($owner->getOperatorSigil(), ['||', 'or'], true)) {
                $guard = self::matchingExistenceFallback($owner, $invocation);
                if ($guard instanceof Node) {
                    return self::guardShadow($guard);
                }
            }

            $child = $owner;
        }

        return null;
    }

    /**
     * Only the body of the condition containing the assignment inherits its selected name.
     */
    private static function isInsideCondition(Node $node, Node $condition): bool
    {
        $fields = get_object_vars($condition);
        if (! is_array($fields['stmts'] ?? null)) {
            return false;
        }

        $child = $node;
        for ($owner = self::parentOf($node); $owner instanceof Node; $owner = self::parentOf($owner)) {
            if ($owner === $condition) {
                return in_array($child, $fields['stmts'], true);
            }

            $child = $owner;
        }

        return false;
    }

    /**
     * The observed call must belong to the true body of this exact native OR condition.
     */
    private static function matchingExistenceFallback(Expr\BinaryOp $expression, Expr\MethodCall|Expr\NullsafeMethodCall $invocation): ?FuncCall
    {
        $condition = self::parentOf($expression);
        if (! $condition instanceof Stmt\If_ || $condition->cond !== $expression || ! self::isInsideCondition($invocation, $condition)) {
            return null;
        }

        $guard = $expression->left;

        if (! $guard instanceof FuncCall || count($guard->args) !== 2 || ! ParameterRead::functionName($guard) instanceof Name) {
            return null;
        }

        /** @var array{Node\Arg, Node\Arg} $arguments */
        $arguments = array_values($guard->getArgs());
        [$object, $method] = $arguments;
        if (! self::isPositionalValue($object)) {
            return null;
        }

        return self::isExistenceTarget($object->value, $method, $invocation) ? $guard : null;
    }

    /**
     * The native check must describe the same lexical receiver and selector as the observed call.
     */
    private static function isExistenceTarget(Node $receiver, Node\Arg $method, Expr\MethodCall|Expr\NullsafeMethodCall $invocation): bool
    {
        $selector = self::argument($method);
        if ($selector === null || ! $invocation->name instanceof Expr\Variable || $selector !== $invocation->name->name) {
            return false;
        }

        $field = self::ownProperty($receiver);
        if ($field !== null) {
            return $field === self::ownProperty($invocation->var);
        }

        return $receiver instanceof Expr\Variable && $receiver->name === self::THIS_VARIABLE
            && $invocation->var instanceof Expr\Variable && $invocation->var->name === self::THIS_VARIABLE;
    }

    /**
     * Native method_exists evaluates the assignment without changing its selected name.
     *
     * @return array{condition: Node, shadow: string}|null
     */
    private static function assignmentGuard(Expr\Assign $assignment): ?array
    {
        $argument = self::parentOf($assignment);
        $call = $argument instanceof Node\Arg ? self::parentOf($argument) : null;
        $shadow = self::guardShadow($call);
        if ($shadow === null || ! $call instanceof FuncCall) {
            return null;
        }

        $condition = self::parentOf($call);
        if (! $condition instanceof Node || (get_object_vars($condition)['cond'] ?? null) !== $call) {
            return null;
        }

        return ['condition' => $condition, 'shadow' => $shadow];
    }

    /**
     * A jump can bypass the assignment. Other writes matter only while the binding is live.
     */
    private static function hasOpaqueBindings(Stmt\ClassMethod $method, int $start = -1, int $end = PHP_INT_MAX): bool
    {
        $unsafe = (new NodeFinder)->find($method->stmts ?? [], static function (Node $node): bool {
            if ($node instanceof FuncCall) {
                $name = ParameterRead::functionName($node);

                return $name instanceof Name && $name->toLowerString() === 'extract';
            }

            return in_array($node->getType(), ['Expr_Include', 'Expr_Eval', 'Stmt_Goto'], true)
                || ($node instanceof Expr\Variable && ! is_string($node->name));
        });
        foreach ($unsafe as $node) {
            if ($node->getType() !== 'Stmt_Goto' && ($node->getEndFilePos() < $start || $node->getStartFilePos() > $end)) {
                continue;
            }

            if (self::isOwnedBy($node, $method)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Named and unpacked arguments cannot establish a contiguous positional prefix.
     */
    private static function hasPositionalArguments(Expr\MethodCall|Expr\NullsafeMethodCall $call): bool
    {
        foreach ($call->getRawArgs() as $argument) {
            if (! $argument instanceof Node\Arg || $argument->name instanceof Node || $argument->unpack) {
                return false;
            }
        }

        return true;
    }

    /**
     * Forwarding preserves every parameter in order without references or unpacking.
     *
     * @param array<Node> $arguments
     */
    private static function doesForwardParameters(Stmt\ClassMethod $method, array $arguments): bool
    {
        $parameters = [];
        foreach ($method->params as $parameter) {
            $parameters[] = $parameter->variadic || $parameter->byRef ? null : self::variableName($parameter->var);
        }

        $values = array_map(self::argument(...), array_values($arguments));

        return ! in_array(null, $parameters, true) && $parameters === $values;
    }

    /**
     * A reference or spread changes how a positional value reaches the target.
     */
    private static function isPositionalValue(Node\Arg $argument): bool
    {
        return ! $argument->name instanceof Node && ! $argument->unpack && ! $argument->byRef;
    }

    /**
     * Do not guess named bindings, expressions, duplicate positions or reference effects.
     */
    private static function argument(Node $argument): ?string
    {
        if (! $argument instanceof Node\Arg || ! self::isPositionalValue($argument)) {
            return null;
        }

        return self::variableName($argument->value);
    }

    /**
     * Variable variables cannot prove positional forwarding.
     */
    private static function variableName(Node $value): ?string
    {
        return $value instanceof Expr\Variable && is_string($value->name) ? $value->name : null;
    }

    /**
     * A finite registration must occur directly after a supported normally continuing prefix.
     */
    private static function doesTaskPrefixReach(Node $loop, Stmt\ClassMethod $method): bool
    {
        foreach ($method->stmts ?? [] as $statement) {
            if ($statement === $loop) {
                return true;
            }

            if (! self::isPlainTaskPrefix($statement, $method)) {
                return false;
            }
        }

        return false;
    }

    /**
     * Calls may return normally; native exits, constant branches and other control flow stay unsupported.
     */
    private static function isPlainTaskPrefix(Node $statement, Stmt\ClassMethod $method): bool
    {
        if ($statement instanceof Stmt\If_) {
            return ! $statement->else instanceof Node && $statement->elseifs === [] && $statement->cond instanceof FuncCall && self::hasNormalTaskOperands($statement->cond, $method);
        }

        if (! $statement instanceof Stmt\Expression) {
            return false;
        }

        $expression = $statement->expr;
        if ($expression instanceof Expr\Assign && $expression->var instanceof Expr\Variable) {
            $expression = $expression->expr;
        }

        return self::hasNormalTaskOperands($expression, $method);
    }

    /**
     * Immediate terminal operands and indirect callable invocation invalidate normal continuation.
     */
    private static function hasNormalTaskOperands(Node $expression, Stmt\ClassMethod $method): bool
    {
        if (! $expression instanceof Expr\Variable && ! self::isInstanceCall($expression) && ! $expression instanceof FuncCall) {
            return false;
        }

        $barrier = (new NodeFinder)->findFirst($expression, static function (Node $node) use ($method): bool {
            if ($node instanceof FuncCall) {
                $name = ParameterRead::functionName($node);
                $unsafe = ! $node->name instanceof Name || ($name instanceof Name && in_array($name->toLowerString(), ['exit', 'die'], true));

                return $unsafe && self::isOwnedBy($node, $method);
            }

            return in_array($node->getType(), ['Expr_Exit', 'Expr_Throw'], true) && self::isOwnedBy($node, $method);
        });

        return ! $barrier instanceof Node;
    }

    /**
     * A variable-table snapshot can expose this receiver without a direct variable argument.
     */
    private static function hasTaskScopeSnapshot(Stmt\ClassMethod $method): bool
    {
        foreach ((new NodeFinder)->findInstanceOf($method->stmts ?? [], FuncCall::class) as $call) {
            $name = ParameterRead::functionName($call);
            if (! $name instanceof Name || $name->toLowerString() !== 'compact' || ! self::isSameClassScope($call, $method)) {
                continue;
            }

            foreach ($call->getArgs() as $argument) {
                if (self::canSelectReceiver($argument->value)) {
                    return true;
                }
            }
        }

        return false;
    }
}
