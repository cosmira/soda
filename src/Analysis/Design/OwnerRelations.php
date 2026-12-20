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
    use DesignSyntax;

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
            $this->memberRelations($node, $properties, $relations);
            foreach (ParameterWriteTargets::from($node) as $target) {
                $this->mutationRelations($target, $relations);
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
     */
    private function memberRelations(Node $node, array $properties, array &$relations): void
    {
        if (! $this->isMemberAccess($node)) {
            return;
        }

        $receiver = $node->var instanceof Expr\Variable ? $node->var->name : null;
        $name = $this->memberName($node->name);
        if (! is_string($receiver) || $name === null) {
            $relations['unknown'] = true;

            return;
        }

        if ($receiver !== 'this') {
            $this->recordForeignAccess($relations['foreign'], $receiver, $node, $name);

            return;
        }

        if ($node instanceof Expr\MethodCall) {
            $relations['calls'] += [strtolower($name) => true];

            return;
        }

        $relations['fields'] += [$name => true];
        $relations['unknown'] = $relations['unknown'] || ! array_key_exists($name, $properties);
    }

    /**
     * Repeated accesses on a receiver retain their source order.
     *
     * @param array<string, Accesses> $foreign
     */
    private function recordForeignAccess(array &$foreign, string $receiver, Node $node, string $name): void
    {
        $foreign[$receiver][] = [$node instanceof Expr\MethodCall ? 'method' : 'property', $name];
    }

    /**
     * Follow array bases and destructured values, leaving keys and offsets as reads.
     *
     * @param Relations $relations
     */
    private function mutationRelations(Node $target, array &$relations): void
    {
        if ($target instanceof Expr\ArrayDimFetch) {
            $this->mutationRelations($target->var, $relations);

            return;
        }

        if ($target instanceof Expr\List_) {
            foreach (array_filter($target->items) as $item) {
                $this->mutationRelations($item->value, $relations);
            }

            return;
        }

        if (! $target instanceof Expr\PropertyFetch) {
            return;
        }

        $field = $this->ownField($target);
        if ($field === null) {
            $relations['foreignWrites'] = true;

            return;
        }

        $relations['writes'] += [$field => true];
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
        $nested = $this->isScopeBoundary($node) || $node instanceof Node\Scalar\MagicConst;

        return $unsupported || $nested || $this->hasIndirectSyntax($node)
            || ($node instanceof Expr\ClassConstFetch && ! $this->isNamedClassConstant($node));
    }

    /**
     * A named constant has stable identity independent of the current class.
     *
     * @phpstan-assert-if-true Node\Name $constant->class
     * @phpstan-assert-if-true Node\Identifier $constant->name
     */
    private function isNamedClassConstant(Expr\ClassConstFetch $constant): bool
    {
        return $constant->class instanceof Node\Name
            && $constant->name instanceof Node\Identifier
            && ! $constant->class->isSpecialClassName();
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

        $attributes = $node->getAttributes();
        $direct = $this->isMemberAccess($attributes['parent'] ?? null) && $attributes['parent']->var === $node;
        $global = in_array($node->name, ['GLOBALS', '_SERVER', '_ENV', '_GET', '_POST', '_COOKIE', '_SESSION', '_REQUEST', '_FILES'], true);

        return $global || ($node->name === 'this' && ! $direct);
    }
}
