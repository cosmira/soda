<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use PhpParser\Node;
use PhpParser\Node\Stmt;

/**
 * Names callable scopes without adding anonymous declarations to legacy metrics.
 */
final class CallableIdentity
{
    /**
     * AST attribute connecting nested syntax to its lexical declaration.
     */
    private const PARENT_ATTRIBUTE = 'parent';

    /**
     * A setter without an explicit parameter receives $value with the property's type.
     *
     * @internal
     *
     * @return array<string, array{byRef: bool, type: ?string}>
     */
    public static function inputs(Node\FunctionLike $scope): array
    {
        $parameters = $scope->getParams();
        if ($parameters === [] && $scope instanceof Node\PropertyHook && $scope->name->toLowerString() === 'set') {
            $owner = $scope->getAttribute(self::PARENT_ATTRIBUTE);
            $type = $owner instanceof Stmt\Property || $owner instanceof Node\Param ? $owner->type : null;

            return ['value' => ['byRef' => false, 'type' => self::builtinType($type)]];
        }

        $inputs = [];
        foreach ($parameters as $parameter) {
            if ($parameter->var instanceof Node\Expr\Variable && is_string($parameter->var->name)) {
                $inputs[$parameter->var->name] = [
                    'byRef' => $parameter->byRef,
                    'type'  => self::builtinType($parameter->type),
                ];
            }
        }

        return $inputs;
    }

    /**
     * Nullable and union declarations cannot guarantee a single built-in type.
     */
    private static function builtinType(?Node $type): ?string
    {
        return $type instanceof Node\Identifier ? $type->toLowerString() : null;
    }

    /**
     * PHP-Parser 5.0 predates isPartialFunctionApplication(). A placeholder creates a callable.
     *
     * @internal
     */
    public static function isInvocation(Node $node): bool
    {
        if (! $node instanceof Node\Expr\CallLike) {
            return false;
        }

        foreach ($node->getRawArgs() as $argument) {
            if (! $argument instanceof Node\Arg) {
                return false;
            }
        }

        return true;
    }

    /**
     * Conditional declarations can share a qualified name and a source line.
     *
     * @internal
     *
     * @param array<string, mixed> $rows
     */
    public static function metricKey(Node $node, string $name, array $rows): string
    {
        return array_key_exists($name, $rows) ? $name.'@'.$node->getStartFilePos() : $name;
    }

    /**
     * Use resolved names for declarations and named function calls, and source positions for anonymous scopes.
     */
    public static function name(Node $node): string
    {
        if ($node instanceof Stmt\ClassMethod) {
            $owner = $node->getAttribute(self::PARENT_ATTRIBUTE);

            if (! $owner instanceof Stmt\ClassLike) {
                return sprintf('%s@%d:%d', $node->name->toString(), $node->getStartLine(), $node->getStartFilePos());
            }

            return self::type($owner).'::'.$node->name->toString();
        }

        if ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name) {
            $name = $node->name->getAttribute('resolvedName') ?? $node->name->getAttribute('namespacedName');

            return ($name instanceof Node\Name ? $name : $node->name)->toString();
        }

        if ($node instanceof Stmt\Function_) {
            return ($node->namespacedName ?? $node->name)->toString();
        }

        return sprintf('{callable}@%d:%d', $node->getStartLine(), $node->getStartFilePos());
    }

    /**
     * Identify the nearest named declaring method without borrowing an outer callable's contract.
     */
    public static function enclosingMethod(Node $node): ?string
    {
        $owner = self::enclosingScope($node);

        return $owner instanceof Stmt\ClassMethod && ! AnonymousClassBoundary::isDirectMember($owner)
            ? self::name($owner) : null;
    }

    /**
     * A path digest keeps case-sensitive filenames distinct in a case-insensitive type index.
     *
     * @internal
     */
    public static function contractKey(string $path, string $name): string
    {
        return str_starts_with($name, '{anonymous}') ? hash('sha256', $path).'#'.$name : $name;
    }

    /**
     * Keep anonymous class identities unique within one source file.
     */
    public static function type(Stmt\ClassLike $node): string
    {
        return ($node->namespacedName ?? $node->name)?->toString()
            ?? sprintf('{anonymous}@%d:%d', $node->getStartLine(), $node->getStartFilePos());
    }

    /**
     * Nested callables have independent local variable tables.
     *
     * @internal
     */
    public static function enclosingScope(Node $node): ?Node\FunctionLike
    {
        $current = $node;
        while (true) {
            $attributes = $current->getAttributes();
            if (! ($attributes[self::PARENT_ATTRIBUTE] ?? null) instanceof Node) {
                return null;
            }

            $current = $attributes[self::PARENT_ATTRIBUTE];
            if ($current instanceof Node\FunctionLike) {
                return $current;
            }
        }
    }
}
