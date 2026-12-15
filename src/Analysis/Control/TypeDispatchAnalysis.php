<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Control;

use Cosmira\Soda\Analysis\Usage\ParameterWriteTargets;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Extracts the tested type/discriminator families of one lexical method.
 *
 * @phpstan-type Groups array<string, array<string, true>>
 * @phpstan-type Decision array{types: list<string>, selector: ?string}
 */
final class TypeDispatchAnalysis
{
    /**
     * Scalar alternatives need the selector's identity as well as their literal values.
     */
    private const SCALAR = 'scalar:';

    /**
     * Direct receiver aliases scoped to the method currently being scanned.
     *
     * @var array<string, string>
     */
    private array $aliases = [];

    /**
     * Keep separate receivers separate; collect each family once per method.
     *
     * @return list<Decision>
     */
    public function decisions(Stmt\ClassMethod $method): array
    {
        $this->aliases = [];
        $groups = [];
        foreach ($method->stmts ?? [] as $statement) {
            $this->visit($statement, $groups);
        }

        return $this->families($groups);
    }

    /**
     * Read assignment inputs before replacing their bindings. A loop binds its
     * targets after evaluating the iterable and before executing the body.
     *
     * @param Groups $groups
     */
    private function visit(Node $node, array &$groups): void
    {
        if ($node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
            return;
        }

        $this->record($node, $groups);
        foreach ($node->getSubNodeNames() as $field) {
            if ($field === 'stmts') {
                $this->bind($node);
            }

            $child = get_object_vars($node)[$field];
            foreach (is_array($child) ? $child : [$child] as $part) {
                if ($part instanceof Node) {
                    $this->visit($part, $groups);
                }
            }
        }

        if (! property_exists($node, 'stmts')) {
            $this->bind($node);
        }
    }

    /**
     * Only a direct copy preserves identity. Each other write starts a local binding.
     */
    private function bind(Node $node): void
    {
        if ($node instanceof Expr\Assign && $node->var instanceof Expr\Variable && is_string($node->var->name)) {
            $this->aliases[$node->var->name] = $this->receiver($node->expr) ?? '$'.$node->var->name.'@'.spl_object_id($node);

            return;
        }

        foreach (ParameterWriteTargets::from($node) as $target) {
            foreach (array_keys(ParameterWriteTargets::bindings($target)) as $name) {
                $this->aliases[$name] = '$'.$name.'@'.spl_object_id($node);
            }
        }
    }

    /**
     * Group comparisons and explicit dispatches by the current receiver.
     *
     * @param Groups $groups
     */
    private function record(Node $node, array &$groups): void
    {
        $isComparison = in_array($node->getType(), ['Expr_BinaryOp_Identical', 'Expr_BinaryOp_Equal'], true);
        if ($node instanceof Expr\BinaryOp && $isComparison) {
            $this->comparison($node, $groups);
        }

        if ($node instanceof Expr\Instanceof_) {
            $receiver = $this->receiver($node->expr);
            $this->add($groups, $receiver, DispatchedTypeValues::instanceClass($node));
        }

        if ($node instanceof Expr\Match_ || $node instanceof Stmt\Switch_) {
            $this->dispatch($node, $groups);
        }
    }

    /**
     * Dynamic receivers and calls do not establish a stable tested value.
     */
    private function receiver(Expr $expression): ?string
    {
        if ($expression instanceof Expr\Variable && is_string($expression->name)) {
            return $this->aliases[$expression->name] ?? '$'.$expression->name;
        }

        if ($expression instanceof Expr\PropertyFetch && ! $expression->name instanceof Expr) {
            $owner = $this->receiver($expression->var);

            return $owner === null ? null : $owner.'->'.$expression->name->toString();
        }

        return null;
    }

    /**
     * Equality-based discriminator branches contribute the same values as switch or match arms.
     *
     * @param Groups $groups
     */
    private function comparison(Expr\BinaryOp $comparison, array &$groups): void
    {
        foreach ([[$comparison->left, $comparison->right], [$comparison->right, $comparison->left]] as [$subject, $value]) {
            $receiver = $this->receiver($subject);
            $this->add($groups, $receiver, DispatchedTypeValues::discriminator($value));
        }
    }

    /**
     * Record each receiver/value pair once, independent of the spelling of its dispatch syntax.
     *
     * @param Groups $groups
     */
    private function add(array &$groups, ?string $receiver, ?string $value): void
    {
        if ($receiver === null || $value === null) {
            return;
        }

        $key = (str_starts_with($value, 'value:') ? self::SCALAR : 'type:').$receiver;
        $values = $groups[$key] ?? [];
        $values[$value] = true;
        $groups[$key] = $values;
    }

    /**
     * Normalize switch and match arms into class or scalar discriminator families.
     *
     * @param Groups $groups
     */
    private function dispatch(Expr\Match_|Stmt\Switch_ $node, array &$groups): void
    {
        [$selector, $arms] = (new LiteralDispatch)->of($node);
        $subject = DispatchedTypeValues::subject($selector);
        $receiver = $this->receiver($subject ?? $selector);
        foreach ($arms as [$condition]) {
            $value = DispatchedTypeValues::className($condition);
            if ($value === null && ! $subject instanceof Expr) {
                $value = DispatchedTypeValues::discriminator($condition);
            }

            $this->add($groups, $receiver, $value);
        }
    }

    /**
     * A single tested alternative is not a repeated type family.
     *
     * @param Groups $groups
     *
     * @return list<Decision>
     */
    private function families(array $groups): array
    {
        $sets = [];
        foreach ($groups as $receiver => $types) {
            $scalar = str_starts_with($receiver, self::SCALAR);
            // A call-derived alias is local to this method, even when another input has the same name.
            if ($scalar && str_contains($receiver, '@')) {
                continue;
            }

            if (count($types) >= 2) {
                $names = array_keys($types);
                sort($names);
                $sets[] = ['types' => $names, 'selector' => $scalar ? substr($receiver, strlen(self::SCALAR)) : null];
            }
        }

        return $sets;
    }
}
