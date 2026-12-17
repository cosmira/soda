<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Usage;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\ClassFactsExtractor;
use Cosmira\Soda\Analysis\Composition\BehaviorComposition;
use Cosmira\Soda\Analysis\Composition\TraitUseFacts;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Compact declarations belong to the usage rule and never retain AST or source text.
 *
 * @phpstan-import-type TraitGroup from BehaviorComposition
 * @phpstan-import-type MethodCall from UnusedMethodCalls
 *
 * @phpstan-type Method array{name: string, line: int, visibility: string, abstract: bool, candidate: bool, calls: list<MethodCall>}
 * @phpstan-type Declaration array{name: string, kind: 'class'|'trait', abstract: bool, parent: string|null, interfaces: list<string>, methods: array<string, Method>, uses: list<TraitGroup>}
 */
final class UnusedMethodDeclarations
{
    use TraitUseFacts {
        visibility as public;
    }

    /**
     * Names have already been resolved by the shared AST collection stage.
     *
     * @param list<Node> $nodes
     *
     * @return list<Declaration>
     */
    public static function collect(array $nodes): array
    {
        $types = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, Stmt\ClassLike::class) as $type) {
            $types[] = [
                'name'       => CallableIdentity::type($type),
                'kind'       => $type instanceof Stmt\Trait_ ? 'trait' : 'class',
                'abstract'   => $type instanceof Stmt\Interface_ || ($type instanceof Stmt\Class_ && $type->isAbstract()),
                'parent'     => $type instanceof Stmt\Class_ ? ClassFactsExtractor::namedType($type->extends) : null,
                'interfaces' => self::interfaces($type),
                'methods'    => self::methods($type),
                'uses'       => self::traitUses($type),
            ];
        }

        return $types;
    }

    /**
     * Interfaces also expose their parents for inherited contract checks.
     *
     * @return list<string>
     */
    private static function interfaces(Stmt\ClassLike $type): array
    {
        $names = match (true) {
            $type instanceof Stmt\Interface_                          => $type->extends,
            $type instanceof Stmt\Class_, $type instanceof Stmt\Enum_ => $type->implements,
            default                                                   => [],
        };

        return array_map(static fn (Node\Name $name): string => ClassFactsExtractor::resolvedName($name)->toLowerString(), array_values($names));
    }

    /**
     * Preserve existing candidate categories; project contracts are resolved after collection.
     *
     * @return array<string, Method>
     */
    private static function methods(Stmt\ClassLike $type): array
    {
        $methods = [];
        foreach ($type->getMethods() as $method) {
            $eligibleType = $type instanceof Stmt\Class_ || $type instanceof Stmt\Trait_;
            $methods[strtolower($method->name->toString())] = [
                'name'       => $method->name->toString(), 'line' => $method->getStartLine(),
                'visibility' => self::visibility($method->flags),
                'abstract'   => $method->isAbstract(),
                'candidate'  => $eligibleType && self::isCandidate($method, $type),
                'calls'      => UnusedMethodCalls::collect($method->stmts ?? [], ! $method->isStatic(), UnusedMethodCalls::parameters($method->params)),
            ];
        }

        return $methods + self::hooks($type);
    }

    /**
     * Property hooks own calls in the consuming class but cannot be unused methods.
     *
     * @return array<string, Method>
     */
    private static function hooks(Stmt\ClassLike $type): array
    {
        $hooks = [];
        $members = [...$type->getProperties(), ...($type->getMethod('__construct')->params ?? [])];
        foreach ($members as $member) {
            foreach ($member->hooks ?? [] as $hook) {
                $name = CallableIdentity::type($type).'::'.CallableIdentity::name($hook);
                $bindings = $hook->name->toLowerString() === 'set' && $hook->params === []
                    ? ['value' => ClassFactsExtractor::namedType($member->type)]
                    : [];
                $hooks[$name] = [
                    'name'       => $name, 'line' => $hook->getStartLine(),
                    'visibility' => self::visibility($member->flags),
                    'abstract'   => $hook->body === null,
                    'candidate'  => false,
                    'calls'      => UnusedMethodCalls::collect([$hook], true, $bindings),
                ];
            }
        }

        return $hooks;
    }

    /**
     * Preserve private/protected categories, magic exclusions, and abstract lifecycle hooks.
     */
    private static function isCandidate(Stmt\ClassMethod $method, Stmt\Class_|Stmt\Trait_ $type): bool
    {
        $excluded = $method->isAbstract() || $method->isPublic() || self::isMagic($method);
        if ($excluded) {
            return false;
        }

        if ($method->isPrivate()) {
            return true;
        }

        if (! $type instanceof Stmt\Class_) {
            return false;
        }

        $abstractHook = $method->isFinal() && $type->isAbstract();

        return ! $abstractHook && ! self::hasOverride($method);
    }

    /**
     * Only PHP's existing magic names are excluded, compared without case sensitivity.
     */
    private static function isMagic(Stmt\ClassMethod $method): bool
    {
        return in_array($method->name->toLowerString(), [
            '__construct', '__destruct', '__call', '__callstatic', '__get', '__set', '__isset', '__unset',
            '__sleep', '__wakeup', '__serialize', '__unserialize', '__tostring', '__invoke', '__set_state', '__clone', '__debuginfo',
        ], true);
    }

    /**
     * Explicit override metadata preserves the existing external-contract exclusion.
     */
    private static function hasOverride(Stmt\ClassMethod $method): bool
    {
        foreach ($method->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if (ClassFactsExtractor::resolvedName($attribute->name)->toLowerString() === 'override') {
                    return true;
                }
            }
        }

        return false;
    }
}
