<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Architecture;

use Cosmira\Soda\Analysis\Composition\BehaviorComposition;
use Cosmira\Soda\Analysis\Composition\TraitUseFacts;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Collects local instance-method relationships for the owning cohesion graph.
 *
 * @phpstan-import-type Methods from BehaviorComposition
 *
 * @phpstan-type Relation array{'fields'|'calls'|'unknown', string}
 * @phpstan-type Relations array{fields: list<string>, calls: list<string>, unknown: list<string>}
 */
trait CohesionMethods
{
    use TraitUseFacts;

    /**
     * Local call edges include language protocols as well as named calls.
     */
    private const CALLS = 'calls';

    /**
     * Unresolved relations prevent a definitive cohesion score.
     */
    private const UNKNOWN = 'unknown';

    /**
     * Constructors, abstract declarations and static methods are outside this variant.
     *
     * @return Methods
     */
    private function methods(Stmt\ClassLike $type, string $owner): array
    {
        $methods = [];
        foreach ($type->getMethods() as $method) {
            $isExcluded = $method->isStatic() || $method->isAbstract() || $method->name->toLowerString() === '__construct';
            if ($isExcluded) {
                continue;
            }

            $methods[$method->name->toLowerString()] = [
                'name'       => $method->name->toString(), 'line' => $method->getStartLine(),
                'visibility' => self::visibility($method->flags),
                'origin'     => strtolower($owner).'::'.$method->name->toLowerString(),
                'abstract'   => false, 'scope' => null,
                ...$this->relations($method->stmts ?? []),
            ];
        }

        return $methods;
    }

    /**
     * Keep literal fields and calls; mark dynamic/local-alias uncertainty explicitly.
     *
     * @param Node[] $nodes
     *
     * @return Relations
     */
    private function relations(array $nodes): array
    {
        $result = ['fields' => [], 'calls' => [], 'unknown' => []];
        $pending = array_values(array_map(static fn (Node $node): array => [$node, null], $nodes));
        while ($pending !== []) {
            [$node, $parent] = array_pop($pending);
            if ($node instanceof Node\FunctionLike) {
                $result['unknown'][] = 'nested callable may capture this';

                continue;
            }

            if ($node instanceof Stmt\ClassLike) {
                continue;
            }

            $relation = $this->localRelation($node) ?? $this->staticRelation($node) ?? $this->thisUsage($node, $parent);
            if ($relation !== null) {
                [$category, $value] = $relation;
                $result[$category][] = $value;
            }

            foreach ($this->children($node) as $child) {
                $pending[] = [$child, $node];
            }
        }

        $result['calls'] = array_map(strtolower(...), $result['calls']);

        return [
            'fields'  => array_values(array_unique($result['fields'])),
            'calls'   => array_values(array_unique($result['calls'])),
            'unknown' => array_values(array_unique($result['unknown'])),
        ];
    }

    /**
     * Record literal instance accesses and preserve uncertainty about dynamic names.
     *
     * @return Relation|null
     */
    private function localRelation(Node $node): ?array
    {
        $isAccess = $node instanceof Expr\PropertyFetch || $node instanceof Expr\NullsafePropertyFetch
            || $node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall;
        $isLocal = $isAccess && $node->var instanceof Expr\Variable && $node->var->name === 'this';
        if (! $isLocal) {
            return null;
        }

        $isField = $node instanceof Expr\PropertyFetch || $node instanceof Expr\NullsafePropertyFetch;
        $key = $isField ? 'fields' : self::CALLS;
        $name = $this->literalMember($node->name);

        return $name === null ? [self::UNKNOWN, 'dynamic this member'] : [$key, $name];
    }

    /**
     * Braced string literals identify the same member as an ordinary identifier.
     */
    private function literalMember(Node $name): ?string
    {
        if ($name instanceof Node\Identifier) {
            return $name->toString();
        }

        return $name instanceof Node\Scalar\String_ ? $name->value : null;
    }

    /**
     * Literal self calls can resolve locally; parent and late static binding need more scope.
     *
     * @return Relation|null
     */
    private function staticRelation(Node $node): ?array
    {
        $isStatic = $node instanceof Expr\StaticCall && $node->class instanceof Node\Name;
        if (! $isStatic) {
            return null;
        }

        $receiver = strtolower($node->class->toString());
        $name = $this->literalMember($node->name);
        if ($receiver === 'self' && $name !== null) {
            return [self::CALLS, $name];
        }

        return in_array($receiver, ['self', 'parent', 'static'], true)
            ? [self::UNKNOWN, 'unresolved '.$receiver.' call']
            : null;
    }

    /**
     * Classify uses of this by the parser's node discriminator, including implicit protocols.
     *
     * @return Relation|null
     */
    private function thisUsage(Node $node, ?Node $parent): ?array
    {
        $isThis = $node instanceof Expr\Variable && $node->name === 'this';
        $isLocal = $isThis && $parent instanceof Node;
        if (! $isLocal) {
            return null;
        }

        return match ($parent->getType()) {
            'Expr_FuncCall'              => [self::CALLS, '__invoke'],
            'Expr_Cast_String'           => [self::CALLS, '__tostring'],
            'Stmt_Foreach', 'Expr_Clone' => [self::UNKNOWN, 'implicit iteration or clone of this'],
            'Arg', 'Expr_Assign'         => [self::UNKNOWN, 'this passed or aliased'],
            default                      => null,
        };
    }

    /**
     * Traverse only syntax children, never parent attributes or attached analysis metadata.
     *
     * @return iterable<Node>
     */
    private function children(Node $node): iterable
    {
        $keys = array_fill_keys($node->getSubNodeNames(), null);
        $fields = array_replace($keys, array_intersect_key(get_object_vars($node), $keys));
        $groups = array_map(
            static fn (mixed $value): array => array_filter(is_array($value) ? $value : [$value], static fn (mixed $child): bool => $child instanceof Node),
            $fields,
        );

        foreach ($groups as $children) {
            yield from $children;
        }
    }
}
