<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Composition;

use Cosmira\Soda\Analysis\Complexity\CompoundConditionFingerprint;
use Cosmira\Soda\Analysis\Complexity\CompoundConditionScope;
use Cosmira\Soda\Analysis\Control\TypeDispatchAnalysis;
use Cosmira\Soda\Analysis\ForwardedCall;
use Cosmira\Soda\Analysis\Structure\Delegation\TrivialDelegatingMethodProbe;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Captures method behavior and lexical provenance before releasing the source AST.
 *
 * @phpstan-import-type Method from BehaviorComposition
 *
 * @phpstan-type Condition array{key: string, properties: list<string>, relativeConstants: list<string>, line: int}
 */
final class MethodBehaviorFacts
{
    /**
     * Retain evidence for composition without multiplying trait aliases into distinct decisions.
     *
     * @return Method
     */
    public static function collect(Stmt\ClassMethod $method, string $owner, ?string $scope): array
    {
        return [
            'name'        => $method->name->toString(), 'line' => $method->getStartLine(),
            'visibility'  => self::visibility($method),
            'abstract'    => $method->isAbstract(),
            'scope'       => $scope,
            'origin'      => strtolower($owner).'::'.$method->name->toLowerString(),
            'delegate'    => (new TrivialDelegatingMethodProbe)->delegatedProperty($method),
            'constructor' => self::constructor($method),
            'target'      => (new ForwardedCall)->target($method),
            'dispatches'  => (new TypeDispatchAnalysis)->decisions($method),
            'conditions'  => self::conditions($method),
        ];
    }

    /**
     * Resolve visibility without nesting decisions in the returned data shape.
     */
    private static function visibility(Stmt\ClassMethod $method): string
    {
        return match (true) {
            $method->isPrivate()   => 'private',
            $method->isProtected() => 'protected',
            default                => 'public',
        };
    }

    /**
     * Empty construction is transparent; a single property assignment records its destination.
     */
    private static function constructor(Stmt\ClassMethod $method): ?string
    {
        if ($method->name->toLowerString() !== '__construct') {
            return null;
        }

        $field = '*';
        foreach ($method->stmts ?? [] as $statement) {
            if ($statement->getType() === 'Stmt_Nop') {
                continue;
            }

            if ($field !== '*' || ! $statement instanceof Stmt\Expression) {
                return null;
            }

            $assignment = $statement->expr;
            if (! $assignment instanceof Expr\Assign || ! $assignment->expr instanceof Expr\Variable) {
                return null;
            }

            $field = self::directProperty($assignment->var);
        }

        return $field;
    }

    /**
     * A constructor wiring assignment must target a named field on this instance.
     */
    private static function directProperty(Expr $property): ?string
    {
        $isDirect = $property instanceof Expr\PropertyFetch && $property->var instanceof Expr\Variable;
        if (! $isDirect || $property->var->name !== 'this' || ! $property->name instanceof Node\Identifier) {
            return null;
        }

        return $property->name->toString();
    }

    /**
     * Record required field names separately so inherited declarations can validate the read.
     *
     * @return list<Condition>
     */
    private static function conditions(Stmt\ClassMethod $method): array
    {
        $result = [];
        $fingerprint = new CompoundConditionFingerprint;
        foreach ((new CompoundConditionScope)->conditions($method->stmts ?? []) as $condition) {
            $properties = [];
            foreach ((new NodeFinder)->findInstanceOf($condition, Expr\PropertyFetch::class) as $property) {
                if ($property->var instanceof Expr\Variable && $property->var->name === 'this' && $property->name instanceof Node\Identifier) {
                    $properties[$property->name->toString()] = true;
                }
            }

            $key = $fingerprint->encode($condition, $properties);
            if ($key !== null && $fingerprint->hasBooleanOperator($condition)) {
                $result[] = ['key' => $key, 'properties' => array_keys($properties), 'relativeConstants' => self::relativeConstants($condition), 'line' => $condition->getStartLine()];
            }
        }

        return $result;
    }

    /**
     * Preserve relative constant owners for binding after trait and parent composition.
     *
     * @return list<string>
     */
    private static function relativeConstants(Expr $condition): array
    {
        $owners = [];
        foreach ((new NodeFinder)->findInstanceOf($condition, Expr\ClassConstFetch::class) as $constant) {
            if (! $constant->class instanceof Node\Name) {
                continue;
            }

            $owner = strtolower($constant->class->toString());
            if (in_array($owner, ['self', 'parent', 'static'], true)) {
                $owners[$owner] = true;
            }
        }

        return array_keys($owners);
    }
}
