<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Usage;

use Cosmira\Soda\Analysis\ParserException;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;

/**
 * Collects observed positional calls on locally constructed bounded receiver families.
 *
 * @phpstan-import-type MethodSignature from \Cosmira\Soda\Analysis\InheritedParameterContracts
 * @phpstan-import-type TaskCall from \Cosmira\Soda\Analysis\InheritedParameterContracts
 * @phpstan-import-type Dispatch from \Cosmira\Soda\Analysis\InheritedParameterContracts
 * @phpstan-import-type FieldFlow from \Cosmira\Soda\Analysis\InheritedParameterContracts
 * @phpstan-import-type FieldStore from \Cosmira\Soda\Analysis\InheritedParameterContracts
 * @phpstan-import-type FieldSource from \Cosmira\Soda\Analysis\InheritedParameterContracts
 *
 * @internal
 */
trait FactoryParameterDispatch
{
    use FactoryReceiverBinding, FactorySignatures;

    /**
     * Distinguish late binding from a fixed class call.
     */
    abstract private static function isReplaceableClassCall(Node $owner, Stmt\ClassLike $class, ClassMethod $method): bool;

    /**
     * Exclude sealed declarations from runtime selection.
     */
    abstract private static function isOverridable(Stmt\ClassLike $class, ClassMethod $target): bool;

    /**
     * Both operators supply the same positional arguments when the receiver exists.
     *
     * @return array<int, Expr\MethodCall|Expr\NullsafeMethodCall>
     */
    private static function instanceCalls(ClassMethod $method): array
    {
        $finder = new NodeFinder;
        $nodes = $method->stmts ?? [];

        return [...$finder->findInstanceOf($nodes, Expr\MethodCall::class), ...$finder->findInstanceOf($nodes, Expr\NullsafeMethodCall::class)];
    }

    /**
     * Keep literal or bounded method names only when dispatched on the declaring receiver.
     *
     * @return list<string>
     */
    private static function factoryPatterns(Stmt\ClassLike $class): array
    {
        $patterns = [];
        foreach ($class->getMethods() as $method) {
            $assignments = null;
            foreach (self::instanceCalls($method) as $call) {
                if (self::dispatchVariable($call, $method) === null) {
                    continue;
                }

                $assignments ??= (new NodeFinder)->findInstanceOf($method->stmts ?? [], Assign::class);
                $assignment = self::ownSelector($call, $method, $assignments);
                if (! $assignment instanceof Assign
                    || ! self::doesAssignmentDominate($assignment, $call)
                    || self::hasOpaqueBindings($method, $assignment->getEndFilePos(), $call->getStartFilePos())) {
                    continue;
                }

                $pattern = self::selectorPattern($assignment->expr, null);
                if ($pattern !== null && str_replace('.*', '', $pattern) !== '') {
                    $patterns[] = '/^'.$pattern.self::PATTERN_END;
                }
            }
        }

        return array_values(array_unique($patterns));
    }

    /**
     * Literal receiver calls establish exact hooks without a computed selector.
     *
     * @param array<string, MethodSignature> $methods
     *
     * @return array<string, true>
     */
    private static function directHooks(Stmt\ClassLike $class, array $methods): array
    {
        $hooks = [];
        $finder = new NodeFinder;
        foreach ($class->getMethods() as $method) {
            $nodes = $method->stmts ?? [];
            foreach ($finder->find($nodes, static fn (Node $node): bool => self::isInstanceCall($node) || $node->getType() === 'Expr_StaticCall') as $call) {
                $hook = self::calledHook($call, $class, $method);
                if ($hook === null) {
                    continue;
                }

                [$name, $late] = $hook;
                $target = $methods[$name] ?? null;
                if ($target !== null && ($target['overridable'] || ($late && $target['private']))) {
                    $hooks[$name] = true;
                }
            }
        }

        return $hooks;
    }

    /**
     * Each finite loop retains its declaring caller so composition can select the actual body.
     *
     * @return list<TaskCall>
     */
    private static function taskDispatch(Stmt\ClassLike $class): array
    {
        if (! $class->name instanceof Identifier) {
            return [];
        }

        $owner = strtolower(($class->namespacedName ?? $class->name)->toString());
        $calls = [];
        foreach ($class->getMethods() as $method) {
            foreach (self::sharedTaskCalls($method) as $call) {
                $calls[] = $call + ['caller' => $owner.'::'.$method->name->toLowerString()];
            }
        }

        return $calls;
    }

    /**
     * A declared instance default can supply an observed task loop before any field writes.
     *
     * @return array<string, list<string>>
     */
    private static function taskLists(Stmt\ClassLike $class): array
    {
        $lists = [];
        foreach ($class->getProperties() as $property) {
            if ($property->isStatic() || $property->isPublic() || ($property->hooks ?? []) !== []) {
                continue;
            }

            foreach ($property->props as $item) {
                $default = $item->default;
                $tasks = $default === null ? [] : self::literalTasks($default);
                $name = $item->name->toString();
                if ($tasks !== [] && self::isStableTaskList($name, $class)) {
                    $lists[$name] = $tasks;
                }
            }
        }

        return $lists;
    }

    /**
     * Element mutation and receiver aliases can invalidate a literal default without replacing the field.
     */
    private static function isStableTaskList(string $field, Stmt\ClassLike $class): bool
    {
        foreach ($class->getMethods() as $method) {
            if (self::doesEscapeTaskReceiver($method)) {
                return false;
            }

            foreach ((new NodeFinder)->findInstanceOf($method->stmts ?? [], Expr\PropertyFetch::class) as $reference) {
                if (self::ownProperty($reference) !== $field || ! self::isSameClassScope($reference, $method)) {
                    continue;
                }

                if (self::variableGuard(self::storageReference($reference), null) === null) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * A top-level factory binding dominates later calls, including calls in conditional branches.
     *
     * @param Node[] $nodes
     *
     * @throws ParserException
     *
     * @return list<Dispatch>
     */
    private static function parameterDispatch(Stmt\ClassLike $class, array $nodes): array
    {
        $dispatches = [];
        foreach ($class->getMethods() as $method) {
            $calls = self::instanceCalls($method);
            if ($calls === [] || self::hasOpaqueBindings($method)) {
                continue;
            }

            array_push($dispatches, ...self::methodDispatch($class, $method, $nodes, $calls), ...self::ownMethodDispatch($class, $method, $calls));
        }

        return $dispatches;
    }

    /**
     * Each receiver binding belongs to one lexical method body.
     *
     * @param Node[]                                              $nodes
     * @param array<int, Expr\MethodCall|Expr\NullsafeMethodCall> $calls
     *
     * @throws ParserException
     *
     * @return list<Dispatch>
     */
    private static function methodDispatch(Stmt\ClassLike $class, ClassMethod $method, array $nodes, array $calls): array
    {
        $dispatches = [];
        foreach ($method->stmts ?? [] as $statement) {
            $assignment = $statement instanceof Stmt\Expression ? $statement->expr : null;
            if (! $assignment instanceof Assign) {
                continue;
            }

            $bound = self::factoryBinding($assignment, $class, $nodes, $method);
            if ($bound === null) {
                continue;
            }

            $guards = self::bindingGuards($assignment, $method);
            if ($guards === null) {
                continue;
            }

            foreach ($calls as $call) {
                $name = self::boundMethodName($call, $assignment, $method);
                if ($name !== null) {
                    $dispatches[] = ['type' => $bound, 'method' => $name, 'arity' => count($call->args), 'guards' => $guards];
                }
            }
        }

        return $dispatches;
    }

    /**
     * Computed calls on this instance can require protected trait implementation slots.
     *
     * @param array<int, Expr\MethodCall|Expr\NullsafeMethodCall> $calls
     *
     * @return list<Dispatch>
     */
    private static function ownMethodDispatch(Stmt\ClassLike $class, ClassMethod $method, array $calls): array
    {
        if (! $class->name instanceof Identifier) {
            return [];
        }

        $owner = ($class->namespacedName ?? $class->name)->toLowerString();
        $dispatches = [];
        $assignments = null;
        foreach ($calls as $call) {
            $selector = $call->name;
            if ($selector instanceof Identifier || ! self::isOwnPositionalCall($call, $method)) {
                continue;
            }

            $assignments ??= (new NodeFinder)->findInstanceOf($method->stmts ?? [], Assign::class);
            $assignment = self::ownSelector($call, $method, $assignments);
            $pattern = self::boundedSelector($assignment->expr ?? $selector, $method);
            $guards = $assignment instanceof Assign ? self::selectorGuards($assignment, $call, $method) : [];
            if ($pattern !== null && $guards !== null) {
                $dispatches[] = ['caller' => $owner.'::'.$method->name->toLowerString(), 'property' => self::ownProperty($call->var), 'method' => $pattern, 'arity' => count($call->args), 'guards' => $guards];
            }
        }

        return $dispatches;
    }

    /**
     * One preceding lexical assignment must select the method on this receiver.
     *
     * @param Assign[] $assignments
     */
    private static function ownSelector(Expr\MethodCall|Expr\NullsafeMethodCall $call, ClassMethod $method, array $assignments): ?Assign
    {
        $selector = $call->name;
        if (! $selector instanceof Expr\Variable) {
            return null;
        }

        $matches = array_filter($assignments, static fn (Assign $node): bool => $node->var instanceof Expr\Variable
            && $node->var->name === $selector->name && $node->getEndFilePos() < $call->getStartFilePos() && self::isOwnedBy($node, $method));

        return count($matches) === 1 ? array_pop($matches) : null;
    }

    /**
     * Only a positional invocation on this lexical instance establishes its protocol.
     */
    private static function isOwnPositionalCall(Expr\MethodCall|Expr\NullsafeMethodCall $call, ClassMethod $method): bool
    {
        $isThis = ($call->var instanceof Expr\Variable && $call->var->name === self::THIS_VARIABLE) || self::ownProperty($call->var) !== null;

        return $isThis && ! $method->isStatic() && self::isOwnedBy($call, $method) && self::hasPositionalArguments($call);
    }

    /**
     * An unconditional assignment or an evaluated native guard must dominate the invocation.
     *
     * @return list<string>|null
     */
    private static function selectorGuards(Assign $assignment, Expr\MethodCall|Expr\NullsafeMethodCall $call, ClassMethod $method): ?array
    {
        $guards = self::bindingGuards($assignment, $method, $call);
        if ($guards === null) {
            return null;
        }

        if (self::doesAssignmentDominate($assignment, $call)) {
            return $guards;
        }

        $guard = self::assignmentGuard($assignment);
        if ($guard === null || ! self::isInsideCondition($call, $guard['condition'])) {
            return null;
        }

        return [...$guards, $guard['shadow']];
    }

    /**
     * A for initializer runs before the body, while a sibling assignment precedes later statements.
     */
    private static function doesAssignmentDominate(Assign $assignment, Node $call): bool
    {
        $statement = self::parentOf($assignment);
        if ($statement?->getType() === 'Stmt_For') {
            /** @var Stmt\For_ $statement */
            return in_array($assignment, $statement->init, true) && self::isInsideCondition($call, $statement);
        }

        $block = $statement instanceof Stmt\Expression ? self::parentOf($statement) : null;

        // A sole assignment in a do loop runs before both the test and the next statement.
        if ($block?->getType() === 'Stmt_Do' && (get_object_vars($block)['stmts'] ?? null) === [$statement]) {
            $block = self::parentOf($block);
        }

        return $block instanceof Node && self::isInsideCondition($call, $block);
    }

    /**
     * An observed virtual call preserves the factory's replaceable implementation.
     *
     * @return array{string, bool}|null
     */
    private static function calledHook(Node $call, Stmt\ClassLike $class, ClassMethod $method): ?array
    {
        $fields = get_object_vars($call);
        $name = ($fields['name'] ?? null) instanceof Node ? self::literalMember($fields['name']) : null;
        if ($name === null || ! self::isInvokedBy($call, $method)) {
            return null;
        }

        if (self::isInstanceCall($call)) {
            return ! $method->isStatic() && self::variableName($call->var) === self::THIS_VARIABLE ? [strtolower($name), false] : null;
        }

        return ($fields['class'] ?? null) instanceof Node && self::isReplaceableClassCall($fields['class'], $class, $method)
            ? [strtolower($name), true] : null;
    }

    /**
     * Match the actual local factory declaration rather than an unrelated same-named method.
     *
     * @param Node[] $nodes
     *
     * @throws ParserException
     */
    private static function factoryBinding(Assign $expression, Stmt\ClassLike $class, array $nodes, ClassMethod $method): ?string
    {
        if (! $expression->var instanceof Expr\Variable || ! is_string($expression->var->name)) {
            return null;
        }

        $call = $expression->expr;
        if (! self::isInstanceCall($call)) {
            return null;
        }

        $name = self::localFactoryName($call);
        $factory = $name === null ? null : $class->getMethod($name);

        return $factory instanceof ClassMethod && self::isComputedFactory($factory, $call, $class, $method) ? self::returnedClass($factory, $class, $nodes) : null;
    }

    /**
     * This receiver selects the declaration whose return bound was read.
     */
    private static function localFactoryName(Expr\MethodCall|Expr\NullsafeMethodCall $call): ?string
    {
        $isThis = $call->var instanceof Expr\Variable && $call->var->name === self::THIS_VARIABLE;

        return $isThis && self::hasPositionalArguments($call) ? self::literalMember($call->name) : null;
    }

    /**
     * Open inputs and a virtual computed factory preserve a possible receiver family.
     */
    private static function isComputedFactory(ClassMethod $factory, Expr\MethodCall|Expr\NullsafeMethodCall $call, Stmt\ClassLike $class, ClassMethod $caller): bool
    {
        if ($call->args === []) {
            return false;
        }

        foreach ($call->getArgs() as $argument) {
            if (! self::isIncomingArgument($argument, $caller)) {
                return false;
            }
        }

        foreach ($factory->stmts ?? [] as $statement) {
            if ($statement instanceof Stmt\Return_) {
                return $statement->expr instanceof Expr\New_ && self::hasOpenConstruction($statement->expr, $factory, $call, $class);
            }
        }

        return false;
    }

    /**
     * A closed factory must construct its provided class parameter directly.
     */
    private static function hasOpenConstruction(Expr\New_ $instance, ClassMethod $factory, Expr\MethodCall|Expr\NullsafeMethodCall $call, Stmt\ClassLike $class): bool
    {
        $selector = $instance->class;
        if (! $selector instanceof Expr\Variable) {
            return false;
        }

        if (self::isOverridable($class, $factory)) {
            return true;
        }

        $parameters = array_column(array_column($factory->params, 'var'), 'name');
        $position = array_search($selector->name, $parameters, true);

        return count(self::executable($factory->stmts ?? [])) === 1 && $position !== false && $position < count($call->args);
    }

    /**
     * Unknown consumers and local aliases can write this instance's protected task list.
     */
    private static function doesEscapeTaskReceiver(ClassMethod $method): bool
    {
        if (self::hasTaskScopeSnapshot($method)) {
            return true;
        }

        foreach ((new NodeFinder)->findInstanceOf($method->stmts ?? [], Expr\Variable::class) as $variable) {
            if ($variable->name !== self::THIS_VARIABLE || ! self::isSameClassScope($variable, $method)) {
                continue;
            }

            $parent = self::parentOf($variable);
            $isReceiver = self::isMemberAccess($parent) && $parent->var === $variable;
            if (! $isReceiver) {
                return true;
            }
        }

        return false;
    }

    /**
     * A direct member access can use the current receiver without passing it as an argument.
     *
     * @phpstan-assert-if-true Expr\MethodCall|Expr\NullsafeMethodCall|Expr\PropertyFetch $node
     */
    private static function isMemberAccess(mixed $node): bool
    {
        return self::isInstanceCall($node) || $node instanceof Expr\PropertyFetch;
    }

    /**
     * Field writers and pure getters remain scalar source facts until composition selects their bodies.
     *
     * @return array<string, FieldFlow>
     */
    private static function fieldFlows(Stmt\ClassLike $class): array
    {
        $flows = [];
        foreach ($class->getMethods() as $method) {
            $statements = self::executable($method->stmts ?? []);
            $flow = ['return' => self::returnedField($method, $statements), 'writes' => [], 'blocked' => self::hasOpaqueBindings($method) ? ['*' => true] : [], 'guards' => [], 'receiverEscapes' => self::doesEscapeTaskReceiver($method)];
            foreach ((new NodeFinder)->findInstanceOf($statements, Expr\PropertyFetch::class) as $property) {
                self::fieldReference($property, $method, $flow);
            }

            foreach ($method->params as $parameter) {
                $variable = $parameter->var;
                if ($parameter->isPromoted() && $variable instanceof Expr\Variable && is_string($variable->name)) {
                    $field = $variable->name;
                    $source = self::parameterSource($variable, $method);
                    self::recordFieldWrite($flow['writes'], $field, ['source' => $source, 'constructor' => true, 'setter' => $statements === [], 'prefix' => []]);
                }
            }

            if (array_filter($flow, static fn (string|bool|array|null $value): bool => (bool) $value) !== []) {
                $flows[$method->name->toLowerString()] = $flow;
            }
        }

        return $flows;
    }

    /**
     * A zero-argument pure getter reads its field without changing the receiver state.
     *
     * @param list<Stmt> $body
     */
    private static function returnedField(ClassMethod $method, array $body): ?string
    {
        if ($method->isStatic() || $method->byRef || $method->params !== []) {
            return null;
        }

        return count($body) === 1 && $body[0] instanceof Stmt\Return_ ? self::ownProperty($body[0]->expr) : null;
    }

    /**
     * Foreign instances and computed field names have no owned storage identity.
     */
    private static function ownProperty(?Node $property): ?string
    {
        if (! $property instanceof Expr\PropertyFetch || ! $property->var instanceof Expr\Variable || $property->var->name !== self::THIS_VARIABLE) {
            return null;
        }

        return self::literalMember($property->name);
    }

    /**
     * Unknown reference calls and nested field writes cannot preserve an earlier receiver binding.
     *
     * @param FieldFlow $flow
     */
    private static function fieldReference(Expr\PropertyFetch $property, ClassMethod $method, array &$flow): void
    {
        if (! $property->var instanceof Expr\Variable || $property->var->name !== self::THIS_VARIABLE || ! self::isSameClassScope($property, $method)) {
            return;
        }

        $field = self::ownProperty($property) ?? '*';
        $parent = self::parentOf($property);
        if ($parent instanceof Assign && $parent->var === $property && self::isOwnedBy($property, $method)) {
            self::recordFieldWrite($flow['writes'], $field, self::fieldStore($parent, $method));

            return;
        }

        $guard = self::variableGuard(self::storageReference($property), null);
        if ($guard === null) {
            $flow['blocked'] += [$field => true];

            return;
        }

        if ($guard !== '') {
            $flow['guards'][] = $guard;
        }
    }

    /**
     * A nested class owns a different this instance, while nested closures may still write this field.
     */
    private static function isSameClassScope(Node $node, ClassMethod $method): bool
    {
        $owner = self::parentOf($node);
        while ($owner instanceof Node && ! $owner instanceof Stmt\ClassLike) {
            $owner = self::parentOf($owner);
        }

        return $owner === self::parentOf($method);
    }

    /**
     * Public construction can wire an incoming object before any conditional initialization.
     *
     * @return FieldStore
     */
    private static function fieldStore(Assign $assignment, ClassMethod $method): array
    {
        $body = self::executable($method->stmts ?? []);
        $prefix = self::fieldPrefix($assignment, $method, $body);
        $source = $prefix === null ? null : self::fieldSource($assignment->expr, $method);
        $last = count($body) === 2 ? end($body) : null;
        $returnsThis = $last instanceof Stmt\Return_ && $last->expr instanceof Expr\Variable && $last->expr->name === self::THIS_VARIABLE;
        $pure = ($body[0] ?? null) === self::parentOf($assignment) && (count($body) === 1 || $returnsThis);

        return ['source' => $source, 'constructor' => $method->name->toLowerString() === '__construct', 'setter' => $pure && ($source['getter'] ?? null) === null, 'prefix' => $prefix ?? []];
    }

    /**
     * Prior wiring must be a plain parameter store; effects cannot establish the input's original state.
     *
     * @param list<Stmt> $body
     *
     * @return array<string, string>|null
     */
    private static function fieldPrefix(Assign $assignment, ClassMethod $method, array $body): ?array
    {
        if ($method->isStatic() || $method->byRef) {
            return null;
        }

        $prefix = [];
        foreach ($body as $statement) {
            $expression = $statement instanceof Stmt\Expression ? $statement->expr : null;
            if ($expression === $assignment) {
                return $prefix;
            }

            if (! $expression instanceof Assign) {
                return null;
            }

            $field = self::ownProperty($expression->var);
            $source = self::prefixSource($expression, $method);
            if ($field === null || $source === null || array_key_exists($field, $prefix)) {
                return null;
            }

            $prefix[$field] = $source['type'];
        }

        return null;
    }

    /**
     * A preceding plain input store preserves the incoming dependency's identity.
     *
     * @return FieldSource|null
     */
    private static function prefixSource(Assign $assignment, ClassMethod $method): ?array
    {
        return $assignment->expr instanceof Expr\Variable ? self::parameterSource($assignment->expr, $method) : null;
    }

    /**
     * Keep writes grouped by their declared field instead of conflating same-named methods.
     *
     * @param array<string, list<FieldStore>> $writes
     * @param FieldStore                      $write
     */
    private static function recordFieldWrite(array &$writes, string $field, array $write): void
    {
        $writes[$field][] = $write;
    }

    /**
     * A dependency getter must be called on the unchanged incoming native object.
     *
     * @return FieldSource|null
     */
    private static function fieldSource(Node $value, ClassMethod $method): ?array
    {
        if ($value instanceof Expr\Variable) {
            return self::parameterSource($value, $method);
        }

        if (! self::isInstanceCall($value) || ! $value->var instanceof Expr\Variable || $value->args !== []) {
            return null;
        }

        $getter = self::literalMember($value->name);
        $source = self::parameterSource($value->var, $method);

        return $source === null || $getter === null ? null : $source + ['getter' => strtolower($getter)];
    }

    /**
     * Only original native parameters establish an open object input.
     *
     * @return array{type: string}|null
     */
    private static function parameterSource(Expr\Variable $value, ClassMethod $method): ?array
    {
        if (self::doesParameterEscape($value, $method)) {
            return null;
        }

        foreach ($method->params as $parameter) {
            if ($parameter->variadic || $parameter->byRef) {
                continue;
            }

            $bound = self::nativeClass($parameter->type);
            if ($bound !== null && $parameter->var instanceof Expr\Variable && $parameter->var->name === $value->name) {
                return ['type' => $bound];
            }
        }

        return null;
    }

    /**
     * Aliases, writes and prior receiver operations can replace an incoming object's stored value.
     */
    private static function doesParameterEscape(Expr\Variable $value, ClassMethod $method): bool
    {
        foreach ((new NodeFinder)->findInstanceOf($method->stmts ?? [], Expr\Variable::class) as $variable) {
            $parent = self::parentOf($variable);
            $escapes = self::doesEscapeInput($variable) || self::isMemberAccess($parent);
            if ($variable->name === $value->name && $variable->getStartFilePos() < $value->getStartFilePos() && self::isBindingReference($variable, $method) && $escapes) {
                return true;
            }
        }

        return false;
    }

    /**
     * Named or unpacked arguments do not establish a contiguous positional prefix.
     */
    private static function boundMethodName(Expr\MethodCall|Expr\NullsafeMethodCall $call, Assign $assignment, ClassMethod $method): ?string
    {
        $name = self::literalMember($call->name);
        if ($name === null || $call->getStartFilePos() <= $assignment->getEndFilePos()) {
            return null;
        }

        $same = $call->var instanceof Expr\Variable && $assignment->var instanceof Expr\Variable && $call->var->name === $assignment->var->name;

        return self::isOwnedBy($call, $method) && $same && self::hasPositionalArguments($call) ? strtolower($name) : null;
    }
}
