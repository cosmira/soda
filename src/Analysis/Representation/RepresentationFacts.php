<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Representation;

use Cosmira\Soda\Analysis\Complexity\StatementLists;
use PhpParser\Node;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Return_;
use PhpParser\NodeFinder;

/**
 * Bounded scalar syntax facts for representation flow; no AST survives collection.
 *
 * @phpstan-import-type CatchCall from RepresentationCallSyntax
 *
 * @phpstan-type Operand array{op: string, line: int, name?: string, value?: mixed, ...}
 * @phpstan-type Input array{name: ?string, value: Operand, unpack: bool, byRef: bool}
 * @phpstan-type Item array{key: array{op: 'literal', line: int, value: int|string, type: 'int'|'string'}|null, value: Operand}
 * @phpstan-type CallSite array{op: 'call', line: int, name: string, receiver: ?Operand, class: ?string, kind: string, args: list<Input>}
 * @phpstan-type Expression CallSite
 *   |array{op: 'literal', line: int, type: string, value: scalar|null}
 *   |array{op: 'variable', line: int, name: string}
 *   |array{op: 'property', line: int, name: string, receiver: Operand}
 *   |array{op: 'new', line: int, class: ?string, args: list<Input>}
 *   |array{op: 'array', line: int, items: list<Item>}
 *   |array{op: 'binary', line: int, operator: string, left: Operand, right: Operand}
 *   |array{op: 'cast', line: int, type: string, value: Operand}
 *   |array{op: 'unknown', line: int, reason: string}
 * @phpstan-type Parameter array{name: string, type: ?string, byRef: bool, variadic: bool, default: ?Expression}
 * @phpstan-type Statement array{op: 'barrier', reason: string, line: int}
 *   |array{op: 'return'|'expression', value: ?Expression, line: int}
 *   |array{op: 'assign', target: Expression, value: Expression, line: int}
 * @phpstan-type Routine array{
 *   id: string, name: string, class: ?string, line: int, visibility: string, static: bool, final: bool,
 *   parameters: list<Parameter>, returnType: ?string, byRef: bool, statements: list<Statement>, terminal: bool, ...
 * }
 * @phpstan-type Declaration array{
 *   name: string, final: bool, abstract: bool, readonly: bool, eligible: bool, standalone: bool, declared: bool,
 *   properties: array<string, ?string>, readonlyProperties: list<string>, publicProperties: list<string>,
 *   constructor: ?string, methods: array<string, string>, ...
 * }
 * @phpstan-type Truncation array{callable: string, line: int, reason: string, limit: int}
 * @phpstan-type Collected array{
 *   types: array<string, Declaration>, callables: array<string, Routine>, truncated: list<Truncation>,
 *   catchCalls: array<int, CatchCall>, returnedCatches: array<int, true>
 * }
 */
final class RepresentationFacts
{
    use RepresentationCallSyntax;

    /**
     * Bound retained syntax facts for each callable independently.
     */
    private const MAX_FACTS = 512;

    /**
     * Variadic calls are opaque to representation tracking, but their bodies still execute.
     */
    private const VARIADIC_PARAMETER = 'variadic parameter';

    /**
     * Collection reason marking a same-file redeclaration of one identity.
     */
    private const DUPLICATE_DECLARATION = 'Ambiguous duplicate declaration.';

    /**
     * Collection reason marking a conditional or nested declaration.
     */
    private const CONDITIONAL_DECLARATION = 'Conditional or nested declaration.';

    /**
     * Scalar IR discriminant for a plain local binding.
     */
    private const VALUE_VARIABLE = 'variable';

    /**
     * Scalar IR discriminant for an unresolved statement boundary.
     */
    private const STATEMENT_BARRIER = 'barrier';

    /**
     * Index scalar declarations and preserve explicit gaps for unsafe declarations.
     *
     * @param list<Node> $nodes
     *
     * @return Collected
     */
    public static function collect(array $nodes): array
    {
        $types = [];
        $callables = [];
        $truncated = [];
        $unconditional = self::unconditional($nodes);
        self::classes($nodes, $unconditional, $types, $callables, $truncated);
        self::functions($nodes, $unconditional, $callables, $truncated);

        return ['types' => $types, 'callables' => $callables, 'truncated' => $truncated, ...self::catchOutcomes($nodes)];
    }

    /**
     * Collect deferred static calls and local fallback proofs in one traversal.
     *
     * @param Node[] $nodes
     *
     * @return array{catchCalls: array<int, CatchCall>, returnedCatches: array<int, true>}
     */
    private static function catchOutcomes(array $nodes): array
    {
        $calls = [];
        $returned = [];
        foreach (self::tries($nodes) as [$try, $following, $parent, $scope, $class]) {
            $retry = self::retryCatch($try, $parent, $scope);
            if ($retry !== null) {
                $returned[$retry] = true;

                continue;
            }

            foreach ($try->catches as $catch) {
                $position = $catch->getStartFilePos();
                $body = StatementLists::executable($catch->stmts);
                $call = self::catchCall(count($body) === 1 && $body[0] instanceof Stmt\Expression ? $body[0]->expr : null);
                if ($call !== null) {
                    $calls[$position] = [
                        'types' => array_map(self::nativeName(...), array_values($catch->types)),
                        'line'  => $catch->getStartLine(),
                    ] + $call;
                }

                if (self::doesReturnCatchValue($body, $following, $class)) {
                    $returned[$position] = true;
                }
            }
        }

        // A nested try can precede its enclosing catch in source order.
        ksort($calls);

        return ['catchCalls' => $calls, 'returnedCatches' => $returned];
    }

    /**
     * A finite selector retry returns a value or reaches an explicit exhaustion throw.
     */
    private static function retryCatch(Stmt\TryCatch $try, ?Node $loop, ?Node $scope): ?int
    {
        if (! $loop instanceof Stmt\Foreach_) {
            return null;
        }

        $attempt = self::retryAttempt($try, $loop);
        if (! $attempt instanceof Node\Expr) {
            return null;
        }

        if (! $scope instanceof Stmt\ClassMethod && ! $scope instanceof Stmt\Function_) {
            return null;
        }

        $catch = array_values($try->catches)[0] ?? null;
        $name = $catch?->var?->name;
        if ($catch === null || ! is_string($name) || StatementLists::executable($catch->stmts) !== []) {
            return null;
        }

        $outcome = self::retryThrow($loop, $scope, $name);
        if ($outcome === null) {
            return null;
        }

        [$failure, $failurePosition] = $outcome;

        return self::hasRetryValues($attempt, $loop, $failure, $name, $failurePosition)
            ? $catch->getStartFilePos() : null;
    }

    /**
     * The loop must only attempt a value-returning operation and advance after one empty handler.
     */
    private static function retryAttempt(Stmt\TryCatch $try, Stmt\Foreach_ $loop): ?Node\Expr
    {
        if ($try->finally instanceof Node || count($try->catches) !== 1 || StatementLists::executable($loop->stmts) !== [$try]) {
            return null;
        }

        if ($loop->byRef || $loop->keyVar instanceof Node) {
            return null;
        }

        $body = StatementLists::executable($try->stmts);
        $attempt = $body[0] ?? null;

        return count($body) === 1 && $attempt instanceof Return_ ? $attempt->expr : null;
    }

    /**
     * Exhaustion must throw the local failure without sharing it through a reference.
     *
     * @return array{Throw_, ?int}|null
     */
    private static function retryThrow(Stmt\Foreach_ $loop, Stmt\ClassMethod|Stmt\Function_ $scope, string $name): ?array
    {
        $failurePosition = null;
        foreach (array_values($scope->params) as $position => $parameter) {
            if (self::parameterName($parameter->var) !== $name) {
                continue;
            }

            if ($parameter->byRef) {
                return null;
            }

            $failurePosition = $parameter->variadic ? null : $position;
        }

        $body = StatementLists::executable($scope->stmts ?? []);
        $last = $body[1] ?? null;
        if (count($body) !== 2 || $body[0] !== $loop || ! $last instanceof Stmt\Expression) {
            return null;
        }

        return $last->expr instanceof Throw_ ? [$last->expr, $failurePosition] : null;
    }

    /**
     * Bounded scalar syntax preserves the selector and final error bindings without retaining ASTs.
     */
    private static function hasRetryValues(Node\Expr $attempt, Stmt\Foreach_ $loop, Throw_ $failure, string $name, ?int $failurePosition): bool
    {
        $remaining = self::MAX_FACTS;
        $iterable = self::expression($loop->expr, null, $remaining);
        $input = $iterable['value'] ?? [];
        if ($iterable['op'] !== 'cast' || $iterable['type'] !== 'array' || ($input['op'] ?? null) !== self::VALUE_VARIABLE) {
            return false;
        }

        $selector = self::expression($loop->valueVar, null, $remaining);
        if ($selector['op'] !== self::VALUE_VARIABLE || $selector['name'] === $name) {
            return false;
        }

        $error = self::expression($failure->expr, null, $remaining);
        $value = self::expression($attempt, null, $remaining);

        return $error['op'] === self::VALUE_VARIABLE && $error['name'] === $name && $remaining >= 0
            && ! self::hasOutcomeGap([$iterable, $value], $name)
            && ! (new NodeFinder)->findFirst($attempt, static fn (Node $node): bool => self::canExposeFailure($node, $name, $failurePosition)) instanceof Node;
    }

    /**
     * A fallback can reach only the next executable sibling in the same list.
     *
     * @param array<array-key, mixed> $nodes
     *
     * @return iterable<array{Stmt\TryCatch, ?Return_, ?Node, ?Node, ?string}>
     */
    private static function tries(array $nodes, ?Node $parent = null, ?Node $scope = null, ?string $class = null): iterable
    {
        $siblings = array_values($nodes);
        foreach ($siblings as $index => $node) {
            if (! $node instanceof Node) {
                continue;
            }

            if ($node instanceof Stmt\TryCatch) {
                yield [$node, self::followingReturn($node, $siblings, $index), $parent, $scope, $class];
            }

            $owner = self::lexicalClass($node, $class);
            $fields = get_object_vars($node);
            foreach ($node->getSubNodeNames() as $field) {
                $child = $fields[$field] ?? null;
                if (! $child instanceof Node && ! is_array($child)) {
                    continue;
                }

                yield from self::tries(is_array($child) ? $child : [$child], $node, $parent, $owner);
            }
        }
    }

    /**
     * Closures inherit the class scope; named functions and unknown trait consumers do not.
     */
    private static function lexicalClass(Node $node, ?string $enclosing): ?string
    {
        if ($node instanceof Stmt\ClassLike) {
            return $node->getType() === 'Stmt_Class' ? ($node->namespacedName ?? $node->name)?->toLowerString() : null;
        }

        return $node instanceof Stmt\Function_ ? null : $enclosing;
    }

    /**
     * A finally block can change the binding before the next return.
     *
     * @param list<mixed> $siblings
     */
    private static function followingReturn(Stmt\TryCatch $try, array $siblings, int $index): ?Return_
    {
        if ($try->finally instanceof Node) {
            return null;
        }

        $next = $index + 1;
        while (($siblings[$next] ?? null) instanceof Stmt\Nop) {
            $next++;
        }

        $following = $siblings[$next] ?? null;

        return $following instanceof Return_ ? $following : null;
    }

    /**
     * An empty handler can return its next expression; an assignment must preserve its binding.
     *
     * @param list<Stmt> $body
     */
    private static function doesReturnCatchValue(array $body, ?Return_ $following, ?string $class): bool
    {
        if (! $following?->expr instanceof Node) {
            return false;
        }

        if ($body === []) {
            return true;
        }

        if (count($body) !== 1) {
            return false;
        }

        $remaining = self::MAX_FACTS;
        $assignment = self::statement($body[0], null, $remaining);
        if ($assignment['op'] !== 'assign') {
            return false;
        }

        $target = $assignment['target'];
        if ($target['op'] !== self::VALUE_VARIABLE) {
            return false;
        }

        $value = self::expression($following->expr, $class, $remaining);
        $variables = self::returnedVariables($value);

        return $remaining >= 0 && ($variables[$target['name']] ?? false);
    }

    /**
     * All named types share a PHP symbol table. Only classes supply storage and callable facts.
     *
     * @param array<string, Routine>     $callables
     * @param list<Truncation>           $truncated
     * @param array<string, Declaration> $types
     * @param list<Node>                 $nodes
     * @param array<int, true>           $unconditional
     */
    private static function classes(array $nodes, array $unconditional, array &$types, array &$callables, array &$truncated): void
    {
        $duplicates = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, Stmt\ClassLike::class) as $type) {
            if ($type->name === null) {
                continue;
            }

            $name = ($type->namespacedName ?? $type->name)->toString();
            $id = strtolower($name);
            $reason = self::declarationReason($type, $unconditional, $types, $id, $duplicates);
            $row = self::type($type, $name, $reason);
            $types[$id] = $row;
            if ($row['methods'] === []) {
                continue;
            }

            foreach ($type->getMethods() as $method) {
                $callable = self::callable($method, $row['name'].'::'.$method->name->toString(), $id, $truncated);
                self::store($callables, $callable, $reason);
            }
        }

        self::rejectDuplicateTypes($callables, $duplicates);
    }

    /**
     * Keep duplicated and conditional declarations uncertain before indexing their members.
     *
     * @param array<string, Declaration> $types
     * @param array<int, true>           $unconditional
     * @param array<string, true>        $duplicates
     */
    private static function declarationReason(Stmt\ClassLike $type, array $unconditional, array $types, string $id, array &$duplicates): ?string
    {
        if (array_key_exists($id, $types)) {
            $duplicates[$id] = true;

            return self::DUPLICATE_DECLARATION;
        }

        $declarationId = spl_object_id($type);

        return array_key_exists($declarationId, $unconditional) ? null : self::CONDITIONAL_DECLARATION;
    }

    /**
     * Index named functions without promoting conditional or nested declarations to certainty.
     *
     * @param array<string, Routine> $callables
     * @param list<Truncation>       $truncated
     * @param list<Node>             $nodes
     * @param array<int, true>       $unconditional
     */
    private static function functions(array $nodes, array $unconditional, array &$callables, array &$truncated): void
    {
        foreach ((new NodeFinder)->findInstanceOf($nodes, Stmt\Function_::class) as $function) {
            $name = ($function->namespacedName ?? $function->name)->toString();
            $declarationId = spl_object_id($function);
            $reason = array_key_exists($declarationId, $unconditional) ? null : self::CONDITIONAL_DECLARATION;
            self::store($callables, self::callable($function, $name, null, $truncated), $reason);
        }
    }

    /**
     * A duplicate class makes every member declaration ambiguous, including unique method names.
     *
     * @param array<string, Routine> $callables
     * @param array<string, true>    $duplicates
     */
    private static function rejectDuplicateTypes(array &$callables, array $duplicates): void
    {
        if ($duplicates === []) {
            return;
        }

        foreach ($callables as $callable) {
            $class = $callable['class'];
            if ($class === null || ! array_key_exists($class, $duplicates)) {
                continue;
            }

            self::store($callables, $callable, self::DUPLICATE_DECLARATION);
        }
    }

    /**
     * Only namespace-level declarations are unconditional; do not flatten executable scopes.
     *
     * @param Node[] $nodes
     *
     * @return array<int, true>
     */
    private static function unconditional(array $nodes): array
    {
        $declarations = [];
        foreach ($nodes as $node) {
            if ($node instanceof Stmt\Namespace_) {
                $declarations += self::unconditional($node->stmts);

                continue;
            }

            if ($node instanceof Stmt\ClassLike || $node instanceof Stmt\Function_) {
                $declarations[spl_object_id($node)] = true;
            }
        }

        return $declarations;
    }

    /**
     * Reject same-file ambiguity and preserve syntax gaps before interpreting bodies.
     *
     * @param array<string, Routine> $callables
     * @param Routine                $callable
     */
    private static function store(array &$callables, array $callable, ?string $reason): void
    {
        $id = $callable['id'];
        $barrier = array_key_exists($id, $callables) ? self::DUPLICATE_DECLARATION : $reason;
        if ($barrier !== null) {
            $callable['statements'] = [self::barrier($barrier, $callable['line'])];
            $callable['terminal'] = false;
        }

        $callables[$id] = $callable;
    }

    /**
     * Retain contracts and ordered scalar body facts under one shared callable budget.
     *
     * @param list<Truncation> $truncated
     *
     * @return Routine
     */
    private static function callable(Stmt\ClassMethod|Stmt\Function_ $node, string $name, ?string $class, array &$truncated): array
    {
        $remaining = self::MAX_FACTS;
        [$parameters, $statements] = self::parameters($node, $class, $remaining);
        $last = null;
        foreach ($node->stmts ?? [] as $statement) {
            if ($statement instanceof Stmt\Nop) {
                continue;
            }

            $remaining--;
            if ($remaining < 0) {
                break;
            }

            $last = $statement;
            $statements[] = self::statement($statement, $class, $remaining);
        }

        if ($node->stmts === null) {
            $statements[] = self::barrier('missing body', $node->getStartLine());
        }

        if ($remaining < 0) {
            $statements = [self::barrier('fact budget exceeded', $node->getStartLine())];
            $truncated[] = ['callable' => strtolower($name), 'line' => $node->getStartLine(), 'reason' => 'fact budget exceeded', 'limit' => self::MAX_FACTS];
        }

        $returnType = self::nativeType($node->returnType, $class);

        return ['id'                                => strtolower($name), 'name' => $name, 'class' => $class, 'line' => $node->getStartLine(),
            ...self::modifiers($node), 'parameters' => $parameters,
            'returnType'                            => $returnType, 'byRef' => $node->byRef, 'statements' => $statements,
            'terminal'                              => $remaining >= 0 && self::isTerminal($last, $returnType, $statements)];
    }

    /**
     * Native terminal syntax supplies the positive proof; scalar gaps only veto it.
     *
     * @param list<Statement> $statements
     */
    private static function isTerminal(?Node $last, ?string $returnType, array $statements): bool
    {
        if ($last instanceof Stmt\Expression && StatementLists::isExit($last)) {
            return ! self::hasLocalYield($last) && ! self::hasOutcomeGap(array_slice($statements, 0, -1));
        }

        return $returnType === 'never' && ! self::hasOutcomeGap($statements);
    }

    /**
     * A nested callable can be a generator without deferring the enclosing call.
     */
    private static function hasLocalYield(Node $node): bool
    {
        $kind = $node->getType();
        if (in_array($kind, ['Expr_Yield', 'Expr_YieldFrom'], true)) {
            return true;
        }

        if ($node instanceof Stmt\ClassLike || in_array($kind, ['Expr_Closure', 'Expr_ArrowFunction'], true)) {
            return false;
        }

        $fields = array_intersect_key(get_object_vars($node), array_flip($node->getSubNodeNames()));
        $groups = array_map(
            static fn (mixed $value): array => array_values(array_filter(is_array($value) ? $value : [$value], static fn (mixed $child): bool => $child instanceof Node)),
            $fields,
        );
        foreach (array_merge(...array_values($groups)) as $child) {
            if (self::hasLocalYield($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Unknown expressions can bypass a later exit. A retry must also keep its failure local.
     *
     * @param array<array-key, mixed> $values
     */
    private static function hasOutcomeGap(array $values, ?string $failure = null): bool
    {
        $op = $values['op'] ?? null;
        if (in_array($op, ['unknown', self::STATEMENT_BARRIER, 'return'], true)) {
            return $op !== self::STATEMENT_BARRIER || ($values['reason'] ?? null) !== self::VARIADIC_PARAMETER;
        }

        if ($failure !== null && $op === self::VALUE_VARIABLE) {
            return ! array_key_exists('name', $values) || $values['name'] === $failure;
        }

        foreach ($values as $value) {
            if (is_array($value) && self::hasOutcomeGap($value, $failure)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Preserve parameter contracts, defaults and implicit constructor assignments.
     *
     * @return array{list<Parameter>, list<Statement>}
     */
    private static function parameters(Stmt\ClassMethod|Stmt\Function_ $node, ?string $class, int &$remaining): array
    {
        $parameters = [];
        $statements = [];
        $constructor = $node instanceof Stmt\ClassMethod && $node->name->toLowerString() === '__construct';
        foreach ($node->params as $parameter) {
            $remaining--;
            if ($remaining < 0) {
                break;
            }

            $parameterName = self::parameterName($parameter->var);
            if ($parameterName === null) {
                $statements[] = self::barrier('dynamic parameter', $parameter->getStartLine());

                continue;
            }

            $default = $parameter->default === null ? null : self::expression($parameter->default, $class, $remaining);
            $type = self::nativeType($parameter->type, $class);
            $parameters[] = [
                'name'     => $parameterName,
                'type'     => self::typeWithDefault($type, $parameter->isPromoted() ? null : $default),
                'byRef'    => $parameter->byRef,
                'variadic' => $parameter->variadic,
                'default'  => $default,
            ];
            if ($parameter->variadic) {
                $statements[] = self::barrier(self::VARIADIC_PARAMETER, $parameter->getStartLine());
            }

            if ($constructor && $parameter->isPromoted()) {
                $statements[] = self::promotion($parameterName, $parameter->getStartLine());
                $remaining -= 4;
            }
        }

        return [$parameters, $statements];
    }

    /**
     * Record dispatch modifiers independently from callable syntax.
     *
     * @return array{final: bool, static: bool, visibility: string}
     */
    private static function modifiers(Stmt\ClassMethod|Stmt\Function_ $node): array
    {
        if ($node instanceof Stmt\Function_) {
            return ['final' => false, 'static' => false, 'visibility' => 'public'];
        }

        $visibility = match (true) {
            $node->isPrivate() => 'private', $node->isProtected() => 'protected', default => 'public'
        };

        return ['final' => $node->isFinal(), 'static' => $node->isStatic(), 'visibility' => $visibility];
    }

    /**
     * Preserve straight-line statements and stop at unsupported control or effects.
     *
     * @return Statement
     */
    private static function statement(Node $statement, ?string $class, int &$remaining): array
    {
        $line = $statement->getStartLine();
        if ($statement instanceof Return_) {
            return ['op' => 'return', 'value' => $statement->expr instanceof Node ? self::expression($statement->expr, $class, $remaining) : null, 'line' => $line];
        }

        if ($statement instanceof Stmt\Expression) {
            return self::expressionStatement($statement->expr, $class, $remaining, $line);
        }

        return self::barrier($statement->getType(), $line);
    }

    /**
     * Stop body interpretation at an unresolved control or effect boundary.
     *
     * @return array{op: 'barrier', reason: string, line: int}
     */
    private static function barrier(string $reason, int $line): array
    {
        return ['op' => self::STATEMENT_BARRIER, 'reason' => $reason, 'line' => $line];
    }
}
