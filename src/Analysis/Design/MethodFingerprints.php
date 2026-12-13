<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Design;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Index complete implementations while the resolved syntax is available.
 *
 * @internal
 */
final class MethodFingerprints
{
    use DesignSyntax;

    /**
     * Keep declaration locations only, without expanding inherited methods.
     *
     * @param list<Node> $nodes
     *
     * @return list<array{key: string, class: string, method: string, line: int}>
     */
    public function collect(array $nodes): array
    {
        $rows = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, Stmt\ClassMethod::class) as $method) {
            $owner = $method->getAttribute('parent');
            if (! $owner instanceof Stmt\ClassLike || ! isset($owner->namespacedName) || ! $this->isCandidate($method)) {
                continue;
            }

            $variables = ['this' => 'owner'];
            $syntax = $this->syntax([$method->flags, $method->attrGroups, $method->params, $method->returnType, $method->stmts], $variables);
            $rows[] = [
                'key'    => hash('sha256', serialize($syntax)),
                'class'  => $owner->namespacedName->toString(),
                'method' => $method->name->toString(),
                'line'   => $method->getStartLine(),
            ];
        }

        return $rows;
    }

    /**
     * One guard or forwarding loop is too little evidence of shared logic.
     */
    private function isCandidate(Stmt\ClassMethod $method): bool
    {
        if ($method->byRef || str_starts_with($method->name->toString(), '__')) {
            return false;
        }

        $decisions = 0;
        foreach ($this->bodyNodes([...$method->attrGroups, ...$method->params, ...($method->stmts ?? [])]) as $node) {
            if ($this->hasContextDependency($node)) {
                return false;
            }

            if ($node instanceof Node\MatchArm && $this->hasPredicate($node)) {
                $decisions++;
            }

            if (in_array($node->getType(), ['Stmt_If', 'Stmt_ElseIf', 'Stmt_For', 'Stmt_Foreach', 'Stmt_While', 'Stmt_Do', 'Stmt_Catch'], true)) {
                $decisions++;
            }
        }

        return $decisions >= 2;
    }

    /**
     * Literal lookup tables alone do not establish copied decisions.
     */
    private function hasPredicate(Node\MatchArm $arm): bool
    {
        foreach ($arm->conds ?? [] as $condition) {
            if ($condition instanceof Expr\CallLike || $condition instanceof Expr\BinaryOp) {
                return true;
            }
        }

        return false;
    }

    /**
     * Variable renaming is unsafe across scopes and when names are observable.
     */
    private function hasContextDependency(Node $node): bool
    {
        if ($node instanceof Expr\Variable) {
            return ! is_string($node->name) || in_array($node->name, [
                'GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE', '_SESSION', '_REQUEST', '_ENV', 'http_response_header',
            ], true);
        }

        if ($node instanceof Expr\FuncCall) {
            return ! $node->name instanceof Node\Name || in_array(strtolower($node->name->getLast()), ['compact', 'extract', 'get_defined_vars'], true);
        }

        return $node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike || $node instanceof Node\Scalar\MagicConst
            || in_array($node->getType(), ['Stmt_Global', 'Stmt_Static', 'Expr_Eval', 'Expr_Include'], true);
    }
}
