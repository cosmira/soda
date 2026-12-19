<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use PhpParser\Node\Expr\Variable;
use PhpParser\Node\PropertyItem;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Property;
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
        $keys = [];
        $declarations = [...$node->getProperties(), ...($node->getMethod('__construct')->params ?? [])];
        foreach ($declarations as $declaration) {
            $names = match (true) {
                $declaration instanceof Property                                                                          => array_map(static fn (PropertyItem $item): string => $item->name->toString(), $declaration->props),
                $declaration->isPromoted() && $declaration->var instanceof Variable && is_string($declaration->var->name) => [$declaration->var->name],
                default                                                                                                   => [],
            };

            $prefix = $declaration->isPrivate() ? $declaringType.'::$' : '$';
            foreach ($names as $name) {
                $keys[$prefix.$name] = true;
            }
        }

        return array_keys($keys);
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
