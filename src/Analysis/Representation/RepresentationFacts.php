<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Representation;

use Cosmira\Soda\Analysis\Complexity\StatementLists;
use PhpParser\Node;
use PhpParser\Node\Expr;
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
 * @phpstan-type Parameter array{name: string, type: ?string, byRef: bool, default: ?Expression}
 * @phpstan-type Statement array{op: 'barrier', reason: string, line: int}
 *   |array{op: 'return'|'expression', value: ?Expression, line: int}
 *   |array{op: 'assign', target: Expression, value: Expression, line: int}
 * @phpstan-type Routine array{
 *   id: string, name: string, class: ?string, line: int, visibility: string, static: bool, final: bool,
 *   parameters: list<Parameter>, returnType: ?string, byRef: bool, statements: list<Statement>, terminal: bool, ...
 * }
 * @phpstan-type Declaration array{
 *   name: string, final: bool, abstract: bool, readonly: bool, eligible: bool, standalone: bool, declared: bool,
 *   properties: array<string, ?string>, readonlyProperties: list<string>,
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
     * Collection reason marking a same-file redeclaration of one identity.
     */
    private const DUPLICATE_DECLARATION = 'Ambiguous duplicate declaration.';

    /**
     * Collection reason marking a conditional or nested declaration.
     */
    private const CONDITIONAL_DECLARATION = 'Conditional or nested declaration.';

    /**
     * AST parent link shared by same-list and own-callable outcome proofs.
     */
    private const PARENT_ATTRIBUTE = 'parent';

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
        foreach ((new NodeFinder)->findInstanceOf($nodes, Stmt\TryCatch::class) as $try) {
            $retry = self::retryCatch($try);
            if ($retry !== null) {
                $returned[$retry] = true;

                continue;
            }

            $following = self::followingReturn($try, $nodes);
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

                if (self::doesReturnCatchValue($body, $following)) {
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
    private static function retryCatch(Stmt\TryCatch $try): ?int
    {
        $loop = $try->getAttribute(self::PARENT_ATTRIBUTE);
        if (! $loop instanceof Stmt\Foreach_) {
            return null;
        }

        $attempt = self::retryAttempt($try, $loop);
        if (! $attempt instanceof Return_) {
            return null;
        }

        $scope = $loop->getAttribute(self::PARENT_ATTRIBUTE);
        if (! $scope instanceof Stmt\ClassMethod && ! $scope instanceof Stmt\Function_) {
            return null;
        }

        $catch = array_values($try->catches)[0] ?? null;
        $name = $catch?->var?->name;
        if ($catch === null || ! is_string($name) || StatementLists::executable($catch->stmts) !== []) {
            return null;
        }

        $failure = self::retryThrow($loop, $scope, $name);

        return $failure instanceof Node && self::hasRetryValues($attempt, $loop, $failure, $name)
            ? $catch->getStartFilePos() : null;
    }

    /**
     * The loop must only attempt a value-returning operation and advance after one empty handler.
     */
    private static function retryAttempt(Stmt\TryCatch $try, Stmt\Foreach_ $loop): ?Return_
    {
        if ($try->finally instanceof Node || count($try->catches) !== 1 || StatementLists::executable($loop->stmts) !== [$try]) {
            return null;
        }

        if ($loop->byRef || $loop->keyVar instanceof Node) {
            return null;
        }

        $body = StatementLists::executable($try->stmts);
        $attempt = $body[0] ?? null;

        return count($body) === 1 && $attempt instanceof Return_ && $attempt->expr instanceof Node ? $attempt : null;
    }

    /**
     * Exhaustion must throw the local failure without sharing it through a reference.
     */
    private static function retryThrow(Stmt\Foreach_ $loop, Stmt\ClassMethod|Stmt\Function_ $scope, string $name): ?Throw_
    {
        foreach ($scope->params as $parameter) {
            if ($parameter->byRef && self::parameterName($parameter->var) === $name) {
                return null;
            }
        }

        $body = StatementLists::executable($scope->stmts ?? []);
        $last = $body[1] ?? null;
        if (count($body) !== 2 || $body[0] !== $loop || ! $last instanceof Stmt\Expression) {
            return null;
        }

        return $last->expr instanceof Throw_ ? $last->expr : null;
    }

    /**
     * Bounded scalar syntax preserves the selector and final error bindings without retaining ASTs.
     */
    private static function hasRetryValues(Return_ $attempt, Stmt\Foreach_ $loop, Throw_ $failure, string $name): bool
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
        $value = self::statement($attempt, null, $remaining);

        return $error['op'] === self::VALUE_VARIABLE && $error['name'] === $name && $remaining >= 0
            && ! self::hasRetryBindingGap([$iterable, $value], $name) && ! (new NodeFinder)->findFirst($attempt, self::isNativeExtraction(...)) instanceof Node;
    }

    /**
     * Unknown expressions or exposure of the catch local leave the final binding unproved.
     */
    private static function hasRetryBindingGap(array $values, string $name): bool
    {
        if (in_array($values['op'] ?? null, ['unknown', self::STATEMENT_BARRIER], true) || (($values['op'] ?? null) === self::VALUE_VARIABLE && $values['name'] === $name)) {
            return true;
        }

        foreach ($values as $value) {
            if (is_array($value) && self::hasRetryBindingGap($value, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Only the next statement in the same execution list can consume this catch's fallback.
     *
     * @param Node[] $nodes
     */
    private static function followingReturn(Stmt\TryCatch $try, array $nodes): ?Return_
    {
        if ($try->finally instanceof Node) {
            return null;
        }

        $parent = $try->getAttribute(self::PARENT_ATTRIBUTE);
        if (! $parent instanceof Node) {
            return self::nextReturn($try, $nodes);
        }

        foreach ($parent->getSubNodeNames() as $field) {
            $siblings = get_object_vars($parent)[$field];
            if (! is_array($siblings)) {
                continue;
            }

            $following = self::nextReturn($try, $siblings);
            if ($following instanceof Node) {
                return $following;
            }
        }

        return null;
    }

    /**
     * Root files and nested statement lists share the same adjacent-return boundary.
     *
     * @param array<array-key, mixed> $siblings
     */
    private static function nextReturn(Stmt\TryCatch $try, array $siblings): ?Return_
    {
        $found = false;
        foreach ($siblings as $statement) {
            if ($found && ! $statement instanceof Stmt\Nop) {
                return $statement instanceof Return_ ? $statement : null;
            }

            $found = $found || $statement === $try;
        }

        return null;
    }

    /**
     * An empty handler can return its next expression; an assignment must preserve its binding.
     *
     * @param list<Stmt> $body
     */
    private static function doesReturnCatchValue(array $body, ?Return_ $following): bool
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
        $target = $assignment['target'] ?? [];
        if ($assignment['op'] !== 'assign' || ($target['op'] ?? null) !== self::VALUE_VARIABLE) {
            return false;
        }

        $value = self::expression($following->expr, null, $remaining);
        $variables = self::returnedVariables($value);
        $name = $target['name'];

        return $remaining >= 0 && $variables !== null && isset($variables[$name]);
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
        if (isset($types[$id])) {
            $duplicates[$id] = true;

            return self::DUPLICATE_DECLARATION;
        }

        $declarationId = spl_object_id($type);

        return isset($unconditional[$declarationId]) ? null : self::CONDITIONAL_DECLARATION;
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
            $reason = isset($unconditional[$declarationId]) ? null : self::CONDITIONAL_DECLARATION;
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
        foreach ($callables as $id => $callable) {
            if ($callable['class'] !== null && isset($duplicates[$callable['class']])) {
                $callable['statements'] = [self::barrier(self::DUPLICATE_DECLARATION, $callable['line'])];
                $callable['terminal'] = false;
                $callables[$id] = $callable;
            }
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
        $barrier = isset($callables[$id]) ? self::DUPLICATE_DECLARATION : $reason;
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
            'terminal'                              => $remaining >= 0 && self::isTerminal($last, $returnType, $statements, $class, $remaining)];
    }

    /**
     * Native terminal syntax supplies the positive proof; scalar gaps only veto it.
     *
     * @param list<Statement> $statements
     */
    private static function isTerminal(?Node $last, ?string $returnType, array $statements, ?string $class, int $remaining): bool
    {
        $terminal = $last instanceof Stmt\Expression ? $last->expr : null;
        if ($terminal instanceof Expr\Exit_ || $terminal instanceof Throw_) {
            $prefix = array_slice($statements, 0, -1);
            $operand = $terminal->expr instanceof Node ? [self::expression($terminal->expr, $class, $remaining)] : [];

            return ! self::hasOutcomeGap([...$prefix, ...$operand]);
        }

        return $returnType === 'never' && ! self::hasOutcomeGap($statements);
    }

    /**
     * Unknown expressions include deferred generators; unsupported control can bypass a later exit.
     */
    private static function hasOutcomeGap(array $values): bool
    {
        if (in_array($values['op'] ?? null, ['unknown', self::STATEMENT_BARRIER, 'return'], true)) {
            return true;
        }

        foreach ($values as $value) {
            if (is_array($value) && self::hasOutcomeGap($value)) {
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

            $parameters[] = ['name' => $parameterName, 'type' => self::nativeType($parameter->type, $class),
                'byRef'             => $parameter->byRef, 'default' => $parameter->default === null ? null : self::expression($parameter->default, $class, $remaining)];
            if ($parameter->variadic) {
                $statements[] = self::barrier('variadic parameter', $parameter->getStartLine());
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
