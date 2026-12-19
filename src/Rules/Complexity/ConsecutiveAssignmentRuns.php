<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\Complexity\StatementLists;
use Cosmira\Soda\Analysis\Usage\AssignmentSyntax;
use Cosmira\Soda\Analysis\Usage\LocalVariableScope;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Measures consecutive initial assignments in the direct body of one callable.
 *
 * @internal
 */
final class ConsecutiveAssignmentRuns
{
    use LocalVariableScope;

    /**
     * Collect maximal runs without counting input bindings or previously encountered locals.
     *
     * @return list<non-empty-list<array{name: string, line: int}>>
     */
    public function collect(Node\FunctionLike $callable): array
    {
        $body = $callable instanceof Node\PropertyHook ? $callable->body : $callable->getStmts();
        if (! is_array($body) || $body === []) {
            return [];
        }

        $seen = array_fill_keys(array_keys(CallableIdentity::inputs($callable)), true);
        if ($callable instanceof Expr\Closure) {
            $seen += $this->localNames($callable);
        }

        $runs = [];
        $run = [];
        foreach (StatementLists::executable($body) as $statement) {
            $binding = $this->initialBinding($statement, $seen);
            if ($binding !== null) {
                $run[] = $binding;
            }

            if ($binding === null && $run !== []) {
                $runs[] = $run;
                $run = [];
            }

            $seen += $this->localNames($statement);
        }

        if ($run !== []) {
            $runs[] = $run;
        }

        return $runs;
    }

    /**
     * Nested functions contribute captured names, never their own local bindings.
     *
     * @return array<string, true>
     */
    private function localNames(Node $scope): array
    {
        $names = [];
        foreach (self::localNodes([$scope]) as $node) {
            $variable = self::capturedVariable($node) ?? $node;
            if ($variable instanceof Expr\Variable && is_string($variable->name)) {
                $names[$variable->name] = true;
            }
        }

        return $names;
    }

    /**
     * Accept only a simple first local binding whose value is not another assignment.
     *
     * @param array<string, true> $seen Previously encountered variable names.
     *
     * @return array{name: string, line: int}|null
     */
    private function initialBinding(Node $node, array $seen): ?array
    {
        $assignment = $node instanceof Stmt\Expression ? $node->expr : null;
        if (! $assignment instanceof Expr\Assign || ! $assignment->var instanceof Expr\Variable) {
            return null;
        }

        $name = $assignment->var->name;
        if (! is_string($name) || array_key_exists($name, $seen) || AssignmentSyntax::isAssignment($assignment->expr)) {
            return null;
        }

        return ['name' => $name, 'line' => $assignment->getStartLine()];
    }
}
