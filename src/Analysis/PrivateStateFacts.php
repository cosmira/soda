<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use Cosmira\Soda\Analysis\State\PrivateStateReads;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Records private declarations and reads in each lexical class or trait.
 *
 * @phpstan-type PrivateState array{name: string, trait: bool, declarations: array<string, int>, traits: list<string>, reads: array<string, true>, methodReads: array<string, array<string, true>>}
 */
final class PrivateStateFacts
{
    /**
     * Collect private state declarations and references from named class-like declarations.
     *
     * @param list<Node> $nodes
     *
     * @return array<string, PrivateState>
     */
    public static function collect(array $nodes): array
    {
        $types = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, Stmt\ClassLike::class) as $type) {
            if ($type instanceof Stmt\Interface_ || $type->name === null) {
                continue;
            }

            $name = ($type->namespacedName ?? $type->name)->toString();
            $declarations = self::declarations($type);
            $traits = [];
            foreach ($type->getTraitUses() as $use) {
                foreach ($use->traits as $trait) {
                    $traits[] = ClassFactsExtractor::resolvedName($trait)->toString();
                }
            }

            $types[strtolower($name)] = [
                'name'         => $name, 'trait' => $type instanceof Stmt\Trait_,
                'declarations' => $declarations, 'traits' => $traits,
                'reads'        => (new PrivateStateReads)->collect(array_filter($type->stmts, static fn (Node $node): bool => ! $node instanceof Stmt\ClassMethod), $name),
                'methodReads'  => self::methodReads($type, $name),
            ];
        }

        return $types;
    }

    /**
     * Preserve method provenance so overridden trait readers cannot protect unused state.
     *
     * @return array<string, array<string, true>>
     */
    private static function methodReads(Stmt\ClassLike $type, string $owner): array
    {
        $reads = [];
        foreach ($type->getMethods() as $method) {
            $origin = strtolower($owner).'::'.$method->name->toLowerString();
            $reads[$origin] = (new PrivateStateReads)->collect([$method], $owner);
        }

        return $reads;
    }

    /**
     * Collect lexical private fields, promoted fields and constants independently of use sites.
     *
     * @return array<string, int>
     */
    private static function declarations(Stmt\ClassLike $type): array
    {
        $declarations = [];
        foreach ($type->getProperties() as $property) {
            if (! $property->isPrivate()) {
                continue;
            }

            $kind = $property->isStatic() ? 'static property' : 'property';
            foreach ($property->props as $item) {
                $declarations[$kind.':'.$item->name->toString()] = $item->getStartLine();
            }
        }

        $declarations += self::promotedFields($type);
        foreach ($type->getConstants() as $constant) {
            if (! $constant->isPrivate()) {
                continue;
            }

            foreach ($constant->consts as $item) {
                $declarations['constant:'.$item->name->toString()] = $item->getStartLine();
            }
        }

        return $declarations;
    }

    /**
     * Constructor promotion declares private state even when its body is empty.
     *
     * @return array<string, int>
     */
    private static function promotedFields(Stmt\ClassLike $type): array
    {
        $declarations = [];
        foreach ($type->getMethod('__construct')->params ?? [] as $parameter) {
            if ($parameter->isPrivate() && $parameter->var instanceof Expr\Variable && is_string($parameter->var->name)) {
                $declarations['property:'.$parameter->var->name] = $parameter->getStartLine();
            }
        }

        return $declarations;
    }
}
