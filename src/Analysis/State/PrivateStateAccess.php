<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\State;

use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * Identifies reads and releases of private slots separately from ordinary writes.
 */
final class PrivateStateAccess
{
    /**
     * Reads and explicit releases on a known owner both establish storage use.
     *
     * @param array<string, bool> $receivers
     */
    public static function member(Node $node, string $owner, array $receivers): ?string
    {
        if ($node instanceof Expr\ClassConstFetch && StateReceivers::isOwnerType($node->class, $owner)) {
            return 'constant:'.self::memberName($node->name);
        }

        $isProperty = $node instanceof Expr\PropertyFetch || $node instanceof Expr\NullsafePropertyFetch || $node instanceof Expr\StaticPropertyFetch;
        if (! $isProperty || self::isWriteOnly($node)) {
            return null;
        }

        return self::property($node, $owner, $receivers);
    }

    /**
     * Resolve named or dynamic field reads on a proven instance or static owner.
     *
     * @param array<string, bool> $receivers
     */
    private static function property(Expr\PropertyFetch|Expr\NullsafePropertyFetch|Expr\StaticPropertyFetch $node, string $owner, array $receivers): ?string
    {
        $isOwner = $node instanceof Expr\StaticPropertyFetch
            ? StateReceivers::isOwnerType($node->class, $owner)
            : StateReceivers::isReceiver($node->var, $owner, $receivers);

        return $isOwner ? 'property:'.self::memberName($node->name) : null;
    }

    /**
     * Only a computed name can refer to every private slot.
     */
    private static function memberName(Node $name): string
    {
        return match (true) {
            $name instanceof Node\Identifier     => $name->toString(),
            $name instanceof Node\Scalar\String_ => $name->value,
            default                              => '*',
        };
    }

    /**
     * Clearing a slot releases its retained value; ordinary writes leave index reads separate.
     */
    private static function isWriteOnly(Node $node): bool
    {
        /** @var Node|null $parent */
        $parent = $node->getAttribute('parent');
        if ($parent instanceof Expr\ArrayDimFetch && $parent->var === $node) {
            return self::isWriteOnly($parent);
        }

        if ($parent instanceof Node\Stmt\Foreach_) {
            return $parent->keyVar === $node || $parent->valueVar === $node;
        }

        if ($parent instanceof Node\ArrayItem) {
            return $parent->value === $node && $parent->getAttribute('parent') instanceof Expr\List_;
        }

        return self::isAssignmentTarget($parent, $node);
    }

    /**
     * Assigning null releases the old value, even without a later read.
     */
    private static function isAssignmentTarget(?Node $parent, Node $node): bool
    {
        $isAssignment = $parent instanceof Expr\Assign || $parent instanceof Expr\AssignRef;
        $isRelease = $parent instanceof Expr\Assign && $parent->expr instanceof Expr\ConstFetch
            && $parent->expr->name->toLowerString() === 'null';

        return $isAssignment && $parent->var === $node && ! $isRelease;
    }
}
