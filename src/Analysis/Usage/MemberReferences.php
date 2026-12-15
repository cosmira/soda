<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Usage;

use Cosmira\Soda\Analysis\CallableIdentity;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Resolve member references and forwarding callbacks while the AST is available. Only scalar signatures cross files.
 *
 * @internal
 *
 * @phpstan-type Callback array{line: int, name: string}
 * @phpstan-type Forwarders array{
 *     local: list<Callback>,
 *     targets: list<array{class: string, methods: array<string, string>}>,
 *     calls: list<array{line: int, name: string, class: string, method: string, signature: string}>
 * }
 */
trait MemberReferences
{
    /**
     * AST link to the immediately enclosing syntax node.
     */
    private const PARENT_ATTRIBUTE = 'parent';

    /**
     * Only direct namespace declarations are available before execution reaches the call.
     *
     * @param list<Node> $nodes
     *
     * @return array<string, true>
     */
    private function namespaceFunctions(array $nodes): array
    {
        $functions = [];
        foreach ($nodes as $namespace) {
            if (! $namespace instanceof Stmt\Namespace_ || ! $namespace->name instanceof Node\Name) {
                continue;
            }

            foreach ($namespace->stmts as $statement) {
                if ($statement->getType() !== 'Stmt_Function') {
                    continue;
                }

                $functions[strtolower(CallableIdentity::name($statement))] = true;
            }
        }

        return $functions;
    }

    /**
     * Keep each declaration separate so duplicate class names remain ambiguous.
     *
     * @param list<Node> $nodes
     *
     * @return Forwarders
     */
    private function forwardingArrows(array $nodes, string $source): array
    {
        $facts = ['local' => [], 'targets' => [], 'calls' => []];
        $finder = new NodeFinder;
        foreach ($finder->findInstanceOf($nodes, Stmt\Class_::class) as $class) {
            if (! $class->namespacedName instanceof Node\Name) {
                continue;
            }

            $facts['targets'][] = ['class' => $class->namespacedName->toLowerString(), 'methods' => $this->staticTargets($class)];
        }

        foreach ($finder->findInstanceOf($nodes, Expr\ArrowFunction::class) as $arrow) {
            $call = $arrow->expr;
            if (! $call instanceof Expr\MethodCall && ! $call instanceof Expr\StaticCall) {
                continue;
            }

            if ($arrow->getAttribute(self::PARENT_ATTRIBUTE) instanceof Node\Arg && $arrow->attrGroups === []) {
                $this->recordArrow($arrow, $call, $source, $facts);
            }
        }

        return $facts;
    }

    /**
     * A named call outside its declaring scope requires a concrete public method.
     *
     * @return array<string, string>
     */
    private function staticTargets(Stmt\Class_ $class): array
    {
        /** @var Node|null $parent */
        $parent = $class->getAttribute(self::PARENT_ATTRIBUTE);
        if ($parent instanceof Node && ! $parent instanceof Stmt\Namespace_) {
            return [];
        }

        $methods = [];
        foreach ($class->getMethods() as $method) {
            if (! $method->isStatic() || ! $method->isPublic() || $method->isAbstract()) {
                continue;
            }

            $parameter = $this->plainInput($method);
            $signature = $parameter instanceof Node\Param ? $this->callbackSignature($parameter, $method->returnType) : null;
            if ($signature !== null) {
                $methods[$method->name->toLowerString()] = $signature;
            }
        }

        return $methods;
    }

    /**
     * Preserve the caller's spelling in advice, including its import alias.
     *
     * @param Forwarders $facts
     */
    private function recordArrow(Expr\ArrowFunction $arrow, Expr\MethodCall|Expr\StaticCall $call, string $source, array &$facts): void
    {
        $input = $this->plainInput($arrow);
        if (! $call->name instanceof Node\Identifier || ! $input instanceof Node\Param || ! $this->doesForwardInput($input, $call)) {
            return;
        }

        $name = $call->name->toString();
        $position = ['line' => $arrow->getStartLine(), 'name' => substr($source, $call->getStartFilePos(), $call->name->getEndFilePos() - $call->getStartFilePos() + 1)];
        $owner = $call instanceof Expr\StaticCall ? $call->class : null;
        if ($owner instanceof Node\Name && ! $owner->isSpecialClassName()) {
            $signature = $this->callbackSignature($input, $arrow->returnType);
            if ($signature !== null) {
                $facts['calls'][] = $position + ['class' => $owner->toLowerString(), 'method' => strtolower($name), 'signature' => $signature];
            }

            return;
        }

        $target = $this->localTarget($arrow, $call, $name);
        if ($target instanceof Stmt\ClassMethod && $this->hasSameSignature($input, $arrow, $target, $source)) {
            $facts['local'][] = $position;
        }
    }

    /**
     * A nested callable can rebind the instance, and late static binding can change the target.
     */
    private function localTarget(Expr\ArrowFunction $arrow, Expr\MethodCall|Expr\StaticCall $call, string $name): ?Stmt\ClassMethod
    {
        $scope = $this->arrowScope($arrow);
        if (! $scope instanceof Stmt\ClassMethod) {
            return null;
        }

        /** @var Stmt\ClassLike $class */
        $class = $scope->getAttribute(self::PARENT_ATTRIBUTE);
        $target = $class->getMethod($name);
        if (! $target instanceof Stmt\ClassMethod || $target->isAbstract()) {
            return null;
        }

        if ($call instanceof Expr\StaticCall) {
            $self = $call->class instanceof Node\Name && $call->class->toLowerString() === 'self';

            return $self && $target->isStatic() ? $target : null;
        }

        return $this->isPrivateReceiver($scope, $arrow, $call, $target) ? $target : null;
    }

    /**
     * Stop at the nearest callable rather than borrowing an outer method's receiver.
     */
    private function arrowScope(Expr\ArrowFunction $arrow): ?Stmt\ClassMethod
    {
        /** @var Node|null $scope */
        $scope = $arrow->getAttribute(self::PARENT_ATTRIBUTE);
        while ($scope instanceof Node && ! $scope instanceof Node\FunctionLike) {
            $scope = $scope->getAttribute(self::PARENT_ATTRIBUTE);
        }

        return $scope instanceof Stmt\ClassMethod ? $scope : null;
    }

    /**
     * A private instance method cannot be replaced through an override.
     */
    private function isPrivateReceiver(Stmt\ClassMethod $scope, Expr\ArrowFunction $arrow, Expr\MethodCall $call, Stmt\ClassMethod $target): bool
    {
        $instance = ! $scope->isStatic() && ! $arrow->static && $call->var instanceof Expr\Variable && $call->var->name === 'this';

        return $instance && $target->isPrivate() && ! $target->isStatic();
    }

    /**
     * Named arguments, unpacking and partial applications may change binding.
     */
    private function doesForwardInput(Node\Param $input, Expr\MethodCall|Expr\StaticCall $call): bool
    {
        $argument = count($call->args) === 1 ? array_values($call->args)[0] : null;
        if (! $argument instanceof Node\Arg || $argument->name instanceof Node\Identifier || $argument->unpack || $argument->byRef) {
            return false;
        }

        return $input->var instanceof Expr\Variable && $argument->value instanceof Expr\Variable && $input->var->name === $argument->value->name;
    }

    /**
     * Parameter metadata, references and defaults belong to the wrapper signature.
     */
    private function plainInput(Expr\ArrowFunction|Stmt\ClassMethod $method): ?Node\Param
    {
        $parameter = array_values($method->params)[0] ?? null;
        if (! $parameter instanceof Node\Param || $method->byRef || count($method->params) !== 1) {
            return null;
        }

        return $parameter->byRef || $parameter->variadic || $parameter->default instanceof Node || $parameter->attrGroups !== [] ? null : $parameter;
    }

    /**
     * Local declarations share imports and relative type names.
     */
    private function hasSameSignature(Node\Param $input, Expr\ArrowFunction $arrow, Stmt\ClassMethod $target, string $source): bool
    {
        $parameter = $this->plainInput($target);
        if (! $parameter instanceof Node\Param) {
            return false;
        }

        $spelling = static fn (?Node $type): string => $type instanceof Node
            ? substr($source, $type->getStartFilePos(), $type->getEndFilePos() - $type->getStartFilePos() + 1)
            : '';

        return $spelling($input->type) === $spelling($parameter->type)
            && $spelling($arrow->returnType) === $spelling($target->returnType);
    }

    /**
     * Only resolved, scope-independent types can be compared across imports.
     */
    private function callbackSignature(Node\Param $parameter, ?Node $result): ?string
    {
        $types = [];
        foreach ([$parameter->type, $result] as $type) {
            if ($type instanceof Node\Name && ! $type->isSpecialClassName()) {
                $types[] = '\\'.$type->toLowerString();

                continue;
            }

            if ($type instanceof Node && ! $type instanceof Node\Identifier) {
                return null;
            }

            $types[] = $type?->toLowerString() ?? '';
        }

        return implode(':', $types);
    }

    /**
     * Keep named accessor calls as scalars for resolution after all declarations are known.
     *
     * @param list<Node> $nodes
     *
     * @return list<array{class: string|null, method: string, line: int}>
     */
    private function staticAccessors(array $nodes): array
    {
        $calls = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, Expr\StaticCall::class) as $call) {
            if (! $call->class instanceof Node\Name || ! $call->name instanceof Node\Identifier || ! CallableIdentity::isInvocation($call)) {
                continue;
            }

            $method = $call->name->toLowerString();
            if (in_array($method, ['instance', 'getinstance'], true)) {
                $class = $this->referencedClass($call->class);
                $calls[] = ['class' => $class === null ? null : strtolower($class), 'method' => $method, 'line' => $call->getStartLine()];
            }
        }

        return $calls;
    }

    /**
     * Late-bound receivers can select overrides outside the lexical declaration.
     */
    private function referencedClass(Node\Name $class): ?string
    {
        if (! $class->isSpecialClassName()) {
            return $class->toString();
        }

        $name = $class->toLowerString();
        $owner = $class->getAttribute(self::PARENT_ATTRIBUTE);
        while ($owner instanceof Node && ! $owner instanceof Stmt\Class_) {
            $owner = $owner->getAttribute(self::PARENT_ATTRIBUTE);
        }

        if (! $owner instanceof Stmt\Class_ || ($name === 'static' && ! $owner->isFinal())) {
            return null;
        }

        return $name === 'parent' ? $owner->extends?->toString() : $owner->namespacedName?->toString();
    }
}
