<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Design;

use Cosmira\Soda\Analysis\Usage\ParameterWriteTargets;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Records direct owner reads, writes, and local calls.
 *
 * @phpstan-import-type Accesses from OwnerStateEvidence
 *
 * @phpstan-type Relations array{
 *     fields: array<string, true>, calls: array<string, true>, writes: array<string, true>,
 *     foreign: array<string, Accesses>, unknown: bool, meaningful: bool, foreignWrites: bool
 * }
 *
 * @internal
 */
trait OwnerRelations
{
    /**
     * Accumulate fields, local calls, and writes while preserving unresolved syntax.
     *
     * @param list<Stmt>          $statements
     * @param array<string, bool> $properties
     *
     * @return array{
     *     fields: list<string>, calls: list<string>, writes: list<string>,
     *     foreign: array<string, Accesses>, unknown: bool, meaningful: bool, foreignWrites: bool
     * }
     */
    private function methodRelations(array $statements, array $properties): array
    {
        $relations = ['fields' => [], 'calls' => [], 'writes' => [], 'foreign' => [], 'unknown' => false, 'meaningful' => false, 'foreignWrites' => false];
        foreach ($this->bodyNodes($statements) as $node) {
            $relations = $this->memberRelations($node, $properties, $relations);
            foreach (ParameterWriteTargets::from($node) as $target) {
                $relations = $this->mutationRelations($target, $relations);
            }

            $relations['unknown'] = $relations['unknown'] || $this->isUncertain($node);
            $meaningful = in_array($node->getType(), ['Stmt_If', 'Expr_BooleanNot', 'Expr_Match'], true) || $node instanceof Expr\BinaryOp;
            $relations['meaningful'] = $relations['meaningful'] || $meaningful;
        }

        return [
            ...$relations,
            'fields' => array_keys($relations['fields']),
            'calls'  => array_keys($relations['calls']),
            'writes' => array_keys($relations['writes']),
        ];
    }

    /**
     * Separate direct owner relationships from foreign member accesses.
     *
     * @param array<string, bool> $properties
     * @param Relations           $relations
     *
     * @return Relations
     */
    private function memberRelations(Node $node, array $properties, array $relations): array
    {
        if (! $node instanceof Expr\PropertyFetch && ! $node instanceof Expr\MethodCall) {
            return $relations;
        }

        $receiver = $node->var instanceof Expr\Variable ? $node->var->name : null;
        if (! is_string($receiver) || ! $node->name instanceof Node\Identifier) {
            $relations['unknown'] = true;

            return $relations;
        }

        $name = $node->name->toString();
        if ($receiver !== 'this') {
            $foreign = $relations['foreign'];
            $accesses = $foreign[$receiver] ?? [];
            $accesses[] = [$node instanceof Expr\MethodCall ? 'method' : 'property', $name];
            $foreign[$receiver] = $accesses;
            $relations['foreign'] = $foreign;

            return $relations;
        }

        if ($node instanceof Expr\MethodCall) {
            $relations['calls'] += [strtolower($name) => true];

            return $relations;
        }

        $relations['fields'] += [$name => true];
        $relations['unknown'] = $relations['unknown'] || ! array_key_exists($name, $properties);

        return $relations;
    }

    /**
     * Follow array bases and destructured values, leaving keys and offsets as reads.
     *
     * @param Relations $relations
     *
     * @return Relations
     */
    private function mutationRelations(Node $target, array $relations): array
    {
        if ($target instanceof Expr\ArrayDimFetch) {
            return $this->mutationRelations($target->var, $relations);
        }

        if ($target instanceof Expr\List_) {
            $result = $relations;
            foreach (array_filter($target->items) as $item) {
                $result = $this->mutationRelations($item->value, $result);
            }

            return $result;
        }

        if (! $target instanceof Expr\PropertyFetch) {
            return $relations;
        }

        $field = $this->ownField($target);
        if ($field === null) {
            $relations['foreignWrites'] = true;

            return $relations;
        }

        $relations['writes'] += [$field => true];

        return $relations;
    }

    /**
     * Reject effects whose owner relationships or lexical bindings cannot be proved here.
     */
    private function isUncertain(Node $node): bool
    {
        $unsupported = in_array($node->getType(), [
            'Expr_FuncCall', 'Expr_StaticCall', 'Expr_New',
            'Expr_NullsafeMethodCall', 'Expr_NullsafePropertyFetch', 'Expr_AssignRef',
            'Expr_Yield', 'Expr_YieldFrom', 'Expr_Clone', 'Stmt_Unset', 'Stmt_Global', 'Stmt_Static',
        ], true);
        $nested = $node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike || $node instanceof Node\Scalar\MagicConst;

        return $unsupported || $nested || $this->hasIndirectSyntax($node) || $this->hasUnknownConstantBinding($node);
    }

    /**
     * Named constants preserve their resolved identity; relative and dynamic bindings stay unknown.
     */
    private function hasUnknownConstantBinding(Node $node): bool
    {
        return $node instanceof Expr\ClassConstFetch && (
            ! $node->class instanceof Node\Name
            || ! $node->name instanceof Node\Identifier
            || $node->class->isSpecialClassName()
        );
    }

    /**
     * Detect dynamic variables, references, unpacking, and escaping this.
     */
    private function hasIndirectSyntax(Node $node): bool
    {
        if ($node instanceof Node\Arg) {
            return $node->byRef || $node->unpack;
        }

        if (! $node instanceof Expr\Variable) {
            return false;
        }

        if (! is_string($node->name)) {
            return true;
        }

        $parent = $node->getAttribute('parent');
        $direct = $parent instanceof Expr\PropertyFetch || $parent instanceof Expr\MethodCall;
        $global = in_array($node->name, ['GLOBALS', '_SERVER', '_ENV', '_GET', '_POST', '_COOKIE', '_SESSION', '_REQUEST', '_FILES'], true);

        return $global || ($node->name === 'this' && ! $direct);
    }
}
