<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Trait_;

/** Property identity and promoted immutable data belong to the same structural policy. */
final class PropertyMetrics
{
    /**
     * Build property identities that distinguish private declarations from shared inherited names.
     *
     * @return list<string>
     */
    public static function keys(Class_|Trait_ $node): array
    {
        $declaringType = ($node->namespacedName ?? $node->name)?->toString() ?? 'anonymous';
        $keys = [...self::declaredKeys($node, $declaringType), ...self::promotedKeys($node, $declaringType)];

        return array_values(array_unique($keys));
    }

    /**
     * Qualify private property declarations with the type that owns their storage.
     *
     * @return list<string>
     */
    private static function declaredKeys(Class_|Trait_ $node, string $declaringType): array
    {
        $keys = [];
        foreach ($node->getProperties() as $property) {
            foreach ($property->props as $item) {
                $name = $item->name->toString();
                $keys[] = $property->isPrivate() ? $declaringType.'::$'.$name : '$'.$name;
            }
        }

        return $keys;
    }

    /**
     * Private promoted fields belong to the declaring type. Hooks alone can promote a public field.
     *
     * @return list<string>
     */
    private static function promotedKeys(Class_|Trait_ $node, string $declaringType): array
    {
        $keys = [];
        foreach ($node->getMethod('__construct')->params ?? [] as $parameter) {
            $name = $parameter->var instanceof Variable ? $parameter->var->name : null;
            if (! $parameter->isPromoted() || ! is_string($name)) {
                continue;
            }

            $keys[] = $parameter->isPrivate() ? $declaringType.'::$'.$name : '$'.$name;
        }

        return $keys;
    }

    /**
     * Count public promoted fields in a final readonly constructor; return null for other methods.
     */
    public static function readonlyDataFields(ClassMethod $method): ?int
    {
        $isNonConstructor = strtolower($method->name->toString()) !== '__construct';
        if ($isNonConstructor) {
            return null;
        }

        $class = $method->getAttribute('parent');
        $isMutableClass = ! $class instanceof Class_ || ! $class->isFinal() || ! $class->isReadonly() || $method->params === [];
        if ($isMutableClass) {
            return null;
        }

        foreach ($method->params as $parameter) {
            if (! $parameter->isPublic()) {
                return null;
            }
        }

        return count($method->params);
    }
}
