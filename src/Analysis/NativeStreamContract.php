<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Recognizes hooks on stream wrappers explicitly registered in the same file.
 */
final readonly class NativeStreamContract
{
    /**
     * Attribute key under which the parser stores the syntactic parent node.
     */
    private const PARENT = 'parent';

    /**
     * PHP passes these arguments even when the implementation comes from a trait.
     */
    private const HOOKS = [
        'stream_open'     => 4, 'stream_set_option' => 3, 'stream_metadata' => 3,
        'mkdir'           => 3, 'url_stat' => 2, 'stream_seek' => 2,
        'dir_opendir'     => 2, 'rename' => 2, 'rmdir' => 2,
        'stream_cast'     => 1, 'stream_lock' => 1, 'stream_read' => 1,
        'stream_truncate' => 1, 'stream_write' => 1, 'unlink' => 1,
    ];

    /**
     * Index proven native hook signatures for metric checks in the same file.
     *
     * @param Node[] $nodes
     *
     * @return array<string, int>
     */
    public static function signatures(array $nodes): array
    {
        $finder = new NodeFinder;
        $calls = array_filter($finder->findInstanceOf($nodes, Expr\FuncCall::class), self::isRegistration(...));
        if ($calls === []) {
            return [];
        }

        $functions = $finder->findInstanceOf($nodes, Stmt\Function_::class);
        $locals = array_fill_keys(array_map(static fn (Stmt\Function_ $function): string => strtolower(CallableIdentity::name($function)), $functions), true);
        $registered = [];
        foreach ($calls as $call) {
            if (array_key_exists(strtolower(CallableIdentity::name($call)), $locals)) {
                continue;
            }

            $name = self::registeredOwner($call);
            if ($name !== null) {
                $registered[$name] = true;
            }
        }

        $signatures = [];
        foreach ($finder->findInstanceOf($nodes, Stmt\Class_::class) as $owner) {
            if (! array_key_exists(strtolower(CallableIdentity::type($owner)), $registered)) {
                continue;
            }

            $signatures += self::hooks($owner);
        }

        return $signatures;
    }

    /**
     * Only public instance methods can implement stream hooks.
     *
     * @return array<string, int>
     */
    private static function hooks(Stmt\Class_ $owner): array
    {
        $hooks = [];
        foreach (self::HOOKS as $name => $arity) {
            $method = $owner->getMethod($name);
            if ($method instanceof Stmt\ClassMethod && (! $method->isPublic() || $method->isStatic())) {
                continue;
            }

            $hooks[strtolower(CallableIdentity::type($owner)).'::'.$name] = $arity;
        }

        return $hooks;
    }

    /**
     * Preserve only the documented native positions, never arbitrary extra inputs.
     */
    public static function arity(Node\FunctionLike $callable): int
    {
        $attributes = $callable->getAttributes();
        if (! (($attributes[self::PARENT] ?? null) instanceof Stmt\Class_) || ! $callable instanceof Stmt\ClassMethod) {
            return 0;
        }

        return self::signatures([$attributes[self::PARENT]])[strtolower(CallableIdentity::name($callable))] ?? 0;
    }

    /**
     * Only calls to PHP's registration functions can establish a wrapper contract.
     */
    private static function isRegistration(Expr\FuncCall $call): bool
    {
        return $call->name instanceof Node\Name
            && in_array(ClassFactsExtractor::resolvedName($call->name)->toLowerString(), ['stream_wrapper_register', 'stream_register_wrapper'], true)
            && CallableIdentity::isInvocation($call);
    }

    /**
     * Require a registration expression naming the declaring class itself.
     */
    private static function registeredOwner(Expr\FuncCall $call): ?string
    {
        $value = self::classArgument($call);
        if ($value instanceof Node\Scalar\String_) {
            $literal = strtolower($value->value);

            return str_starts_with($literal, '\\') ? substr($literal, 1) : $literal;
        }

        $name = self::className($value);
        if ($name !== 'self' && $name !== 'static') {
            return $name;
        }

        $owner = self::lexicalClass($call);
        if (! $owner instanceof Stmt\Class_ || ($name === 'static' && ! $owner->isFinal())) {
            return null;
        }

        return strtolower(CallableIdentity::type($owner));
    }

    /**
     * A named function resets the class scope, while closures retain it.
     */
    private static function lexicalClass(Node $node): ?Stmt\ClassLike
    {
        $owner = $node;
        while (true) {
            if ($owner instanceof Stmt\ClassLike) {
                return $owner;
            }

            $attributes = $owner->getAttributes();
            if ($owner instanceof Stmt\Function_ || ! (($attributes[self::PARENT] ?? null) instanceof Node)) {
                return null;
            }

            $owner = $attributes[self::PARENT];
        }
    }

    /**
     * Resolve only constant class names, keeping late binding distinct.
     */
    private static function className(?Expr $value): ?string
    {
        if ($value instanceof Node\Scalar\MagicConst\Class_) {
            return 'self';
        }

        if (! $value instanceof Expr\ClassConstFetch || ! $value->class instanceof Node\Name
            || $value->name instanceof Expr || $value->name->toLowerString() !== 'class') {
            return null;
        }

        return ClassFactsExtractor::resolvedName($value->class)->toLowerString();
    }

    /**
     * Named arguments can put the wrapper before the protocol.
     */
    private static function classArgument(Expr\FuncCall $call): ?Expr
    {
        foreach (array_values($call->getArgs()) as $position => $argument) {
            $name = $argument->name?->toString();
            if ($name === 'class' || ($name === null && $position === 1 && ! $argument->unpack)) {
                return $argument->value;
            }
        }

        return null;
    }
}
