<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Representation;

use PhpParser\Node;
use PhpParser\Node\Expr;

/**
 * Reduces native value syntax into bounded scalar facts for RepresentationFacts.
 *
 * The enclosing call syntax handles composite expressions under the same budget.
 *
 * @phpstan-import-type Expression from RepresentationFacts
 * @phpstan-import-type Item from RepresentationFacts
 * @phpstan-import-type Statement from RepresentationFacts
 *
 * @internal
 */
trait RepresentationValueSyntax
{
    /**
     * Canonical native name of PHP's null literal value.
     */
    private const NATIVE_NULL = 'null';

    /**
     * Discriminants shared by the bounded value reducer and return transport proof.
     */
    private const VALUE_LITERAL = 'literal';

    /**
     * Native array construction shared by the reducer and return transport proof.
     */
    private const VALUE_ARRAY = 'array';

    /**
     * A returned allocation may eagerly consume pure arguments; nested allocations remain effects.
     *
     * @param Expression $value
     *
     * @return array<string, true>|null
     */
    private static function returnedVariables(array $value): ?array
    {
        if ($value['op'] !== 'new') {
            return self::pureReturnVariables($value);
        }

        if ($value['class'] === null || in_array($value['class'], ['self', 'static', 'parent'], true)) {
            return null;
        }

        $variables = [];
        foreach ($value['args'] as $argument) {
            if ($argument['unpack'] || $argument['byRef']) {
                return null;
            }

            $reads = self::pureReturnVariables($argument['value']);
            if ($reads === null) {
                return null;
            }

            $variables += $reads;
        }

        return $variables;
    }

    /**
     * Only local values, native literals and array values are read without intervening dispatch.
     *
     * @param Expression $value
     *
     * @return array<string, true>|null
     */
    private static function pureReturnVariables(array $value): ?array
    {
        return match ($value['op']) {
            'variable'          => [$value['name'] => true],
            self::VALUE_LITERAL => [],
            self::VALUE_ARRAY   => self::arrayReturnVariables($value['items']),
            default             => null,
        };
    }

    /**
     * Literal keys cannot mutate a later value binding or introduce a deferred scope.
     *
     * @param list<Item> $items
     *
     * @return array<string, true>|null
     */
    private static function arrayReturnVariables(array $items): ?array
    {
        $variables = [];
        foreach ($items as $item) {
            $reads = self::pureReturnVariables($item['value']);
            if ($reads === null) {
                return null;
            }

            $variables += $reads;
        }

        return $variables;
    }

    /**
     * Only values select names in compact(), including nested lists.
     *
     * @param array<array-key, Node\Arg|Node\ArrayItem> $items
     */
    private static function canSelectFailure(array $items, string $name): bool
    {
        foreach ($items as $item) {
            $value = $item->value;
            $selected = match (true) {
                $value instanceof Expr\Array_          => self::canSelectFailure($value->items, $name),
                $value instanceof Node\Scalar\String_  => $value->value === $name,
                default                                => true,
            };
            if ($selected) {
                return true;
            }
        }

        return false;
    }

    /**
     * PHP converts canonical integer strings to integer offsets but preserves leading zeros.
     * Reject collisions before any consumer can trace an overwritten item.
     *
     * @param Expression|null        $key
     * @param array<array-key, true> $keys
     */
    private static function arrayKey(?array $key, array &$keys): int|string|null
    {
        if ($key === null) {
            if (array_key_exists(PHP_INT_MAX, $keys)) {
                return null;
            }

            $keys[] = true;

            return array_key_last($keys);
        }

        if ($key['op'] !== self::VALUE_LITERAL) {
            return null;
        }

        $value = $key['value'];
        $offset = match (true) {
            is_int($value), is_bool($value) => (int) $value,
            is_float($value)                => self::floatOffset($value),
            is_string($value)               => array_key_first([$value => true]),
            default                         => '',
        };
        if ($offset === null || array_key_exists($offset, $keys)) {
            return null;
        }

        $keys[$offset] = true;

        return $offset;
    }

    /**
     * A lossy implicit conversion of a float key can emit PHP diagnostics.
     */
    private static function floatOffset(float $value): ?int
    {
        $fits = $value >= PHP_INT_MIN && $value < -(float) PHP_INT_MIN && floor($value) === $value;

        return $fits ? (int) $value : null;
    }

    /**
     * A computed argument position may select the same slot as the catch variable.
     */
    private static function canReadArgument(?Node $offset, int $position): bool
    {
        return ! $offset instanceof Node\Scalar\Int_ || $offset->value === $position;
    }

    /**
     * Resolve a declared parameter name shared by signature and constructor promotion facts.
     */
    private static function parameterName(Node $variable): ?string
    {
        return $variable instanceof Expr\Variable && is_string($variable->name) ? $variable->name : null;
    }

    /**
     * A literal null default makes a parameter nullable. Property promotion requires an explicit nullable type.
     *
     * @param Expression|null $default
     */
    private static function typeWithDefault(?string $type, ?array $default): ?string
    {
        if (($default['op'] ?? null) !== self::VALUE_LITERAL || ($default['type'] ?? null) !== self::NATIVE_NULL) {
            return $type;
        }

        if ($type === null || $type === 'mixed' || str_starts_with($type, '?') || in_array(self::NATIVE_NULL, explode('|', $type), true)) {
            return $type;
        }

        return $type.'|'.self::NATIVE_NULL;
    }

    /**
     * Normalize native contracts after name resolution; leave late static binding unknown.
     */
    private static function nativeType(?Node $type, ?string $class): ?string
    {
        if (! $type instanceof Node) {
            return null;
        }

        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            return implode($type instanceof Node\UnionType ? '|' : '&', array_map(static fn (Node $part): string => self::nativeType($part, $class) ?? '', $type->types));
        }

        $nullable = $type instanceof Node\NullableType;
        $name = self::nativeName($nullable ? $type->type : $type);
        $resolved = $name === 'self' ? ($class ?? $name) : $name;

        return $nullable ? '?'.$resolved : $resolved;
    }

    /**
     * The enclosing call syntax resolves class imports and built-in identifiers.
     */
    abstract private static function nativeName(Node $type): string;

    /**
     * An assignment statement binds its target; other expressions only produce a value.
     *
     * @return Statement
     */
    private static function expressionStatement(Node $node, ?string $class, int &$remaining, int $line): array
    {
        if ($node instanceof Expr\Assign) {
            return ['op' => 'assign', 'target' => self::expression($node->var, $class, $remaining),
                'value'  => self::expression($node->expr, $class, $remaining), 'line' => $line];
        }

        return ['op' => 'expression', 'value' => self::expression($node, $class, $remaining), 'line' => $line];
    }

    /**
     * Reduce leaf syntax to scalar facts before dispatching composite expressions.
     *
     * @return Expression
     */
    private static function expression(Node $node, ?string $class, int &$remaining): array
    {
        $line = $node->getStartLine();
        $remaining--;
        if ($remaining < 0) {
            return self::unknown('fact budget exceeded', $line);
        }

        return match (true) {
            $node instanceof Expr\Variable                                                                               => self::variable($node),
            $node instanceof Node\Scalar\String_, $node instanceof Node\Scalar\Int_, $node instanceof Node\Scalar\Float_ => self::literal($node->value, $line),
            $node instanceof Expr\ConstFetch                                                                             => self::constant($node),
            default                                                                                                      => self::composite($node, $class, $remaining),
        };
    }

    /**
     * Delegate calls and operators to the enclosing syntax under the current budget.
     *
     * @return Expression
     */
    abstract private static function composite(Node $node, ?string $class, int &$remaining): array;

    /**
     * Preserve scalar literal values and canonical primitive types.
     *
     * @return Expression
     */
    private static function literal(int|float|string|bool|null $value, int $line): array
    {
        return ['op' => self::VALUE_LITERAL, 'value' => $value, 'type' => get_debug_type($value), 'line' => $line];
    }

    /**
     * A literal variable name identifies the same binding as a direct variable.
     *
     * @return Expression
     */
    private static function variable(Expr\Variable $node): array
    {
        $name = $node->name instanceof Node\Scalar\String_ ? $node->name->value : $node->name;

        return is_string($name)
            ? ['op' => 'variable', 'name' => $name, 'line' => $node->getStartLine()]
            : self::unknown('dynamic variable', $node->getStartLine());
    }

    /**
     * Only PHP's built-in constants have intrinsic literal contracts.
     *
     * @return Expression
     */
    private static function constant(Expr\ConstFetch $node): array
    {
        $name = strtolower($node->name->toString());
        if (! in_array($name, [self::NATIVE_NULL, 'true', 'false'], true)) {
            return self::unknown($node->getType(), $node->getStartLine());
        }

        return self::literal($name === self::NATIVE_NULL ? null : $name === 'true', $node->getStartLine());
    }

    /**
     * Preserve operators and casts even when the eventual semantic result is unknown.
     *
     * @return Expression
     */
    private static function operation(Node $node, ?string $class, int &$remaining): array
    {
        $line = $node->getStartLine();
        if (($node instanceof Expr\UnaryMinus || $node instanceof Expr\UnaryPlus)
            && ($node->expr instanceof Node\Scalar\Int_ || $node->expr instanceof Node\Scalar\Float_)) {
            $number = $node->expr->value;

            return self::literal($node instanceof Expr\UnaryMinus ? -$number : $number, $line);
        }

        if ($node instanceof Expr\BinaryOp) {
            return ['op' => 'binary', 'operator' => $node->getOperatorSigil(), 'left' => self::expression($node->left, $class, $remaining),
                'right'  => self::expression($node->right, $class, $remaining), 'line' => $line];
        }

        if ($node instanceof Expr\Cast) {
            $types = ['Expr_Cast_String' => 'string', 'Expr_Cast_Int' => 'int', 'Expr_Cast_Double' => 'float',
                'Expr_Cast_Bool'         => 'bool', 'Expr_Cast_Array' => 'array', 'Expr_Cast_Object' => 'object', 'Expr_Cast_Unset' => self::NATIVE_NULL];

            return ['op' => 'cast', 'type' => $types[$node->getType()] ?? 'unknown', 'value' => self::expression($node->expr, $class, $remaining), 'line' => $line];
        }

        if ($node instanceof Expr\Array_) {
            return self::arrayExpression($node, $class, $remaining);
        }

        return self::unknown($node->getType(), $line);
    }

    /**
     * Keep bounded array items and explicitly reject unpacking or references.
     *
     * @return Expression
     */
    private static function arrayExpression(Expr\Array_ $node, ?string $class, int &$remaining): array
    {
        $items = [];
        $keys = [];
        foreach ($node->items as $item) {
            if ($item->unpack || $item->byRef) {
                return self::unknown('unsupported array item', $node->getStartLine());
            }

            $key = $item->key === null ? null : self::expression($item->key, $class, $remaining);
            $offset = self::arrayKey($key, $keys);
            if ($offset === null) {
                return self::unknown('ambiguous array offset', $node->getStartLine());
            }

            $literal = $key === null ? null : ['op' => self::VALUE_LITERAL, 'line' => $key['line'], 'value' => $offset, 'type' => is_int($offset) ? 'int' : 'string'];
            $items[] = ['key' => $literal, 'value' => self::expression($item->value, $class, $remaining)];
            if ($remaining < 0) {
                break;
            }
        }

        return ['op' => self::VALUE_ARRAY, 'items' => $items, 'line' => $node->getStartLine()];
    }

    /**
     * Store the precise syntax gap without holding the original expression.
     *
     * @return Expression
     */
    private static function unknown(string $reason, int $line): array
    {
        return ['op' => 'unknown', 'reason' => $reason, 'line' => $line];
    }
}
