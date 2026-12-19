<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Structure;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\ClassFactsExtractor;

use function is_string;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\StaticPropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Name;

/**
 * @internal
 */
final class TellDontAskReceiverFingerprint
{
    /**
     * Scalar lexical binding identity attached before receiver queries are collected.
     */
    private const RECEIVER_BINDING = 'sodaReceiverBinding';

    /**
     * A direct receiver can be compared within a loop iteration even when its key is unstable.
     */
    private const RECEIVER_VERSION = 'sodaReceiverVersion';

    /**
     * Describe a call receiver in a form that can be compared with later expressions.
     */
    private function callExprFingerprint(Expr $expr): ?string
    {
        return match (true) {
            $expr instanceof MethodCall || $expr instanceof NullsafeMethodCall => $this->methodReceiverFingerprint($expr),
            $expr instanceof StaticCall                                        => $this->staticReceiverFingerprint($expr),
            default                                                            => null,
        };
    }

    /**
     * Describe a value expression so equivalent receivers can be recognized.
     */
    private function valueExprFingerprint(Expr $expr): ?string
    {
        return match (true) {
            $expr instanceof Variable && is_string($expr->name)  => '$'.$expr->name,
            $expr instanceof PropertyFetch                       => $this->propertyFingerprint($expr),
            $expr instanceof StaticPropertyFetch                 => $this->staticPropertyFingerprint($expr),
            default                                              => null,
        };
    }

    /**
     * Build the result from expr.
     */
    public function fromExpr(Expr $expr): ?string
    {
        $callFingerprint = $this->callExprFingerprint($expr);

        if ($callFingerprint !== null) {
            return $callFingerprint;
        }

        $valueFingerprint = $this->valueExprFingerprint($expr);

        if ($valueFingerprint !== null) {
            return $valueFingerprint;
        }

        return $expr instanceof ArrayDimFetch ? $this->arrayReceiverFingerprint($expr) : null;
    }

    /**
     * Describe the receiver and method targeted by a statically identifiable call.
     */
    public function forCall(MethodCall|NullsafeMethodCall|StaticCall $expr): ?string
    {
        if ($expr instanceof StaticCall) {
            return $expr->class instanceof Name ? ClassFactsExtractor::resolvedName($expr->class)->toString() : null;
        }

        if ($expr->var->getAttribute('sodaInternalReceiver') === true) {
            return null;
        }

        $receiver = $this->fromExpr($expr->var);
        if ($receiver === null) {
            return null;
        }

        $bindings = $this->receiverBindings($expr->var);

        if ($bindings === null) {
            return null;
        }

        return $bindings === [] ? $receiver : $receiver."\0".implode(';', $bindings);
    }

    /**
     * Return a statically known callable name, or null for a computed target.
     */
    public function callName(MethodCall|NullsafeMethodCall|StaticCall $expr): ?string
    {
        return $this->memberName($expr->name);
    }

    /**
     * Return a statically written member name, or null for a computed target.
     */
    private function memberName(Node\Identifier|Expr $name): ?string
    {
        if ($name instanceof Node\Scalar\String_ && preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/D', $name->value)) {
            return $name->value;
        }

        return $name instanceof Node\Identifier ? $name->toString() : null;
    }

    /**
     * Return method receiver fingerprint for the supplied analysis context.
     */
    private function methodReceiverFingerprint(MethodCall|NullsafeMethodCall $expr): ?string
    {
        $receiver = $this->fromExpr($expr->var);
        $method = $this->callName($expr);
        $isIncompleteCall = $receiver === null || $method === null;

        if ($isIncompleteCall) {
            return null;
        }

        $arguments = $this->receiverArguments($expr);

        return $arguments === null ? null : $receiver.'->'.$method.'('.$arguments.')';
    }

    /**
     * Return property fingerprint for the supplied analysis context.
     */
    private function propertyFingerprint(PropertyFetch $expr): ?string
    {
        $name = $this->memberName($expr->name);
        if ($name === null) {
            return null;
        }

        $receiver = $this->fromExpr($expr->var);

        return $receiver !== null ? $receiver.'->'.$name : null;
    }

    /**
     * Describe a statically named property receiver for expression comparison.
     */
    private function staticPropertyFingerprint(StaticPropertyFetch $expr): ?string
    {
        $name = $this->memberName($expr->name);
        $isDynamicCall = ! $expr->class instanceof Name || $name === null;
        if ($isDynamicCall) {
            return null;
        }

        return ClassFactsExtractor::resolvedName($expr->class)->toString().'::$'.$name;
    }

    /**
     * An indexed service is distinct from its container and from differently selected services.
     */
    private function arrayReceiverFingerprint(ArrayDimFetch $expr): ?string
    {
        $receiver = $this->fromExpr($expr->var);
        $key = $expr->dim instanceof Expr ? $this->stableValue($expr->dim) : null;

        return $receiver === null || $key === null ? null : $receiver.'['.$key.']';
    }

    /**
     * Literal selectors and unchanged lexical variables can select the same native lookup slot.
     */
    private function stableValue(Expr $value): ?string
    {
        if ($value instanceof Node\Scalar\String_) {
            return var_export($value->value, true);
        }

        $integer = $this->integerValue($value);
        if ($integer !== null) {
            return (string) $integer;
        }

        if ($value instanceof Expr\ClassConstFetch && $value->class instanceof Name
            && $value->name instanceof Node\Identifier && strtolower($value->name->toString()) === 'class') {
            return ClassFactsExtractor::resolvedName($value->class)->toString().'::class';
        }

        if ($value instanceof Variable && is_string($value->getAttribute(self::RECEIVER_BINDING))) {
            return $this->valueExprFingerprint($value);
        }

        return null;
    }

    /**
     * A unary sign on an integer token preserves a literal selector.
     */
    private function integerValue(Expr $value): ?int
    {
        if ($value instanceof Node\Scalar\Int_) {
            return $value->value;
        }

        $kind = $value->getType();
        if (! in_array($kind, ['Expr_UnaryPlus', 'Expr_UnaryMinus'], true)) {
            return null;
        }

        $literals = array_filter(get_object_vars($value), static fn (mixed $part): bool => $part instanceof Node\Scalar\Int_);
        $operand = $literals['expr'] ?? null;

        if ($operand === null) {
            return null;
        }

        return $kind === 'Expr_UnaryMinus' ? -$operand->value : $operand->value;
    }

    /**
     * A class call result includes its selected method and arguments, rather than the class alone.
     */
    private function staticReceiverFingerprint(StaticCall $call): ?string
    {
        $method = $this->callName($call);
        $arguments = $this->receiverArguments($call);
        if (! $call->class instanceof Name || $method === null || $arguments === null) {
            return null;
        }

        return ClassFactsExtractor::resolvedName($call->class)->toString().'::'.$method.'('.$arguments.')';
    }

    /**
     * Effectful and unpacked selectors do not establish repeatable factory results.
     */
    private function receiverArguments(MethodCall|NullsafeMethodCall|StaticCall $call): ?string
    {
        if (! CallableIdentity::isInvocation($call)) {
            return null;
        }

        $arguments = [];
        foreach ($call->getArgs() as $argument) {
            $value = $this->stableValue($argument->value);
            if ($value === null || $argument->unpack || $argument->byRef) {
                return null;
            }

            $name = $argument->name === null ? '' : $argument->name->toString().': ';
            $arguments[] = $name.$value;
        }

        return implode(', ', $arguments);
    }

    /**
     * Binding versions remain internal; the diagnostic keeps the ordinary receiver expression.
     *
     * @return list<string>|null
     */
    private function receiverBindings(Expr $expr, string $attribute = self::RECEIVER_VERSION): ?array
    {
        if ($expr instanceof Variable) {
            $binding = $expr->getAttribute($attribute);

            return is_string($binding) ? [$binding] : null;
        }

        if ($expr instanceof ArrayDimFetch || $expr instanceof PropertyFetch) {
            return $this->lookupBindings($expr, $attribute);
        }

        if ($expr instanceof MethodCall || $expr instanceof NullsafeMethodCall || $expr instanceof StaticCall) {
            return $this->callBindings($expr, $attribute);
        }

        return [];
    }

    /**
     * A lookup depends on its container, its selector and the last write to that slot.
     *
     * @return list<string>|null
     */
    private function lookupBindings(ArrayDimFetch|PropertyFetch $expr, string $attribute): ?array
    {
        $base = $this->receiverBindings($expr->var, $expr instanceof ArrayDimFetch ? self::RECEIVER_BINDING : $attribute);
        if ($base === null) {
            return null;
        }

        if ($expr instanceof ArrayDimFetch && $expr->dim instanceof Variable) {
            $key = $expr->dim->getAttribute(self::RECEIVER_BINDING);
            if (! is_string($key)) {
                return null;
            }

            $base[] = $key;
        }

        $version = $expr->getAttribute(self::RECEIVER_VERSION);
        if (is_string($version)) {
            $base[] = $version;
        }

        return $base;
    }

    /**
     * Factory selectors retain argument bindings and the instance receiver's indexed base.
     *
     * @return list<string>|null
     */
    private function callBindings(MethodCall|NullsafeMethodCall|StaticCall $expr, string $attribute): ?array
    {
        if (! CallableIdentity::isInvocation($expr)) {
            return null;
        }

        $bindings = [];
        foreach ($expr->getArgs() as $argument) {
            if (! $argument->value instanceof Variable) {
                continue;
            }

            $selector = $argument->value->getAttribute(self::RECEIVER_BINDING);
            if (! is_string($selector)) {
                return null;
            }

            $bindings[] = $selector;
        }

        if ($expr instanceof StaticCall) {
            return $bindings;
        }

        $base = $this->receiverBindings($expr->var, $attribute);

        return $base === null ? null : [...$base, ...$bindings];
    }
}
