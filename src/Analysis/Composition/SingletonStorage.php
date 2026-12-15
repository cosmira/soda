<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Composition;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\AssignOp\Coalesce;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Stmt;

/**
 * Recognize the storage returned by lazy static accessors before composing methods.
 *
 * @internal
 */
trait SingletonStorage
{
    /**
     * Comments between initialization and return do not change the stored value.
     */
    private static function returnedSlot(Stmt\ClassMethod $method): ?string
    {
        if (! $method->isStatic()) {
            return null;
        }

        $statements = array_values(array_filter($method->stmts ?? [], static fn (Stmt $node): bool => ! $node instanceof Stmt\Nop));
        $return = array_pop($statements);

        return $return instanceof Stmt\Return_ ? self::cachedProperty($statements, $return->expr) : null;
    }

    /**
     * A separate return must read the same slot with the same late binding.
     *
     * @param list<Stmt> $before
     */
    private static function cachedProperty(array $before, ?Expr $result): ?string
    {
        $assignment = $result;
        if ($before !== []) {
            if (count($before) !== 1 || ! $before[0] instanceof Stmt\Expression) {
                return null;
            }

            $assignment = $before[0]->expr;
        }

        if (! $assignment instanceof Coalesce || ! $assignment->expr instanceof New_) {
            return null;
        }

        $slot = self::sharedSlot($assignment->var);
        if ($before !== [] && $slot !== self::sharedSlot($result)) {
            return null;
        }

        return $slot['name'] ?? null;
    }

    /**
     * Dynamic property names and foreign receivers do not prove an owned storage slot.
     *
     * @return array{owner: string, name: string}|null
     */
    private static function sharedSlot(?Expr $slot): ?array
    {
        if (! $slot instanceof StaticPropertyFetch || ! $slot->class instanceof Node\Name || ! $slot->name instanceof Node\VarLikeIdentifier) {
            return null;
        }

        $owner = $slot->class->toLowerString();

        return in_array($owner, ['self', 'static'], true) ? ['owner' => $owner, 'name' => $slot->name->toString()] : null;
    }
}
