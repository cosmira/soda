<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Architecture;

use Cosmira\Soda\Analysis\Composition\BehaviorComposition;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Collects local instance-method relationships for the owning cohesion graph.
 *
 * @phpstan-import-type Methods from BehaviorComposition
 *
 * @phpstan-type Relations array{fields: list<string>, calls: list<string>, unknown: list<string>}
 */
trait CohesionMethods
{
    /**
     * Local call edges include language protocols as well as named calls.
     */
    private const CALLS = 'calls';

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
        while ($nodes !== []) {
            $node = array_pop($nodes);
            if ($node instanceof Node\FunctionLike) {
                $result['unknown'] = [...$result['unknown'], 'nested callable may capture this'];

                continue;
            }

            if ($node instanceof Stmt\ClassLike) {
                continue;
            }

            $result = $this->relation($node, $result);
            array_push($nodes, ...$this->children($node));
        }

        $result['calls'] = array_map(strtolower(...), $result['calls']);

        return [
            'fields'  => array_values(array_unique($result['fields'])),
            'calls'   => array_values(array_unique($result['calls'])),
            'unknown' => array_values(array_unique($result['unknown'])),
        ];
    }

    /**
     * Keep each kind of evidence independent while sharing one method fact row.
     *
     * @param Relations $result
     *
     * @return Relations
     */
    private function relation(Node $node, array $result): array
    {
        $local = $this->localRelation($node, $result);
        $static = $this->staticRelation($node, $local);

        return $this->thisUsage($node, $static);
    }

    /**
     * Record literal instance accesses and preserve uncertainty about dynamic names.
     *
     * @param Relations $result
     *
     * @return Relations
     */
    private function localRelation(Node $node, array $result): array
    {
        $isAccess = $node instanceof Expr\PropertyFetch || $node instanceof Expr\NullsafePropertyFetch
            || $node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall;
        $isLocal = $isAccess && $node->var instanceof Expr\Variable && $node->var->name === 'this';
        if (! $isLocal) {
            return $result;
        }

        $isField = $node instanceof Expr\PropertyFetch || $node instanceof Expr\NullsafePropertyFetch;
        $key = $isField ? 'fields' : self::CALLS;
        $name = $this->literalMember($node->name);
        if ($name !== null) {
            $result[$key] = [...$result[$key], $name];

            return $result;
        }

        $result['unknown'] = [...$result['unknown'], 'dynamic this member'];

        return $result;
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
     * @param Relations $result
     *
     * @return Relations
     */
    private function staticRelation(Node $node, array $result): array
    {
        $isStatic = $node instanceof Expr\StaticCall && $node->class instanceof Node\Name;
        if (! $isStatic) {
            return $result;
        }

        $receiver = strtolower($node->class->toString());
        $name = $this->literalMember($node->name);
        if ($receiver === 'self' && $name !== null) {
            $result['calls'] = [...$result['calls'], $name];

            return $result;
        }

        $isLateBound = in_array($receiver, ['self', 'parent', 'static'], true);
        if ($isLateBound) {
            $result['unknown'] = [...$result['unknown'], 'unresolved '.$receiver.' call'];
        }

        return $result;
    }

    /**
     * Classify uses of this by the parser's node discriminator, including implicit protocols.
     *
     * @param Relations $result
     *
     * @return Relations
     */
    private function thisUsage(Node $node, array $result): array
    {
        $parent = $node->getAttribute('parent');
        $isThis = $node instanceof Expr\Variable && $node->name === 'this';
        $isLocal = $isThis && $parent instanceof Node;
        if (! $isLocal) {
            return $result;
        }

        $evidence = match ($parent->getType()) {
            'Expr_FuncCall'              => [self::CALLS, '__invoke'],
            'Expr_Cast_String'           => [self::CALLS, '__tostring'],
            'Stmt_Foreach', 'Expr_Clone' => ['unknown', 'implicit iteration or clone of this'],
            'Arg', 'Expr_Assign'         => ['unknown', 'this passed or aliased'],
            default                      => null,
        };
        if ($evidence !== null) {
            [$category, $reason] = $evidence;
            $result[$category] = [...$result[$category], $reason];
        }

        return $result;
    }

    /**
     * Traverse only syntax children, never parent attributes or attached analysis metadata.
     *
     * @return iterable<Node>
     */
    private function children(Node $node): iterable
    {
        $properties = get_object_vars($node);
        foreach ($node->getSubNodeNames() as $field) {
            $value = $properties[$field];
            foreach (is_array($value) ? $value : [$value] as $child) {
                if ($child instanceof Node) {
                    yield $child;
                }
            }
        }
    }
}
