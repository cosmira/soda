<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\Usage\LocalVariableScope;
use Cosmira\Soda\Analysis\Usage\VariableMutation;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\NodeFinder;

/**
 * Detects useless variables — direct copies of another variable ($a = $b)
 * that can be inlined without retaining an independently observed original value.
 * Handles stable aliases and a single source transformation conservatively.
 *
 * Analysis scope: function / method bodies only (not top-level code).
 */
final readonly class UselessVariableAnalyzer
{
    use LocalVariableScope;

    /**
     * Locates assignments and their usages across the syntax tree.
     */
    private NodeFinder $finder;

    /**
     * Prepare the node finder used for every subsequent analysis.
     */
    public function __construct()
    {
        $this->finder = new NodeFinder;
    }

    /**
     * Find unnecessary variable aliases within concrete functions and methods.
     *
     * @param Node[] $nodes Top-level AST nodes from a parsed file.
     *
     * @return list<array{line: int, variable: string, source: string}>
     */
    public function analyze(array $nodes): array
    {
        $violations = [];

        foreach ($this->collectScopes($nodes) as $scope) {
            array_push($violations, ...$this->analyseScope($scope));
        }

        return $violations;
    }

    /**
     * Select functions and methods with bodies for independent alias analysis.
     *
     * @param Node[] $nodes
     *
     * @return list<FunctionLike>
     */
    private function collectScopes(array $nodes): array
    {
        return array_values(array_filter(
            $this->finder->findInstanceOf($nodes, FunctionLike::class),
            static fn (FunctionLike $node): bool => in_array($node->getType(), ['Stmt_Function', 'Stmt_ClassMethod'], true) && $node->getStmts() !== null,
        ));
    }

    /**
     * Inspect alias assignments against subsequent uses and mutations in one callable.
     *
     * @return list<array{line: int, variable: string, source: string}>
     */
    private function analyseScope(FunctionLike $scope): array
    {
        $stmts = array_values($scope->getStmts() ?? []);
        $violations = [];

        foreach ($stmts as $i => $stmt) {
            $assignment = UselessVariableAliasAssignment::fromNode($stmt);
            if (! $assignment instanceof UselessVariableAliasAssignment) {
                continue;
            }

            if (in_array($assignment->variable, self::SUPERGLOBALS, true) || in_array($assignment->source, self::SUPERGLOBALS, true)) {
                continue;
            }

            $after = self::localNodes(array_slice($stmts, $i + 1));
            $before = self::localNodes(array_slice($stmts, 0, $i));
            if ($this->isRemovable($scope, $assignment, $before, $after)) {
                $violations[] = $assignment->toViolationRow();
            }
        }

        return $violations;
    }

    /**
     * A reference can change the source after the copy or expose the assignment itself.
     *
     * @param list<Node> $before
     * @param list<Node> $after
     */
    private function isRemovable(FunctionLike $scope, UselessVariableAliasAssignment $alias, array $before, array $after): bool
    {
        if ($scope->returnsByRef() || $this->isMutated($alias->source, $after) || $this->isEscaped($alias->variable, $after)) {
            return false;
        }

        if (self::hasReference([...$scope->getParams(), ...$before, ...$after], [$alias->variable, $alias->source])
            || array_filter($before, fn (Node $node): bool => $this->isSharedBinding($node, $alias->variable)) !== []) {
            return false;
        }

        return ($this->isUsed($alias->variable, $after) && ! $this->isMutated($alias->variable, $after))
            || (! $this->isEscaped($alias->source, $after) && $this->canInline($alias, $before, $after));
    }

    /**
     * A write to an existing reference also updates its owner.
     */
    private function isSharedBinding(Node $node, string $variable): bool
    {
        $binding = match (true) {
            $node instanceof Node\Stmt\Foreach_                                                => $node->byRef ? $node->valueVar : null,
            $node instanceof Node\ArrayItem                                                    => $node->byRef ? $node->value : null,
            in_array($node->getType(), ['Expr_AssignRef', 'Stmt_Global', 'Stmt_Static'], true) => $node,
            default                                                                            => null,
        };

        return self::canImportReferences($node) || ($binding instanceof Node && $this->isUsed($variable, self::localNodes([$binding])));
    }

    /**
     * Find references to a variable without crossing nested callable boundaries.
     *
     * @param Node[] $nodes
     */
    private function isUsed(string $var, array $nodes): bool
    {
        return array_filter(
            $nodes,
            static fn (Node $n): bool => $n instanceof Variable && $n->name === $var,
        ) !== [];
    }

    /**
     * Find writes that may change a variable within the current callable scope.
     *
     * @param Node[] $nodes
     */
    private function isMutated(string $var, array $nodes): bool
    {
        return array_filter($nodes, static fn (Node $n): bool => VariableMutation::isMutationOf($n, $var)) !== [];
    }

    /**
     * Check whether reference passing, closure capture, or object writes invalidate alias removal.
     *
     * @param Node[] $after
     */
    private function isEscaped(string $var, array $after): bool
    {
        return $this->isPassedByRef($var, $after)
            || $this->isInClosure($var, $after)
            || $this->isObjectMutated($var, $after)
            || $this->isScopeObserved($after);
    }

    /**
     * Included code and symbol-table operations can consume locals without variable nodes.
     *
     * @param Node[] $nodes
     */
    private function isScopeObserved(array $nodes): bool
    {
        return array_filter($nodes, static fn (Node $node): bool => in_array($node->getType(), ['Expr_Include', 'Expr_Eval'], true)
            || ($node instanceof Variable && ! is_string($node->name))
            || ($node instanceof Expr\FuncCall && CallableIdentity::isInvocation($node) && $node->name instanceof Node\Name
                && in_array($node->name->toLowerString(), ['compact', 'get_defined_vars', 'extract'], true))) !== [];
    }

    /**
     * Detect explicit reference arguments that may mutate the aliased variable.
     *
     * @param Node[] $nodes
     */
    private function isPassedByRef(string $var, array $nodes): bool
    {
        return array_filter($nodes, static fn (Node $node): bool => $node instanceof Arg
            && $node->byRef
            && $node->value instanceof Variable
            && $node->value->name === $var) !== [];
    }

    /**
     * Detect a variable referenced or captured by nested closures.
     *
     * @param Node[] $nodes
     */
    private function isInClosure(string $var, array $nodes): bool
    {
        return array_filter($nodes, static fn (Node $node): bool => self::capturedVariable($node)?->name === $var) !== [];
    }

    /**
     * Detect writes to properties of the object held in a variable.
     *
     * @param Node[] $nodes
     */
    private function isObjectMutated(string $var, array $nodes): bool
    {
        return array_filter($nodes, static fn (Node $node): bool => $node instanceof Assign
            && $node->var instanceof PropertyFetch
            && $node->var->var instanceof Variable
            && $node->var->var->name === $var) !== [];
    }

    /**
     * Removing the copy must not discard a separately observed original value.
     *
     * @param list<Node> $before
     * @param list<Node> $after
     */
    private function canInline(UselessVariableAliasAssignment $alias, array $before, array $after): bool
    {
        if ($this->isUsed($alias->variable, $before) || $this->hasObservableBindings($alias, [...$before, ...$after])) {
            return false;
        }

        $mutations = array_filter($after, static fn (Node $node): bool => VariableMutation::isMutationOf($node, $alias->variable));
        if (count($mutations) !== 1) {
            return false;
        }

        $assignment = reset($mutations);
        if (! $assignment instanceof Assign || ! $assignment->var instanceof Variable) {
            return false;
        }

        $sourceReads = array_filter(self::localNodes([$assignment->expr]), static fn (Node $node): bool => $node instanceof Variable && $node->name === $alias->source);
        $allSourceReads = array_filter($after, static fn (Node $node): bool => $node instanceof Variable && $node->name === $alias->source);

        return $sourceReads !== [] && array_values($sourceReads) === array_values($allSourceReads) && ! $this->hasRepeatedExecution($after);
    }

    /**
     * Reject loops because each iteration must keep reading the original source.
     *
     * @param list<Node> $nodes
     */
    private function hasRepeatedExecution(array $nodes): bool
    {
        return array_filter($nodes, static fn (Node $node): bool => in_array($node->getType(), [
            'Stmt_For', 'Stmt_Foreach', 'Stmt_While', 'Stmt_Do', 'Stmt_Goto', 'Stmt_Label',
        ], true)) !== [];
    }

    /**
     * References, shared state and lexical snapshots can expose the original value.
     *
     * @param list<Node> $nodes
     */
    private function hasObservableBindings(UselessVariableAliasAssignment $alias, array $nodes): bool
    {
        $names = [$alias->variable, $alias->source];

        return $alias->source === 'this' || array_filter($nodes, static fn (Node $node): bool => self::isObservableBinding($node, $names)) !== [];
    }

    /**
     * Keep the check conservative where local variable identity is observable.
     *
     * @param list<string> $names
     */
    private static function isObservableBinding(Node $node, array $names): bool
    {
        $type = $node->getType();
        if (in_array($type, ['Expr_AssignRef', 'Stmt_Global', 'Stmt_Static', 'Expr_Eval'], true)) {
            return true;
        }

        if ($node instanceof Variable && ! is_string($node->name)) {
            return true;
        }

        $capture = self::capturedVariable($node);
        if ($capture instanceof Variable) {
            return in_array($capture->name, $names, true);
        }

        return self::isSymbolTableCall($node) || ($node instanceof Arg && $node->byRef)
            || ($node instanceof Node\Stmt\Foreach_ && $node->byRef);
    }

    /**
     * Calls that access locals by name prevent safe replacement of the source variable.
     */
    private static function isSymbolTableCall(Node $node): bool
    {
        return $node instanceof Expr\FuncCall && CallableIdentity::isInvocation($node) && (! $node->name instanceof Node\Name
            || in_array(strtolower($node->name->toString()), ['compact', 'get_defined_vars', 'extract'], true));
    }
}
