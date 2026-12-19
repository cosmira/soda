<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\FunctionLike;
use PhpParser\NodeFinder;
use PhpParser\PrettyPrinter\Standard;

/**
 * Reports fallback assignments that repeat the target on both sides.
 */
#[Rule(
    label: 'Repeated null-coalesce targets:',
    advice: 'Assign the fallback with the ??= operator; targets evaluated through calls stay outside the comparison.',
)]
final class PreferNullCoalesceAssignment extends Check
{
    /**
     * Parser links delimit the local binding used by a dimension target.
     */
    private const PARENT = 'parent';

    /**
     * Return the stable rule identifier.
     */
    #[\Override]
    public function id(): string
    {
        return 'prefer_null_coalesce_assignment';
    }

    /**
     * Report `$target = $target ?? fallback` patterns.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        $printer = new Standard;
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, Assign::class) as $assign) {
            if (! $assign->expr instanceof Coalesce) {
                continue;
            }

            if ($assign->var instanceof Expr\Variable && $this->isInput($assign->var)) {
                continue;
            }

            $target = $printer->prettyPrintExpr($assign->var);
            if ($target !== $printer->prettyPrintExpr($assign->expr->left)) {
                continue;
            }

            if (StateWriteSearch::hasStateWriteOrCall($assign->var)) {
                continue;
            }

            if ($assign->var instanceof Expr\ArrayDimFetch && ! $this->isNativeArray($assign)) {
                continue;
            }

            yield new Violation(
                rule: $this->id(),
                file: $file->path,
                value: 1,
                threshold: 0,
                line: $assign->getStartLine(),
                message: sprintf('Assign the fallback with the ??= operator instead of repeating %s on both sides.', $target),
            );
        }
    }

    /**
     * Rebinding an input still overwrites its original value after switching to ??=.
     */
    private function isInput(Expr\Variable $variable): bool
    {
        $node = $variable;
        while (! $node instanceof FunctionLike) {
            $links = $node->getAttributes();
            if (! (($links[self::PARENT] ?? null) instanceof Node)) {
                return false;
            }

            $node = $links[self::PARENT];
        }

        return is_string($variable->name) && $this->input($node, $variable->name) !== null;
    }

    /**
     * Reference inputs can expose writes to the caller.
     *
     * @return array{byRef: bool, type: ?string}|null
     */
    private function input(FunctionLike $scope, string $name): ?array
    {
        $input = CallableIdentity::inputs($scope)[$name] ?? null;

        return $input !== null && ! $input['byRef'] ? $input : null;
    }

    /**
     * A native array container says nothing about the type of a nested element.
     */
    private function isNativeArray(Assign $assignment): bool
    {
        $target = $assignment->var;

        return $target instanceof Expr\ArrayDimFetch && $target->var instanceof Expr\Variable
            && is_string($target->var->name) && $this->hasArrayBinding($assignment, $target->var->name);
    }

    /**
     * Only an incoming native array is established before any statement can expose its binding.
     */
    private function hasArrayBinding(Assign $assignment, string $name): bool
    {
        $owner = $assignment->getAttributes();
        $statement = $owner[self::PARENT] ?? null;
        if (! $statement instanceof Node || $statement->getType() !== 'Stmt_Expression') {
            return false;
        }

        $links = $statement->getAttributes();
        if (! (($links[self::PARENT] ?? null) instanceof FunctionLike)) {
            return false;
        }

        $scope = $links[self::PARENT];
        foreach ($scope->getStmts() ?? [] as $first) {
            if ($first->getType() === 'Stmt_Nop') {
                continue;
            }

            return $first === $statement && ($this->input($scope, $name)['type'] ?? null) === 'array';
        }

        return false;
    }
}
