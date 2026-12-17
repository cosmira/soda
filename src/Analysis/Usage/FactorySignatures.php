<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Usage;

use Cosmira\Soda\Analysis\ParserException;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt;
use PhpParser\NodeVisitor\NameResolver;

/**
 * Reads construction forwarding and return bounds from declared factory signatures.
 *
 * @phpstan-import-type TraitImport from \Cosmira\Soda\Analysis\InheritedParameterContracts
 *
 * @internal
 */
trait FactorySignatures
{
    /**
     * Exclude computed names from positional forwarding.
     */
    abstract private static function variableName(Node $value): ?string;

    /**
     * Only direct positional variables can forward a constructor input.
     */
    abstract private static function argument(Node $argument): ?string;

    /**
     * Preserve property case until the caller knows it has a method.
     */
    private static function literalMember(Node $name): ?string
    {
        return match (true) {
            $name instanceof Node\Identifier     => $name->toString(),
            $name instanceof Node\Scalar\String_ => $name->value,
            default                              => null,
        };
    }

    /**
     * Replay only preceding imports from the declaration's own namespace block.
     *
     * @param Node[] $nodes
     */
    private static function resolveReturnName(Node $node, array $nodes, Name $name): string
    {
        $resolver = new NameResolver;
        $resolver->beforeTraverse($nodes);

        $statements = $nodes;
        for ($owner = $node; $owner instanceof Node; $owner = $owner->getAttribute('parent')) {
            if (! $owner instanceof Stmt\Namespace_) {
                continue;
            }

            $resolver->enterNode($owner);
            $statements = $owner->stmts;

            break;
        }

        foreach ($statements as $statement) {
            if ($statement->getStartFilePos() >= $node->getStartFilePos()) {
                break;
            }

            if ($statement instanceof Stmt\Use_ || $statement instanceof Stmt\GroupUse) {
                $resolver->enterNode($statement);
            }
        }

        $context = $resolver->getNameContext();
        $type = $name->toString();
        if (str_starts_with($type, 'namespace\\')) {
            return ltrim(strtolower($context->getNamespace()?->toString() ?? '').'\\'.substr($type, 10), '\\');
        }

        return $context->getResolvedClassName($name)->toLowerString();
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
     *
     * @param Node[] $nodes
     *
     * @throws ParserException
     */
    private static function returnedClass(Stmt\ClassMethod $method, Stmt\ClassLike $class, array $nodes): ?string
    {
        if ($method->returnType instanceof Node) {
            return self::nativeClass($method->returnType);
        }

        $type = self::documentedReturn($method->getDocComment()?->getText() ?? '');
        if ($type === null) {
            return null;
        }

        $name = new Name(ltrim($type, '\\'));
        if ($name->isSpecialClassName()) {
            return null;
        }

        return str_starts_with($type, '\\') ? $name->toLowerString() : self::resolveReturnName($class, $nodes, $name);
    }

    /**
     * Conflicting tags and compound types cannot establish a single receiver family.
     *
     * @throws ParserException
     */
    private static function documentedReturn(string $comment): ?string
    {
        $doc = preg_replace('~^\h*\*\h?~m', '', str_replace(["\r\n", "\r"], "\n", $comment)) ?? self::failDocblock();
        $tag = '^\h*(?:/\*\*\h*)?@(?:phpstan-|psalm-)?return\s+';
        $count = preg_match_all('~'.$tag.'~mi', $doc);
        if ($count === false) {
            self::failDocblock();
        }

        if ($count !== 1) {
            return null;
        }

        $found = preg_match('~'.$tag.'\K\\\\?[a-z_\x80-\xff][\w\x80-\xff]*(?:\\\\[a-z_\x80-\xff][\w\x80-\xff]*)*(?=\s|\*/)(?!\s*[|&<\[])~mi', $doc, $match);
        if ($found === false) {
            self::failDocblock();
        }

        return $found === 0 ? null : strtolower($match[0]);
    }

    /**
     * Comments after wiring or dispatch do not introduce a second operation.
     *
     * @param Stmt[] $statements
     *
     * @return list<Stmt>
     */
    private static function executable(array $statements): array
    {
        return array_values(array_filter($statements, static fn (Node $node): bool => $node->getType() !== 'Stmt_Nop'));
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
            $parameters[] = $parameter->variadic || $parameter->byRef ? null : self::variableName($parameter->var);
        }

        $arguments = array_map(self::argument(...), array_values($call->args));

        return ! in_array(null, $parameters, true) && $parameters === $arguments;
    }

    /**
     * Read the sole body statement and require an actual parent constructor call.
     */
    private static function parentCall(Stmt\ClassMethod $method): ?Expr\StaticCall
    {
        $statements = self::executable($method->stmts ?? []);
        $statement = count($statements) === 1 ? $statements[0] : null;
        $call = $statement instanceof Stmt\Expression ? $statement->expr : null;
        if (! $call instanceof Expr\StaticCall || ! $call->class instanceof Name || $call->class->toLowerString() !== 'parent') {
            return null;
        }

        $name = self::literalMember($call->name);

        return $name !== null && strcasecmp($name, '__construct') === 0 ? $call : null;
    }

    /**
     * An abstract method alias adds a separate requirement within the exact importing use group.
     *
     * @return array<string, list<TraitImport>>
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
                $sources = $adaptation->trait instanceof Node ? [$adaptation->trait] : array_values($use->traits);
                $aliases[$name][] = [
                    'method'   => $adaptation->method->toLowerString(),
                    'modifier' => $adaptation->newModifier,
                    'traits'   => array_map(static fn (Name $trait): string => $trait->toLowerString(), $sources),
                ];
            }
        }

        return $aliases;
    }
}
