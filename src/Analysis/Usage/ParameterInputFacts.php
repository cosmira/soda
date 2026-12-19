<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Usage;

use Cosmira\Soda\Analysis\CallableIdentity;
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
    use LocalVariableScope;
    use UnusedMethodReceivers {
        parameters as private;
    }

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
        $prefix = $owner.'::';
        foreach ($streams as $identity => $arity) {
            if (! str_starts_with($identity, $prefix)) {
                continue;
            }

            $signatures[substr($identity, strlen($prefix))] = $arity;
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
        foreach (self::callables($nodes) as $callable) {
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
        foreach (self::callables($nodes) as $callable) {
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
                $name = self::aliasName($parameter->var);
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
     * Only declared parameters with an executable body can be unused or select a mode.
     *
     * @param Node[] $nodes
     *
     * @return iterable<Node\FunctionLike>
     */
    private static function callables(array $nodes): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($nodes, Node\FunctionLike::class) as $callable) {
            if ($callable->getParams() === [] || self::body($callable) === null) {
                continue;
            }

            yield $callable;
        }
    }

    /**
     * A detached setter lacks the property name PHP-Parser needs to synthesize an assignment.
     *
     * @return Node[]|null
     */
    private static function body(Node\FunctionLike $callable): ?array
    {
        $body = $callable instanceof Node\PropertyHook ? $callable->body : $callable->getStmts();

        return $body instanceof Expr ? [$body] : $body;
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

        return $owner instanceof Stmt\Class_ && $owner->isAbstract()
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
            : self::receiver($receiver, []) === 'illuminate\\support\\facades\\event';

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
        $parent = $argument instanceof Node ? $argument->getAttribute(self::PARENT) : null;
        $parts = $parent instanceof Node ? self::methodParts($parent) : null;
        if ($parts === null) {
            return null;
        }

        [$receiver, $call] = $parts;
        if ($call->getType() === 'Expr_StaticCall' && $receiver instanceof Expr) {
            return null;
        }

        if (self::methodName($call->name) !== $method) {
            return null;
        }

        return CallableIdentity::isInvocation($call) ? [$receiver, self::listenerArguments($call->getArgs())] : null;
    }

    /**
     * Named arguments keep their labels. Only positional arguments depend on source order.
     *
     * @param Node\Arg[] $arguments
     *
     * @return array<array-key, Expr>
     */
    private static function listenerArguments(array $arguments): array
    {
        $args = [];
        foreach (array_values($arguments) as $index => $arg) {
            $key = $arg->name?->toString() ?? $index;
            if ($arg->unpack || array_key_exists($key, $args) || (is_int($key) && ! array_is_list($args))) {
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

        $name = self::aliasName($receiver);

        return $name !== null && self::isOriginalReceiver($receiver, $name, $types);
    }

    /**
     * Check each binding up to the point where it was used or captured.
     *
     * @param list<string> $types
     */
    private static function isOriginalReceiver(Node $receiver, string $name, array $types): bool
    {
        $site = $receiver;
        do {
            $scope = CallableIdentity::enclosingScope($site);
            if (! $scope instanceof Node\FunctionLike) {
                return false;
            }

            if (self::hasLocalWrite(self::body($scope) ?? [], [$name], $site->getStartFilePos())) {
                return false;
            }

            $bindings = self::parameters($scope->getParams());
            if (array_key_exists($name, $bindings)) {
                return in_array($bindings[$name], $types, true);
            }

            $site = $scope;
        } while (self::doesCaptureByValue($scope, $name));

        return false;
    }

    /**
     * A reference can point to another dispatcher by the time the listener runs.
     */
    private static function doesCaptureByValue(Node\FunctionLike $scope, string $name): bool
    {
        foreach (self::captures($scope) as $capture) {
            if ($capture->var->name === $name) {
                return ! $capture->byRef;
            }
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

        return count($args) === 2 && $handler === $callable && self::aliasName($receiver) === 'this'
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

            $name = self::aliasName($parameter->var);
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
