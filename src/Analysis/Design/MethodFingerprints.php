<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Design;

use Cosmira\Soda\Analysis\Usage\ParameterRead;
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
    use MethodVariants;

    /**
     * Keep declaration locations only, without expanding inherited methods.
     *
     * @param list<Node> $nodes
     *
     * @return list<array{key: string, names: list<string>, size: int, usesOwner: bool, class: string, method: string, line: int}>
     */
    public function collect(array $nodes): array
    {
        $rows = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, Stmt\ClassMethod::class) as $method) {
            $attributes = $method->getAttributes();
            $class = ($attributes['parent'] ?? null) instanceof Stmt\ClassLike ? ($attributes['parent']->namespacedName ?? null) : null;
            if (! $class instanceof Node\Name) {
                continue;
            }

            $fingerprint = $this->fingerprint($method);
            if ($fingerprint === null) {
                continue;
            }

            $rows[] = [
                ...$fingerprint,
                'class'  => $class->toString(),
                'method' => $method->name->toString(),
                'line'   => $method->getStartLine(),
            ];
        }

        return $rows;
    }

    /**
     * Keep operators and predicate calls in the key even at the lowest similarity.
     * Only the selected leaves can differ between methods in one bucket.
     *
     * @return array{key: string, names: list<string>, size: int, usesOwner: bool}|null
     */
    private function fingerprint(Stmt\ClassMethod $method): ?array
    {
        if ($method->byRef || str_starts_with($method->name->toString(), '__')) {
            return null;
        }

        $executable = static fn (Node $node): bool => $node->getType() !== 'Stmt_Nop';
        $body = array_filter($method->stmts ?? [], $executable);
        $parts = [...$method->attrGroups, ...$method->params, ...$body, ...($method->returnType instanceof Node ? [$method->returnType] : [])];

        $nodes = (new NodeFinder)->find($parts, $executable);
        $decisions = 0;
        foreach ($nodes as $node) {
            if ($this->hasContextDependency($node)) {
                return null;
            }

            if ($this->isDecision($node)) {
                $decisions++;
            }
        }

        $minimum = count($body) >= 3 ? 1 : 2;
        if ($decisions < $minimum) {
            return null;
        }

        $names = $this->adaptableNames($nodes);
        [$slots, $size] = $this->signatureSlots($nodes, $names);
        $variables = ['this' => 'owner'];
        $syntax = $this->syntax([$method->flags, $method->attrGroups, $method->params, $method->returnType, $body], $variables, $slots);

        return [
            'key'       => hash('sha256', serialize($syntax)),
            'names'     => array_values($names),
            'size'      => $size,
            'usesOwner' => array_filter($nodes, $this->isOwnerReference(...)) !== [],
        ];
    }

    /**
     * Count a nullable model as two nodes in either spelling so the score is symmetric.
     *
     * @param Node[]             $nodes
     * @param array<int, string> $names
     *
     * @return array{array<int, string>, int}
     */
    private function signatureSlots(array $nodes, array $names): array
    {
        $slots = [];
        $size = count($nodes);
        foreach ($nodes as $node) {
            $id = spl_object_id($node);
            if (! array_key_exists($id, $names)) {
                continue;
            }

            $kind = $node instanceof Node\Name ? 'Name_FullyQualified' : $node->getType();
            if ($kind === 'UnionType') {
                $size--;
                $kind = 'NullableType';
            }

            $attributes = $node->getAttributes();
            if ($kind === 'Scalar_String' && ($attributes['parent'] ?? null) instanceof Node
                && in_array($attributes['parent']->getType(), ['Expr_PropertyFetch', 'Expr_NullsafePropertyFetch'], true)) {
                $kind = 'Identifier';
            }

            $slots[$id] = $kind;
        }

        return [$slots, $size];
    }

    /**
     * Both instance access and class-relative names depend on the declaring context.
     */
    private function isOwnerReference(Node $node): bool
    {
        return ($node instanceof Expr\Variable && $node->name === 'this')
            || ($node instanceof Node\Name && $node->isSpecialClassName());
    }

    /**
     * Treat each explicit control decision independently of nesting depth.
     */
    private function isDecision(Node $node): bool
    {
        if ($node instanceof Node\MatchArm) {
            return $this->hasPredicate($node);
        }

        return in_array($node->getType(), ['Stmt_If', 'Stmt_ElseIf', 'Stmt_For', 'Stmt_Foreach', 'Stmt_While', 'Stmt_Do', 'Stmt_Catch'], true);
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
        if ($node instanceof Expr\Closure) {
            return $node->params !== [] || $node->uses === [];
        }

        if ($node instanceof Expr\Variable) {
            return ! is_string($node->name) || in_array($node->name, [
                'GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE', '_SESSION', '_REQUEST', '_ENV', 'http_response_header',
            ], true);
        }

        if ($node instanceof Expr\FuncCall) {
            return $this->doesExposeLocalNames($node);
        }

        return $this->isScopeBoundary($node) || $node instanceof Node\Scalar\MagicConst
            || in_array($node->getType(), ['Stmt_Global', 'Stmt_Static', 'Expr_Eval', 'Expr_Include'], true);
    }

    /**
     * Creating a callable cannot inspect or overwrite local variables.
     */
    private function doesExposeLocalNames(Expr\FuncCall $call): bool
    {
        $name = ParameterRead::functionName($call);

        return $name !== null && (! $name instanceof Node\Name || in_array($name->toLowerString(), ['compact', 'extract', 'get_defined_vars'], true));
    }
}
