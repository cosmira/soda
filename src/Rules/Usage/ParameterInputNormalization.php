<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\Usage\ParameterRead;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Recognizes a narrow entry-normalization idiom without exempting later parameter writes.
 *
 * @internal
 */
final readonly class ParameterInputNormalization
{
    /**
     * Accepted builtin parameters; optional output arguments are deliberately excluded.
     */
    private const NORMALIZERS = [
        'strtolower'  => ['string'],
        'strtoupper'  => ['string'],
        'trim'        => ['string', 'characters'],
        'ltrim'       => ['string', 'characters'],
        'rtrim'       => ['string', 'characters'],
        'str_replace' => ['search', 'replace', 'subject'],
    ];

    /**
     * Reject locally declared namespace functions that shadow normalization builtins.
     *
     * @param list<string> $declaredFunctions Lowercase fully qualified function names.
     */
    public function __construct(
        /**
         * Known source declarations that prevent assuming PHP's builtin fallback.
         */
        private array $declaredFunctions = [],
    ) {}

    /**
     * Accept each actual by-value input at most once in a consecutive entry prefix.
     *
     * @param array<string, true> $parameters
     *
     * @return array<int, true>
     */
    public function assignments(Node\FunctionLike $callable, array $parameters): array
    {
        $body = $callable instanceof Node\PropertyHook ? $callable->body : $callable->getStmts();
        if (! is_array($body)) {
            return [];
        }

        $allowed = [];
        foreach ($body as $statement) {
            if (! $statement instanceof Stmt\Expression) {
                break;
            }

            $name = $this->normalizedParameter($statement->expr, $callable);
            if ($name === null || ! isset($parameters[$name])) {
                break;
            }

            $allowed[spl_object_id($statement->expr)] = true;
            unset($parameters[$name]);
        }

        return $allowed;
    }

    /**
     * Only standalone assignments can form the normalization prefix.
     */
    private function normalizedParameter(Expr $assignment, Node\FunctionLike $callable): ?string
    {
        if (! $assignment instanceof Expr\Assign && ! $assignment instanceof Expr\AssignOp\Coalesce) {
            return null;
        }

        $name = $assignment->var instanceof Expr\Variable ? $assignment->var->name : null;
        if (! is_string($name)) {
            return null;
        }

        $accepted = $assignment instanceof Expr\Assign
            ? $this->isNormalization($assignment->expr, $name)
            : $this->hasNullDefault($callable, $name);

        return $accepted ? $name : null;
    }

    /**
     * Only a null default makes coalescing an optional input initialization.
     */
    private function hasNullDefault(Node\FunctionLike $callable, string $name): bool
    {
        foreach (array_reverse($callable->getParams()) as $param) {
            if ($param->variadic) {
                continue;
            }

            if (! $param->default instanceof Expr) {
                break;
            }

            if ($param->var instanceof Expr\Variable && $param->var->name === $name) {
                return $param->default instanceof Expr\ConstFetch && $param->default->name->toLowerString() === 'null';
            }
        }

        return false;
    }

    /**
     * Permit scalar casts and a small vocabulary of conventional string normalization calls.
     */
    private function isNormalization(Expr $expression, string $parameter): bool
    {
        if ($this->isScalarCast($expression)) {
            return $this->isInput($expression->expr, $parameter) || $this->isNormalization($expression->expr, $parameter);
        }

        return $expression instanceof Expr\FuncCall && $this->isNormalizationCall($expression, $parameter);
    }

    /**
     * Limit cast exceptions to scalar representations, excluding object/array reshaping.
     *
     * @phpstan-assert-if-true Expr\Cast $expression
     */
    private function isScalarCast(Expr $expression): bool
    {
        return $expression instanceof Expr\Cast && in_array($expression->getType(), [
            'Expr_Cast_String', 'Expr_Cast_Int', 'Expr_Cast_Double', 'Expr_Cast_Bool',
        ], true);
    }

    /**
     * Resolve the supported vocabulary and reject optional output arguments.
     */
    private function isNormalizationCall(Expr\FuncCall $call, string $parameter): bool
    {
        $names = $this->normalizerParameters($call);
        if ($names === null) {
            return false;
        }

        $args = $this->normalizationArguments($call, $names);
        $input = $args['subject'] ?? $args['string'] ?? null;
        if ($input === null || (! $this->isInput($input, $parameter) && ! $this->isNormalization($input, $parameter))) {
            return false;
        }

        if (array_key_exists('string', $args)) {
            return ! array_key_exists('characters', $args) || $this->isScalarLiteral($args['characters']);
        }

        return array_key_exists('search', $args) && array_key_exists('replace', $args)
            && $this->isReplacement($args['search'], $args['replace']);
    }

    /**
     * An unqualified namespace call can resolve to a source function instead of PHP's builtin.
     *
     * @return list<string>|null
     */
    private function normalizerParameters(Expr\FuncCall $call): ?array
    {
        $name = ParameterRead::functionName($call);
        if (! $name instanceof Node\Name || in_array(strtolower(CallableIdentity::name($call)), $this->declaredFunctions, true)) {
            return null;
        }

        return self::NORMALIZERS[$name->toLowerString()] ?? null;
    }

    /**
     * A named argument cannot bind a slot already filled by position.
     *
     * @param list<string> $names
     *
     * @return array<string, Expr>
     */
    private function normalizationArguments(Expr\FuncCall $call, array $names): array
    {
        $args = [];
        $positional = $names;
        foreach ($call->args as $argument) {
            if (! $argument instanceof Node\Arg || $argument->unpack || $argument->byRef) {
                return [];
            }

            $name = $argument->name?->toString();
            if ($name !== null) {
                $positional = [];
            }

            $name ??= array_shift($positional);
            if ($name === null || ! in_array($name, $names, true) || array_key_exists($name, $args)) {
                return [];
            }

            $args[$name] = $argument->value;
        }

        return $args;
    }

    /**
     * PHP accepts a replacement list only when the search is also a list.
     */
    private function isReplacement(Expr $search, Expr $replace): bool
    {
        if ($this->isScalarLiteral($search)) {
            return $this->isScalarLiteral($replace);
        }

        return $this->isLiteralArray($search) && ($this->isScalarLiteral($replace) || $this->isLiteralArray($replace));
    }

    /**
     * Replacement lists may contain only literal values and keys without unpacking or references.
     */
    private function isLiteralArray(Expr $value): bool
    {
        if (! $value instanceof Expr\Array_) {
            return false;
        }

        foreach ($value->items as $item) {
            if ($item->unpack || $item->byRef || ! $this->isScalarLiteral($item->value)) {
                return false;
            }

            if ($item->key !== null && ! $this->isScalarLiteral($item->key)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Literal options cannot substitute a different input or invoke another operation.
     */
    private function isScalarLiteral(Expr $value): bool
    {
        return in_array($value->getType(), ['Scalar_String', 'Scalar_Int', 'Scalar_Float'], true);
    }

    /**
     * Only the same statically named input can participate in its normalization.
     */
    private function isInput(Expr $expression, string $parameter): bool
    {
        return $expression instanceof Expr\Variable && $expression->name === $parameter;
    }
}
