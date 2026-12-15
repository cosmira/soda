<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Usage;

use Cosmira\Soda\Analysis\ParserException;
use PhpParser\ErrorHandler\Throwing;
use PhpParser\NameContext;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;

/**
 * Reads construction forwarding and return bounds from declared factory signatures.
 *
 * @internal
 */
trait FactorySignatures
{
    /**
     * PHPDoc names share the namespace and import table of their declaration.
     */
    private static function nameContext(Stmt\ClassLike $class, array $nodes): NameContext
    {
        $owner = $class->getAttribute(self::PARENT_ATTRIBUTE);
        while ($owner instanceof Node && ! $owner instanceof Stmt\Namespace_) {
            $owner = $owner->getAttribute(self::PARENT_ATTRIBUTE);
        }

        $context = new NameContext(new Throwing);
        $context->startNamespace($owner?->name);
        foreach ($owner->stmts ?? $nodes as $statement) {
            if ($statement->getStartFilePos() >= $class->getStartFilePos()) {
                break;
            }

            if (! $statement instanceof Stmt\Use_ && ! $statement instanceof Stmt\GroupUse) {
                continue;
            }

            self::importNames($statement, $context);
        }

        return $context;
    }

    /**
     * Group imports contribute their prefix while each item retains its own alias kind.
     */
    private static function importNames(Stmt\Use_|Stmt\GroupUse $statement, NameContext $context): void
    {
        foreach ($statement->uses as $use) {
            $name = $statement instanceof Stmt\GroupUse ? Name::concat($statement->prefix, $use->name) : $use->name;
            $context->addAlias($name, $use->getAlias()->toString(), $use->type !== Stmt\Use_::TYPE_UNKNOWN ? $use->type : $statement->type);
        }
    }

    /**
     * A native class declaration bounds an object input without relying on parameter names.
     */
    private static function nativeClass(?Node $type): ?string
    {
        return $type instanceof Name && ! $type->isSpecialClassName() ? $type->toLowerString() : null;
    }

    /**
     * Report the PCRE error before another pattern can overwrite it.
     *
     * @throws ParserException
     */
    private static function failDocblock(): never
    {
        throw new ParserException('Cannot parse PHPDoc: '.preg_last_error_msg());
    }

    /**
     * Only a single declared class type bounds the factory's receiver family.
     */
    private static function returnedClass(Stmt\ClassMethod $method, Stmt\ClassLike $class, array $nodes): ?string
    {
        if ($method->returnType instanceof Node) {
            return self::nativeClass($method->returnType);
        }

        $doc = $method->getDocComment()?->getText() ?? '';

        $count = preg_match_all('/@(?:phpstan-|psalm-)?return\s+/i', $doc);
        if ($count === false) {
            self::failDocblock();
        }

        if ($count !== 1) {
            return null;
        }

        $doc = preg_replace('~^\h*\*\h?~m', '', $doc) ?? self::failDocblock();
        $found = preg_match('~^\h*(?:/\*\*\h*)?@(?:phpstan-|psalm-)?return\s+(\\\\?[a-z_\x80-\xff][a-z0-9_\x80-\xff\\\\]*)(?=\s|\*/)(?!\s*[|&<\[])~mi', $doc, $match);
        if ($found === false) {
            self::failDocblock();
        }

        if ($found === 0) {
            return null;
        }

        $absolute = str_starts_with($match[1], '\\');
        $name = new Name($absolute ? substr($match[1], 1) : $match[1]);
        if ($name->isSpecialClassName()) {
            return null;
        }

        return $absolute ? $name->toLowerString() : self::nameContext($class, $nodes)->getResolvedClassName($name)->toLowerString();
    }

    /**
     * Require the whole explicit body to be a single parent constructor invocation.
     */
    private static function doesForwardConstructor(Stmt\ClassMethod $method): bool
    {
        if ($method->name->toLowerString() !== '__construct') {
            return false;
        }

        $call = self::parentCall($method);
        if (! $call instanceof Expr\StaticCall) {
            return false;
        }

        $parameters = [];
        foreach ($method->params as $parameter) {
            $parameters[] = ! $parameter->variadic && ! $parameter->byRef && $parameter->var instanceof Expr\Variable
                && is_string($parameter->var->name) ? $parameter->var->name : null;
        }

        $arguments = array_map(self::argument(...), array_values($call->args));

        return ! in_array(null, $parameters, true) && $parameters === $arguments;
    }

    /**
     * Read the sole body statement and require an actual parent constructor call.
     */
    private static function parentCall(Stmt\ClassMethod $method): ?Expr\StaticCall
    {
        $statements = array_filter($method->stmts ?? [], static fn (Node $node): bool => $node->getType() !== 'Stmt_Nop');
        $statement = count($statements) === 1 ? reset($statements) : null;
        $call = $statement instanceof Stmt\Expression ? $statement->expr : null;
        $isParent = $call instanceof Expr\StaticCall && $call->class instanceof Name
            && $call->class->toLowerString() === 'parent';
        if (! $isParent || ! $call->name instanceof Node\Identifier || $call->name->toLowerString() !== '__construct') {
            return null;
        }

        return $call;
    }

    /**
     * An abstract method alias adds a separate requirement within the exact importing use group.
     */
    private static function traitAliases(Stmt\ClassLike $class): array
    {
        $aliases = [];
        foreach ($class->getTraitUses() as $use) {
            foreach ($use->adaptations as $adaptation) {
                if (! $adaptation instanceof Stmt\TraitUseAdaptation\Alias) {
                    continue;
                }

                $name = ($adaptation->newName ?? $adaptation->method)->toLowerString();
                $sources = $adaptation->trait instanceof Node ? [$adaptation->trait] : $use->traits;
                $aliases[$name] = [...($aliases[$name] ?? []), [
                    'method'   => $adaptation->method->toLowerString(),
                    'renamed'  => $name !== $adaptation->method->toLowerString(),
                    'modifier' => $adaptation->newModifier,
                    'traits'   => array_map(static fn (Name $trait): string => $trait->toLowerString(), $sources),
                ]];
            }
        }

        return $aliases;
    }
}
