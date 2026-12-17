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
        $owner = $node->getAttribute(self::PARENT_ATTRIBUTE);
        while ($owner instanceof Node) {
            if ($owner instanceof Node\FunctionLike) {
                return $owner instanceof Stmt\ClassMethod && ! AnonymousClassBoundary::isDirectMember($owner)
                    ? self::name($owner) : null;
            }

            $owner = $owner->getAttribute(self::PARENT_ATTRIBUTE);
        }

        return null;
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
}
