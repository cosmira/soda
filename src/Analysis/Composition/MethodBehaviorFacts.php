<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Composition;

use Cosmira\Soda\Analysis\Complexity\CompoundConditionFingerprint;
use Cosmira\Soda\Analysis\Complexity\CompoundConditionScope;
use Cosmira\Soda\Analysis\Complexity\StatementLists;
use Cosmira\Soda\Analysis\Control\TypeDispatchAnalysis;
use Cosmira\Soda\Analysis\ForwardedCall;
use Cosmira\Soda\Analysis\Usage\ParameterRead;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;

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
        $target = (new ForwardedCall)->target($method);
        $delegate = null;
        if (! $method->isStatic() && $target !== null && str_starts_with($target, '@property:')) {
            [$delegate] = explode('::', substr($target, strlen('@property:')), 2);
        }

        return [
            'name'        => $method->name->toString(), 'line' => $method->getStartLine(),
            'visibility'  => self::visibility($method),
            'abstract'    => $method->isAbstract(), 'static' => $method->isStatic(),
            'scope'       => $scope,
            'origin'      => strtolower($owner).'::'.$method->name->toLowerString(),
            'delegate'    => $delegate,
            'constructor' => self::constructor($method),
            'target'      => $target,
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

        $statements = StatementLists::executable($method->stmts ?? []);
        if ($statements === []) {
            return '*';
        }

        if (count($statements) !== 1 || ! $statements[0] instanceof Stmt\Expression) {
            return null;
        }

        $assignment = $statements[0]->expr;
        if (! $assignment instanceof Expr\Assign) {
            return null;
        }

        foreach ($method->params as $parameter) {
            if (ParameterRead::isVariable($assignment->expr, $parameter)) {
                return self::directProperty($assignment->var);
            }
        }

        return null;
    }

    /**
     * A constructor wiring assignment must target a named field on this instance.
     */
    private static function directProperty(Expr $property): ?string
    {
        $isDirect = $property instanceof Expr\PropertyFetch && $property->var instanceof Expr\Variable;
        if (! $isDirect || $property->var->name !== 'this') {
            return null;
        }

        return match (true) {
            $property->name instanceof String_ && preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/D', $property->name->value) => $property->name->value,
            $property->name instanceof Expr                                                                                           => null,
            default                                                                                                                   => $property->name->toString(),
        };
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
            [$properties, $owners] = self::bindings($condition);
            $key = $fingerprint->encode($condition, $properties);
            if ($key !== null && $fingerprint->hasBooleanOperator($condition)) {
                $result[] = ['key' => $key, 'properties' => array_keys($properties), 'relativeConstants' => array_keys($owners), 'line' => $condition->getStartLine()];
            }
        }

        return $result;
    }

    /**
     * A snapshot used twice shares its subexpressions, including their lexical bindings.
     *
     * @return array{array<string, true>, array<string, true>}
     */
    private static function bindings(Expr $condition): array
    {
        $properties = [];
        $owners = [];
        foreach (self::operands($condition) as $node) {
            $property = self::directProperty($node);
            if ($property !== null) {
                $properties[$property] = true;
            }

            if (! $node instanceof Expr\ClassConstFetch || $node->class instanceof Expr) {
                continue;
            }

            $owner = strtolower($node->class->toString());
            if (in_array($owner, ['self', 'parent', 'static'], true)) {
                $owners[$owner] = true;
            }
        }

        return [$properties, $owners];
    }

    /**
     * Visit each operand once in source order without expanding shared subtrees.
     *
     * @return iterable<Expr>
     */
    private static function operands(Expr $condition): iterable
    {
        $seen = [];
        $pending = [$condition];
        while ($pending !== []) {
            $node = array_pop($pending);
            $id = spl_object_id($node);
            if (array_key_exists($id, $seen)) {
                continue;
            }

            $seen[$id] = true;
            yield $node;

            $fields = get_object_vars($node);
            foreach (array_reverse($node->getSubNodeNames()) as $name) {
                if (! $fields[$name] instanceof Expr) {
                    continue;
                }

                $pending[] = $fields[$name];
            }
        }
    }
}
