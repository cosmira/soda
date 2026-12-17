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
        if ($node instanceof Expr\ClassConstFetch && self::isOwner($node->class, $owner, $receivers)) {
            return self::memberKey('constant', $node->name);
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
        $receiver = $node instanceof Expr\StaticPropertyFetch ? $node->class : $node->var;
        $kind = $node instanceof Expr\StaticPropertyFetch ? 'static property' : 'property';

        return self::isOwner($receiver, $owner, $receivers) ? self::memberKey($kind, $node->name) : null;
    }

    /**
     * PHP accepts both a class name and an object before the scope resolution operator.
     *
     * @param array<string, bool> $receivers
     */
    private static function isOwner(Node $receiver, string $owner, array $receivers): bool
    {
        return $receiver instanceof Expr
            ? StateReceivers::isReceiver($receiver, $owner, $receivers)
            : StateReceivers::isOwnerType($receiver, $owner);
    }

    /**
     * A key without a name covers every member of that kind.
     */
    private static function memberKey(string $kind, Node $name): string
    {
        return match (true) {
            $name instanceof Node\Identifier     => $kind.':'.$name->toString(),
            $name instanceof Node\Scalar\String_ => $kind.':'.$name->value,
            default                              => $kind,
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
            $container = $parent->getAttribute('parent');

            return $parent->value === $node && $container instanceof Node && self::isWriteOnly($container);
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
