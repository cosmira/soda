<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Structure;

use Cosmira\Soda\Analysis\Usage\LocalVariableScope;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;

/**
 * Recognizes transparent construction and direct calls through native incoming receivers.
 *
 * @phpstan-import-type FactoryCall from NativeFactoryInputs
 *
 * @phpstan-type FactoryCandidate array{class: string, method: string, creation: string, identity: string, line: int}
 * @phpstan-type FactoryType array{
 *   parent: ?string, open: bool, traits: bool,
 *   methods: array<string, array{origin: string, arity: int, open: bool}>
 * }
 * @phpstan-type FactoryFacts array{types: array<string, FactoryType>, calls: list<FactoryCall>, candidates: list<FactoryCandidate>}
 *
 * @internal
 */
trait ForwardedConstruction
{
    use LocalVariableScope;
    use NativeFactoryInputs;

    /**
     * Retain declarations and direct incoming calls without keeping their ASTs.
     *
     * @param list<Node> $nodes
     *
     * @return FactoryFacts
     */
    private static function factoryConstruction(array $nodes): array
    {
        $types = [];
        $calls = [];
        $candidates = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, Stmt\ClassLike::class) as $class) {
            if ($class->name === null) {
                continue;
            }

            $name = ($class->namespacedName ?? $class->name)->toString();
            $declaration = self::factoryDeclaration($class, $name);
            $key = strtolower($name);
            $types[$key] = array_key_exists($key, $types)
                ? ['open' => false, 'methods' => [], 'parent' => null, 'traits' => true]
                : $declaration['type'];
            array_push($calls, ...$declaration['calls']);
            array_push($candidates, ...$declaration['candidates']);
        }

        return ['types' => $types, 'calls' => $calls, 'candidates' => $candidates];
    }

    /**
     * Keep original candidate provenance separate from effective native receiver selection.
     *
     * @return array{type: FactoryType, calls: list<FactoryCall>, candidates: list<FactoryCandidate>}
     */
    private static function factoryDeclaration(Stmt\ClassLike $class, string $name): array
    {
        $methods = [];
        $calls = [];
        $candidates = [];
        foreach ($class->getMethods() as $method) {
            $identity = strtolower($name.'::'.$method->name->toString());
            $methods[strtolower($method->name->toString())] = [
                'origin' => $identity, 'arity' => count($method->params),
                'open'   => $method->isPublic() && ! $method->isFinal() && ! $method->isStatic(),
            ];
            $creation = self::fromMethod($method);
            if ($creation !== null) {
                $candidates[] = ['class' => $name, 'method' => $method->name->toString(),
                    'line'               => $method->getStartLine(), 'creation' => $creation, 'identity' => $identity];
            }

            if ($class instanceof Stmt\Class_) {
                array_push($calls, ...self::incomingFactoryCalls($method));
            }
        }

        $parent = $class instanceof Stmt\Class_ ? $class->extends?->toString() : null;
        $type = ['parent' => $parent, 'methods' => $methods,
            'open'        => $class instanceof Stmt\Class_ && ! $class->isFinal(),
            'traits'      => $class->getTraitUses() !== []];

        return ['type' => $type, 'calls' => $calls, 'candidates' => $candidates];
    }

    /**
     * Return construction evidence only when the entire method is a transparent factory.
     */
    private static function fromMethod(ClassMethod $method): ?string
    {
        $statements = array_filter($method->stmts ?? [], static fn (Stmt $statement): bool => $statement->getType() !== 'Stmt_Nop');
        $last = array_pop($statements);
        if (! $last instanceof Stmt\Return_ || $method->byRef) {
            return null;
        }

        $creation = self::returnedExpression($last->expr, $statements);
        if (! $creation instanceof New_) {
            return null;
        }

        $class = $creation->class;
        if (! $class instanceof Name || $class->isSpecialClassName()) {
            return null;
        }

        return self::doesForwardParameters($method, $creation, $statements) ? $class->toString() : null;
    }

    /**
     * Compare the input sequence directly, without rewriting the constructor AST.
     *
     * @param array<array-key, Stmt> $statements
     */
    private static function doesForwardParameters(ClassMethod $method, New_ $creation, array $statements): bool
    {
        $parameters = [];
        foreach ($method->params as $parameter) {
            $name = self::parameterName($parameter);
            if ($name === null || array_key_exists($name, $parameters)) {
                return false;
            }

            $parameters[$name] = $name;
        }

        $origins = self::aliases($statements, $parameters);
        if ($origins === null) {
            return false;
        }

        $arguments = [];
        foreach ($creation->args as $argument) {
            $name = $argument instanceof Node\Arg ? self::argumentName($argument) : null;
            if ($name === null || ! array_key_exists($name, $origins)) {
                return false;
            }

            $arguments[] = $origins[$name];
        }

        return array_values($parameters) === $arguments;
    }

    /**
     * Preserve default-value, reference, variadic and promoted-state contracts.
     */
    private static function parameterName(Node\Param $parameter): ?string
    {
        $hasContract = $parameter->default instanceof Expr || $parameter->byRef || $parameter->variadic;
        $hasMetadata = $parameter->flags !== 0;
        if ($hasContract || $hasMetadata || ! $parameter->var instanceof Expr\Variable) {
            return null;
        }

        return self::localName($parameter->var);
    }
}
