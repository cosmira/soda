<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Usage;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\ClassFactsExtractor;
use Cosmira\Soda\Analysis\Control\ParameterControlAnalysis;
use Cosmira\Soda\Analysis\NativeStreamContract;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Stores incoming positions without retaining callable ASTs in project facts.
 *
 * @phpstan-type ModeSelection array{
 *   class: ?string, method: ?string, position: int, name: string, lines: non-empty-array<int, int>, boolean: bool
 * }
 * @phpstan-type ParameterInput array{
 *   class: ?string, method: ?string, identity: string, contractClass: ?string,
 *   publicInstance: bool, position: int, hasNext: bool, name: string, line: int
 * }
 */
final readonly class ParameterInputFacts
{
    /**
     * Lexical owner supplied by the parser.
     */
    private const PARENT = 'parent';

    /**
     * PHP supplies these inputs even when the implementation ignores them.
     */
    private const MAGIC = [
        '__call' => 2, '__callstatic' => 2, '__set' => 2,
        '__get'  => 1, '__isset' => 1, '__unset' => 1, '__set_state' => 1, '__unserialize' => 1,
    ];

    /**
     * An alias can expose an ordinary trait method under a PHP protocol name.
     *
     * @internal
     *
     * @param array<string, int> $streams
     *
     * @return array<string, int>
     */
    public static function nativeSignatures(string $owner, array $streams): array
    {
        $signatures = self::MAGIC;
        foreach ($streams as $identity => $arity) {
            [$class, $method] = explode('::', $identity);
            if ($class === $owner) {
                $signatures[$method] = $arity;
            }
        }

        return $signatures;
    }

    /**
     * Collect scalar candidates while lexical reads and captures are available.
     *
     * @param Node[] $nodes
     *
     * @return list<ParameterInput>
     */
    public static function collect(array $nodes): array
    {
        return self::unused($nodes, NativeStreamContract::signatures($nodes));
    }

    /**
     * A registered stream receives its protocol parameters from PHP.
     *
     * @internal
     *
     * @param Node[]             $nodes
     * @param array<string, int> $streams
     *
     * @return list<ParameterInput>
     */
    public static function unused(array $nodes, array $streams): array
    {
        $candidates = [];
        $callables = (new NodeFinder)->findInstanceOf($nodes, Node\FunctionLike::class);
        foreach ($callables as $callable) {
            if ($callable->getStmts() === null) {
                continue;
            }

            [$class, $method, $identity, $contractClass] = self::identity($callable);
            $stream = $contractClass !== null && $method !== null ? $streams[strtolower($contractClass.'::'.$method)] ?? 0 : 0;
            $arity = max(self::MAGIC[strtolower($method ?? '')] ?? 0, $stream);
            if (self::isEmptyHook($callable)) {
                continue;
            }

            if (self::isTypedListener($callable)) {
                $arity = 1;
            }

            foreach (self::unusedInputs($callable, $arity) as $position => $parameter) {
                $candidates[] = [
                    'class'          => $class, 'method' => $method, 'identity' => $identity,
                    'contractClass'  => $contractClass,
                    'publicInstance' => $callable instanceof Stmt\ClassMethod && $callable->isPublic() && ! $callable->isStatic(),
                    'position'       => $position,
                    'hasNext'        => $position + 1 < count($callable->getParams()),
                ] + $parameter;
            }
        }

        return $candidates;
    }

    /**
     * Preserve the original parameter position when a selector is read through an alias.
     *
     * @internal
     *
     * @param Node[] $nodes
     *
     * @return list<ModeSelection>
     */
    public static function modeSelections(array $nodes): array
    {
        $rows = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, Node\FunctionLike::class) as $callable) {
            $analysis = (new ParameterControlAnalysis)->analyze($callable);
            $modes = $analysis['modes'];
            if ($modes === []) {
                continue;
            }

            [, $method, , $class] = self::identity($callable);
            $parameters = array_values($callable->getParams());
            if (self::isEventListener($callable)) {
                unset($parameters[0]);
            }

            foreach ($parameters as $position => $parameter) {
                $name = $parameter->var instanceof Expr\Variable ? $parameter->var->name : null;
                if (is_string($name) && array_key_exists($name, $modes)) {
                    $rows[] = [
                        'class'   => $class, 'method' => $method, 'position' => $position,
                        'name'    => $name, 'lines' => array_unique($modes[$name]),
                        'boolean' => in_array($name, $analysis['flags'], true),
                    ];
                }
            }
        }

        return $rows;
    }

    /**
     * An abstract base can supply an empty hook for subclasses outside the scan.
     */
    private static function isEmptyHook(Node\FunctionLike $callable): bool
    {
        if (! $callable instanceof Stmt\ClassMethod || $callable->isPrivate() || $callable->isFinal() || $callable->isStatic()) {
            return false;
        }

        $owner = $callable->getAttribute(self::PARENT);

        return $owner?->getType() === 'Stmt_Class' && $owner->isAbstract()
            && strtolower($callable->name->toString()) !== '__construct'
            && array_filter($callable->stmts ?? [], static fn (Node $node): bool => $node->getType() !== 'Stmt_Nop') === [];
    }

    /**
     * Laravel infers the subscribed event from the first closure parameter.
     */
    private static function isTypedListener(Node\FunctionLike $callable): bool
    {
        $registration = self::registration($callable, 'listen');
        if ($registration === null) {
            return false;
        }

        [$receiver, $args] = $registration;
        if (count($args) !== 1 || ($args['events'] ?? $args[0] ?? null) !== $callable) {
            return false;
        }

        $dispatcher = $receiver instanceof Expr
            ? self::isDispatcher($receiver)
            : ClassFactsExtractor::namedType($receiver) === 'illuminate\\support\\facades\\event';

        return $dispatcher && self::hasEventType($callable);
    }

    /**
     * Only a direct listener argument registers a callback.
     *
     * @return array{Node, array<array-key, Expr>}|null
     */
    private static function registration(Node\FunctionLike $listener, string $method): ?array
    {
        $argument = $listener->getAttribute(self::PARENT);
        $call = $argument?->getAttribute(self::PARENT);
        $type = $call?->getType();
        if (! in_array($type, ['Expr_MethodCall', 'Expr_NullsafeMethodCall', 'Expr_StaticCall'], true)) {
            return null;
        }

        $name = $call->name instanceof Node\Scalar\String_ ? $call->name->value : $call->name;
        if ($name instanceof Expr || strcasecmp((string) $name, $method) !== 0) {
            return null;
        }

        $static = $type === 'Expr_StaticCall';
        $receiver = $static ? $call->class : $call->var;
        if ($static && $receiver instanceof Expr) {
            return null;
        }

        if (! $call instanceof Expr\CallLike || ! CallableIdentity::isInvocation($call)) {
            return null;
        }

        return [$receiver, self::listenerArguments($call)];
    }

    /**
     * Named arguments keep their labels. Only positional arguments depend on source order.
     *
     * @return array<array-key, Expr>
     */
    private static function listenerArguments(Expr\CallLike $call): array
    {
        $args = [];
        foreach (array_values($call->getArgs()) as $index => $arg) {
            $key = $arg->name?->toString() ?? $index;
            if ($arg->unpack || array_key_exists($key, $args)) {
                return [];
            }

            $args[$key] = $arg->value;
        }

        return $args;
    }

    /**
     * The events binding belongs to the application, not to arbitrary arrays.
     */
    private static function isDispatcher(Expr $target): bool
    {
        $receiver = $target;
        $types = ['illuminate\\events\\dispatcher', 'illuminate\\contracts\\events\\dispatcher'];
        if ($receiver instanceof Expr\ArrayDimFetch) {
            if (! $receiver->dim instanceof Node\Scalar\String_ || $receiver->dim->value !== 'events') {
                return false;
            }

            $receiver = $receiver->var;
            $types = ['illuminate\\foundation\\application', 'illuminate\\contracts\\foundation\\application'];
        }

        if (! $receiver instanceof Expr\Variable) {
            return false;
        }

        $scope = $receiver->getAttribute(self::PARENT);
        while ($scope instanceof Node && ! $scope instanceof Node\FunctionLike) {
            $scope = $scope->getAttribute(self::PARENT);
        }

        return $scope instanceof Node\FunctionLike && self::isOriginalReceiver($scope, $receiver, $types);
    }

    /**
     * A local reassignment invalidates the parameter type for later registrations.
     *
     * @param list<string> $types
     */
    private static function isOriginalReceiver(Node\FunctionLike $scope, Expr\Variable $receiver, array $types): bool
    {
        $name = $receiver->name;
        if (! is_string($name)) {
            return false;
        }

        foreach ($scope->getParams() as $parameter) {
            if (! $parameter->var instanceof Expr\Variable || $parameter->var->name !== $name) {
                continue;
            }

            if (! in_array(ClassFactsExtractor::namedType($parameter->type), $types, true)) {
                return false;
            }

            $write = (new NodeFinder)->findFirst($scope->getStmts() ?? [], static fn (Node $node): bool => $node->getStartFilePos() < $receiver->getStartFilePos()
                && VariableMutation::isMutationOf($node, $name));

            return ! $write instanceof Node;
        }

        return false;
    }

    /**
     * Laravel skips variadics and intersection members when inferring event names.
     */
    private static function hasEventType(Node\FunctionLike $listener): bool
    {
        $first = array_values($listener->getParams())[0] ?? null;
        if ($first?->variadic !== false || ! $first->type instanceof Node) {
            return false;
        }

        return (new NodeFinder)->findFirst($first->type, static function (Node $type): bool {
            $parent = $type->getAttribute(self::PARENT);

            return $type->getType() === 'Name_FullyQualified' && $parent instanceof Node && $parent->getType() !== 'IntersectionType';
        }) instanceof Node;
    }

    /**
     * Laravel Prompts emits the pressed key. An arbitrary on() method could invoke the callback directly.
     */
    private static function isEventListener(Node\FunctionLike $callable): bool
    {
        $registration = self::registration($callable, 'on');
        if ($registration === null) {
            return false;
        }

        [$receiver, $args] = $registration;
        $event = $args['event'] ?? $args[0] ?? null;
        $handler = $args['callback'] ?? $args[1] ?? null;

        return count($args) === 2 && $handler === $callable && $receiver instanceof Expr\Variable && $receiver->name === 'this'
            && $event instanceof Node\Scalar\String_ && $event->value === 'key'
            && str_starts_with(CallableIdentity::enclosingMethod($receiver) ?? '', 'Laravel\\Prompts\\');
    }

    /**
     * Preserve callable ownership for exact contracts and diagnostic locations.
     *
     * @return array{?string, ?string, string, ?string}
     */
    private static function identity(Node\FunctionLike $callable): array
    {
        if (! $callable instanceof Stmt\ClassMethod) {
            return [null, null, $callable->getType() === 'Stmt_Function' ? CallableIdentity::name($callable) : '', null];
        }

        $method = $callable->name->toString();
        if (! $callable->getAttribute(self::PARENT) instanceof Node) {
            return [null, $method, '::'.$method, null];
        }

        $identity = CallableIdentity::name($callable);
        $contract = explode('::', $identity, 2)[0];
        if (str_starts_with($contract, '{anonymous}')) {
            return [null, $method, '::'.$method, $contract];
        }

        return [$contract, $method, $identity, $contract];
    }

    /**
     * Exclude promoted state and report only provably unused named inputs.
     *
     * @return array<int, array{name: string, line: int}>
     */
    private static function unusedInputs(Node\FunctionLike $callable, int $nativeArity): array
    {
        $unused = [];
        foreach (array_values($callable->getParams()) as $position => $parameter) {
            if ($position < $nativeArity) {
                continue;
            }

            $name = $parameter->var instanceof Expr\Variable ? $parameter->var->name : null;
            if ($parameter->isPromoted() || ! is_string($name)) {
                continue;
            }

            $isUsed = (new ParameterUseAnalysis($parameter))->isUsed($callable);
            if (! $isUsed) {
                $unused[$position] = ['name' => $name, 'line' => $parameter->getStartLine()];

                continue;
            }

            if ($callable instanceof Expr) {
                $unused = [];
            }
        }

        return $unused;
    }
}
