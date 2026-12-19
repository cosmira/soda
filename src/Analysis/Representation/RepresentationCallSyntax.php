<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Representation;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\ClassFactsExtractor;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;

/**
 * Records exact call syntax and declared object storage for RepresentationFacts.
 *
 * Calls and their nested operands consume the same per-routine budget.
 *
 * @phpstan-import-type Input from RepresentationFacts
 * @phpstan-import-type Statement from RepresentationFacts
 * @phpstan-import-type Expression from RepresentationFacts
 * @phpstan-import-type Declaration from RepresentationFacts
 *
 * @phpstan-type CatchCall array{types: list<string>, line: int, identity: ?string, class: string, method: string, arity: int}
 *
 * @internal
 */
trait RepresentationCallSyntax
{
    use RepresentationValueSyntax;

    /**
     * Resolve class aliases while preserving built-in type identifiers.
     */
    private static function nativeName(Node $type): string
    {
        return match (true) {
            $type instanceof Name            => ClassFactsExtractor::resolvedName($type)->toLowerString(),
            $type instanceof Node\Identifier => $type->toLowerString(),
            default                          => throw new \LogicException('Unexpected native type '.$type->getType()),
        };
    }

    /**
     * Operation name marking resolved call syntax in the scalar IR.
     */
    private const CALL = 'call';

    /**
     * Distinguish calls and allocation from value-producing operations.
     *
     * @return Expression
     */
    private static function composite(Node $node, ?string $class, int &$remaining): array
    {
        return match (true) {
            $node instanceof Expr\PropertyFetch                                                                          => self::property($node, $class, $remaining),
            $node instanceof Expr\MethodCall                                                                             => self::methodCall($node, $class, $remaining),
            $node instanceof Expr\StaticCall                                                                             => self::staticCall($node, $class, $remaining),
            $node instanceof Expr\FuncCall                                                                               => self::functionCall($node, $class, $remaining),
            $node instanceof Expr\New_                                                                                   => self::allocation($node, $class, $remaining),
            default                                                                                                      => self::operation($node, $class, $remaining),
        };
    }

    /**
     * Only method calls fold case, so preserve the original spelling here.
     */
    private static function literalMember(Node $name): ?string
    {
        return match (true) {
            $name instanceof Node\Identifier     => $name->toString(),
            $name instanceof Node\Scalar\String_ => $name->value,
            default                              => null,
        };
    }

    /**
     * Preserve only a statically named instance field access.
     *
     * @return Expression
     */
    private static function property(Expr\PropertyFetch $node, ?string $class, int &$remaining): array
    {
        $name = self::literalMember($node->name);
        if ($name === null) {
            return self::unknown('dynamic property', $node->getStartLine());
        }

        return ['op' => 'property', 'receiver' => self::expression($node->var, $class, $remaining), 'name' => $name, 'line' => $node->getStartLine()];
    }

    /**
     * Retain exact method names and receiver expressions; dynamic invocation remains unknown.
     *
     * @return Expression
     */
    private static function methodCall(Expr\MethodCall $node, ?string $class, int &$remaining): array
    {
        $name = self::literalMember($node->name);
        if ($name === null || ! CallableIdentity::isInvocation($node)) {
            return self::unknown($node->getType(), $node->getStartLine());
        }

        return ['op' => self::CALL, 'receiver' => self::expression($node->var, $class, $remaining), 'class' => null, 'name' => strtolower($name),
            'kind'   => 'method', 'args' => self::arguments($node->getArgs(), $class, $remaining), 'line' => $node->getStartLine()];
    }

    /**
     * Preserve exact static call syntax without inventing dynamic class resolution.
     *
     * @return Expression
     */
    private static function staticCall(Expr\StaticCall $node, ?string $class, int &$remaining): array
    {
        $name = self::literalMember($node->name);
        if (! $node->class instanceof Name || $name === null || ! CallableIdentity::isInvocation($node)) {
            return self::unknown($node->getType(), $node->getStartLine());
        }

        return ['op' => self::CALL, 'receiver' => null, 'class' => self::nativeType($node->class, $class), 'name' => strtolower($name),
            'kind'   => 'static', 'args' => self::arguments($node->getArgs(), $class, $remaining), 'line' => $node->getStartLine()];
    }

    /**
     * Resolve local namespace functions while keeping explicit global names exact.
     *
     * @return Expression
     */
    private static function functionCall(Expr\FuncCall $node, ?string $class, int &$remaining): array
    {
        if (! $node->name instanceof Name || ! CallableIdentity::isInvocation($node)) {
            return self::unknown($node->getType(), $node->getStartLine());
        }

        return ['op' => self::CALL, 'receiver' => null, 'class' => null, 'name' => strtolower(CallableIdentity::name($node)),
            'kind'   => 'function', 'args' => self::arguments($node->getArgs(), $class, $remaining), 'line' => $node->getStartLine()];
    }

    /**
     * A later attempt can expose the previous exception without naming it as a variable.
     */
    private static function canExposeFailure(Node $node, string $name, ?int $failurePosition): bool
    {
        if (! $node instanceof Expr\FuncCall || ! $node->name instanceof Name || ! CallableIdentity::isInvocation($node)) {
            return false;
        }

        return match (self::nativeName($node->name)) {
            'extract', 'get_defined_vars' => true,
            'func_get_args'               => $failurePosition !== null,
            'func_get_arg'                => $failurePosition !== null && self::canReadArgument(array_values($node->getArgs())[0]->value ?? null, $failurePosition),
            'compact'                     => self::canSelectFailure($node->getArgs(), $name),
            default                       => false,
        };
    }

    /**
     * Preserve named allocation and argument binding; anonymous or dynamic classes are unknown.
     *
     * @return Expression
     */
    private static function allocation(Expr\New_ $node, ?string $class, int &$remaining): array
    {
        if (! $node->class instanceof Name || ! CallableIdentity::isInvocation($node)) {
            return self::unknown($node->getType(), $node->getStartLine());
        }

        return ['op' => 'new', 'class' => self::nativeType($node->class, $class), 'args' => self::arguments($node->getArgs(), $class, $remaining), 'line' => $node->getStartLine()];
    }

    /**
     * Preserve named and unpacked arguments under the caller budget.
     *
     * @param Node\Arg[] $arguments
     *
     * @return list<Input>
     */
    private static function arguments(array $arguments, ?string $class, int &$remaining): array
    {
        $args = [];
        foreach ($arguments as $argument) {
            $args[] = ['name' => $argument->name?->toString(), 'value' => self::expression($argument->value, $class, $remaining),
                'unpack'      => $argument->unpack, 'byRef' => $argument->byRef];
            if ($remaining < 0) {
                break;
            }
        }

        return $args;
    }

    /**
     * Record declared fields and method identities without inferring storage semantics.
     *
     * @return Declaration
     */
    private static function type(Stmt\ClassLike $type, string $name, ?string $reason): array
    {
        if (! $type instanceof Stmt\Class_) {
            return ['name' => $name, 'final' => false, 'abstract' => false, 'readonly' => false, 'eligible' => false,
                'declared' => false, 'standalone' => false, 'properties' => [], 'readonlyProperties' => [], 'publicProperties' => [], 'constructor' => null, 'methods' => []];
        }

        $id = strtolower($name);
        $methods = [];
        $standalone = ! $type->extends instanceof Name && $type->getTraitUses() === [];
        $eligible = $standalone && $reason === null;
        foreach ($type->getMethods() as $method) {
            $methodName = $method->name->toLowerString();
            $methods[$methodName] = $id.'::'.$methodName;
            if ($methodName !== '__construct' && str_starts_with($methodName, '__')) {
                $eligible = false;
            }
        }

        [$properties, $readonly, $public] = self::properties($type, $id, $eligible);

        return ['name'           => $name, 'final' => $type->isFinal(), 'abstract' => $type->isAbstract(), 'readonly' => $type->isReadonly(),
            'eligible'           => $eligible, 'declared' => $reason === null, 'standalone' => $standalone, 'properties' => $properties,
            'readonlyProperties' => array_keys(array_filter($readonly)), 'publicProperties' => array_keys(array_filter($public)), 'constructor' => $methods['__construct'] ?? null, 'methods' => $methods];
    }

    /**
     * Relative dispatch and argument unpacking do not identify one exact executed declaration.
     *
     * @return array{identity: ?string, class: string, method: string, arity: int}|null
     */
    private static function catchCall(?Node $call): ?array
    {
        if (! $call instanceof Expr\StaticCall || ! $call->class instanceof Name) {
            return null;
        }

        $method = self::literalMember($call->name);
        $class = self::nativeName($call->class);
        if ($method === null || in_array($class, ['self', 'static', 'parent'], true)) {
            return null;
        }

        if (! CallableIdentity::isInvocation($call) || ! self::hasPositionalArguments($call->getArgs())) {
            return null;
        }

        return ['identity' => CallableIdentity::enclosingMethod($call),
            'class'        => $class, 'method' => strtolower($method), 'arity' => count($call->args)];
    }

    /**
     * Named, unpacked and reference arguments require binding facts outside this exact-call proof.
     *
     * @param array<int, Node\Arg> $arguments
     */
    private static function hasPositionalArguments(array $arguments): bool
    {
        foreach ($arguments as $argument) {
            if ($argument->name instanceof Node\Identifier || $argument->unpack || $argument->byRef) {
                return false;
            }
        }

        return true;
    }

    /**
     * Explicit and promoted properties share the same type and write constraints.
     *
     * @return array{array<string, ?string>, array<string, bool>, array<string, bool>}
     */
    private static function properties(Stmt\Class_ $type, string $class, bool &$eligible): array
    {
        $fields = [];
        foreach ($type->getProperties() as $property) {
            $eligible = $eligible && ! $property->isStatic();
            foreach ($property->props as $item) {
                $eligible = $eligible && $item->default === null;
                $fields[$item->name->toString()] = $property;
            }
        }

        foreach ($type->getMethod('__construct')->params ?? [] as $parameter) {
            $name = self::parameterName($parameter->var);
            if ($parameter->isPromoted() && $name !== null) {
                $fields[$name] = $parameter;
            }
        }

        $properties = [];
        $readonly = [];
        $public = [];
        foreach ($fields as $name => $field) {
            $eligible = $eligible && ($field->hooks ?? []) === [];
            $properties[$name] = self::nativeType($field->type, $class);
            $readonly[$name] = $field->isReadonly();
            $public[$name] = $field->isPublic();
        }

        return [$properties, $readonly, $public];
    }

    /**
     * Model PHP promotion before the explicit constructor body runs.
     *
     * @return Statement
     */
    private static function promotion(string $name, int $line): array
    {
        return ['op' => 'assign', 'target' => ['op' => 'property', 'receiver' => ['op' => 'variable', 'name' => 'this', 'line' => $line],
            'name'                                  => $name, 'line' => $line], 'value' => ['op' => 'variable', 'name' => $name, 'line' => $line], 'line' => $line];
    }
}
