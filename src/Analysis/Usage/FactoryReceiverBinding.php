<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Usage;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Rejects receiver rebinding and records native guard fallback dependencies.
 *
 * @phpstan-import-type TaskLoop from \Cosmira\Soda\Analysis\InheritedParameterContracts
 *
 * @internal
 */
trait FactoryReceiverBinding
{
    use NativeBindingGuards;

    /**
     * Nonlocal jumps can bypass an earlier lexical assignment.
     */
    private static function hasBindingJump(Stmt\ClassMethod $method): bool
    {
        foreach ((new NodeFinder)->findInstanceOf($method->stmts ?? [], Stmt\Goto_::class) as $jump) {
            if (self::isOwnedBy($jump, $method)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Escaping receivers may be rebound by reference; native guard fallbacks retain their names.
     *
     * @return list<string>|null
     */
    private static function bindingGuards(Expr\Assign $assignment, Stmt\ClassMethod $method, ?Node $invocation = null): ?array
    {
        if ($method->isStatic() || ! $assignment->var instanceof Expr\Variable) {
            return null;
        }

        $name = $assignment->var->name;
        $guards = [];
        foreach ((new NodeFinder)->findInstanceOf($method->stmts ?? [], Expr\Variable::class) as $variable) {
            if ($variable->name !== $name || ! self::isBindingReference($variable, $method)) {
                continue;
            }

            $guard = self::variableGuard($variable, $assignment, $invocation);
            if ($guard === null) {
                return null;
            }

            if ($guard !== '') {
                $guards[] = $guard;
            }
        }

        return array_values(array_unique($guards));
    }

    /**
     * Nested locals do not overwrite the outer binding; reference captures can.
     */
    private static function isBindingReference(Expr\Variable $variable, Stmt\ClassMethod $method): bool
    {
        $parent = $variable->getAttribute(self::PARENT_ATTRIBUTE);

        return self::isOwnedBy($variable, $method) || ($parent instanceof Node\ClosureUse && $parent->byRef && self::doesCaptureOuterBinding($parent, $method));
    }

    /**
     * A capture chain reaches this method only through explicit by-reference closure uses.
     */
    private static function doesCaptureOuterBinding(Node\ClosureUse $use, Stmt\ClassMethod $method): bool
    {
        /** @var Expr\Closure $closure */
        $closure = $use->getAttribute(self::PARENT_ATTRIBUTE);
        $owner = self::bindingOwner($closure);
        if ($owner === $method) {
            return true;
        }

        if (! $owner instanceof Expr\Closure) {
            return false;
        }

        foreach ($owner->uses as $capture) {
            if ($capture->byRef && $capture->var->name === $use->var->name) {
                return self::doesCaptureOuterBinding($capture, $method);
            }
        }

        return false;
    }

    /**
     * Only the original assignment may write this binding anywhere in the owning method.
     */
    private static function isBindingWrite(Node $variable, ?Expr\Assign $assignment): bool
    {
        /** @var Node|null $parent */
        $parent = $variable->getAttribute(self::PARENT_ATTRIBUTE);
        if ($parent === $assignment) {
            return false;
        }

        if ($parent instanceof Expr\AssignOp || $parent instanceof Expr\Assign) {
            return $parent->var === $variable;
        }

        if ($parent instanceof Stmt\Foreach_) {
            return self::isIterationWrite($variable, $parent);
        }

        if ($parent instanceof Node\Arg || $parent instanceof Node\ClosureUse) {
            return $parent->byRef;
        }

        return match ($parent?->getType()) {
            'Stmt_Catch', 'Stmt_Unset', 'Stmt_Global', 'StaticVar', 'Expr_AssignRef',
            'Expr_PreInc', 'Expr_PostInc', 'Expr_PreDec', 'Expr_PostDec', 'ArrayItem' => true,
            default                                                                   => false,
        };
    }

    /**
     * Local aliases and overwritten caller inputs do not establish an open class selection.
     */
    private static function isIncomingArgument(Node\Arg $argument, Stmt\ClassMethod $method): bool
    {
        $value = $argument->value;
        if ($argument->name instanceof Node || $argument->unpack || ! $value instanceof Expr\Variable) {
            return false;
        }

        $parameters = array_column(array_column($method->params, 'var'), 'name');
        if (! in_array($value->name, $parameters, true)) {
            return false;
        }

        foreach ((new NodeFinder)->findInstanceOf($method->stmts ?? [], Expr\Variable::class) as $variable) {
            if ($variable->name !== $value->name || $variable->getStartFilePos() >= $value->getStartFilePos()) {
                continue;
            }

            if (self::isBindingReference($variable, $method) && self::doesEscapeInput($variable)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Passing an input to unknown code can replace it through a declared reference parameter.
     */
    private static function doesEscapeInput(Expr\Variable $variable): bool
    {
        return self::isBindingWrite($variable, null) || $variable->getAttribute(self::PARENT_ATTRIBUTE) instanceof Node\Arg;
    }

    /**
     * A by-value foreach with one direct invocation shares the same positional arguments.
     *
     * @return list<TaskLoop>
     */
    private static function sharedTaskCalls(Stmt\ClassMethod $method): array
    {
        if ($method->isStatic() || self::hasOpaqueBindings($method)) {
            return [];
        }

        $calls = [];
        foreach ((new NodeFinder)->findInstanceOf($method->stmts ?? [], Stmt\Foreach_::class) as $loop) {
            $call = self::sharedTaskCall($loop, $method);
            if (! $call instanceof Node) {
                continue;
            }

            $names = self::literalTasks($loop->expr);
            $property = self::ownProperty($loop->expr);
            if ($names !== [] || $property !== null) {
                $calls[] = ['names' => $names, 'property' => $property, 'arity' => count($call->args)];
            }
        }

        return $calls;
    }

    /**
     * Selector writes, keys, nested callables and argument transformations are outside this protocol.
     */
    private static function sharedTaskCall(Stmt\Foreach_ $loop, Stmt\ClassMethod $method): ?MethodCall
    {
        $selector = self::taskIterationName($loop, $method);
        if ($selector === null) {
            return null;
        }

        $body = array_filter($loop->stmts, static fn (Node $node): bool => $node->getType() !== 'Stmt_Nop');
        $statement = count($body) === 1 ? reset($body) : null;
        $call = $statement instanceof Stmt\Expression ? $statement->expr : null;
        if (! $call instanceof MethodCall || self::dispatchVariable($call, $method) !== $selector) {
            return null;
        }

        $arguments = array_map(self::argument(...), $call->args);

        return self::hasDistinctTaskArguments($arguments, $method) ? $call : null;
    }

    /**
     * A local selector on this instance distinguishes dispatch from collaborator calls.
     */
    private static function dispatchVariable(MethodCall $call, Stmt\ClassMethod $method): ?string
    {
        if (! $call->var instanceof Expr\Variable || $call->var->name !== self::THIS_VARIABLE || ! self::isOwnedBy($call, $method)) {
            return null;
        }

        return $call->name instanceof Expr\Variable && is_string($call->name->name) ? $call->name->name : null;
    }

    /**
     * Only a lexical value binding represents each literal task name.
     */
    private static function taskIterationName(Stmt\Foreach_ $loop, Stmt\ClassMethod $method): ?string
    {
        if ($loop->byRef || $loop->keyVar instanceof Node || ! $loop->valueVar instanceof Expr\Variable || ! self::doesTaskPrefixReach($loop, $method)) {
            return null;
        }

        return is_string($loop->valueVar->name) ? $loop->valueVar->name : null;
    }

    /**
     * Duplicate values or local reference/value aliases do not prove distinct required argument slots.
     */
    private static function hasDistinctTaskArguments(array $arguments, Stmt\ClassMethod $method): bool
    {
        if (in_array(null, $arguments, true) || count(array_unique($arguments)) !== count($arguments)) {
            return false;
        }

        $finder = new NodeFinder;
        $aliases = [...$finder->findInstanceOf($method->stmts ?? [], Expr\Assign::class), ...$finder->findInstanceOf($method->stmts ?? [], Expr\AssignRef::class)];
        foreach ($aliases as $alias) {
            if (! self::isOwnedBy($alias, $method) || ! $alias->var instanceof Expr\Variable || ! $alias->expr instanceof Expr\Variable) {
                continue;
            }

            if (in_array($alias->var->name, $arguments, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Reference iteration exposes the source elements even when its expression is only read.
     */
    private static function isIterationWrite(Node $reference, Stmt\Foreach_ $loop): bool
    {
        return in_array($reference, [$loop->keyVar, $loop->valueVar], true) || ($loop->byRef && $loop->expr === $reference);
    }
}
