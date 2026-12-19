<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use PhpParser\Node;
use PhpParser\Node\Stmt\Block;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\TryCatch;
use PhpParser\NodeFinder;

/** Collects flow facts with one shared stack of named and anonymous callables. */
final class CallableMetricsVisitor extends FactVisitor
{
    /**
     * Node kinds whose entry and exit change callable nesting depth.
     */
    private const CONTROL_STRUCTURE_NODE_KINDS = [
        'Stmt_If'    => true, 'Stmt_For' => true, 'Stmt_Foreach' => true,
        'Stmt_While' => true, 'Stmt_Do' => true, 'Stmt_Switch' => true, 'Stmt_TryCatch' => true,
    ];

    use CallableScopes;

    /**
     * Return statement counts indexed by callable name.
     *
     * @var array<string, int>
     */
    private array $returns = [];

    /**
     * Try block counts indexed by callable name.
     *
     * @var array<string, int>
     */
    private array $tryCatch = [];

    /**
     * Empty catch locations retained for diagnostics.
     *
     * @var list<array{line: int, method: string|null, class: string|null}>
     */
    private array $empty = [];

    /**
     * Compose the nesting tracker and the per-callable condition recorder.
     *
     * @param NestingTracker    $tracker  Tracks the active callable scopes while traversing the syntax tree.
     * @param ConditionRecorder $recorder Records measurements for each completed callable scope.
     */
    public function __construct(
        private readonly NestingTracker $tracker = new NestingTracker(),
        private readonly ConditionRecorder $recorder = new ConditionRecorder(),
    ) {}

    /**
     * Collect facts before traversing the children of this syntax node.
     */
    #[\Override]
    protected function doEnterNode(Node $node): void
    {
        if ($this->isCallableBoundary($node)) {
            $this->openCallable($node);

            return;
        }

        if (array_key_exists($node->getType(), self::CONTROL_STRUCTURE_NODE_KINDS)) {
            $this->tracker->pushControl($node->getStartLine());
        }

        $this->recordStatements($node);
        $this->recordEmptyCatch($node);
    }

    /**
     * Suspend the outer callable and initialize facts for the new lexical scope.
     */
    private function openCallable(Node $node): void
    {
        $name = $this->resolveMethodName($node);
        if ($name === null) {
            $this->enterClosure();
            $this->tracker->enterClosure();

            return;
        }

        $name = CallableIdentity::metricKey($node, $name, $this->returns);
        $this->methodScopes[] = $name;
        $this->tracker->startMethod($name, $node->getStartLine());
        $this->returns[$name] = 0;
        $this->tryCatch[$name] = 0;
        $this->recorder->openMethod($name);
    }

    /**
     * Attribute condition, return and try/catch counts only to the current named callable.
     */
    private function recordStatements(Node $node): void
    {
        $name = $this->currentMethod();
        if ($name === null) {
            return;
        }

        $this->recorder->record($node, $name);
        if ($node instanceof Return_) {
            $this->returns[$name]++;
        }

        if ($node instanceof TryCatch) {
            $this->tryCatch[$name]++;
        }
    }

    /**
     * Record an empty catch with its named owner, or null for an anonymous or file scope.
     */
    private function recordEmptyCatch(Node $node): void
    {
        if (! $node instanceof Catch_) {
            return;
        }

        $content = (new NodeFinder)->findFirst(
            $node->stmts,
            static fn (Node $statement): bool => ! $statement instanceof Block || $statement->getComments() !== [],
        );
        if ($content instanceof Node) {
            return;
        }

        $method = $this->currentMethod();
        if ($method === null && AnonymousClassBoundary::isInside($node)) {
            return;
        }

        if ($method !== null) {
            $method = explode('@', $method, 2)[0];
        }

        $owner = strstr((string) $method, '::', true);
        $this->empty[] = [
            'line'   => $node->getStartLine(),
            'method' => $method,
            'class'  => $owner === false ? null : $owner,
        ];
    }

    /**
     * Restore analysis state after traversing the children of this syntax node.
     */
    #[\Override]
    protected function doLeaveNode(Node $node): void
    {
        if ($this->isCallableBoundary($node)) {
            $this->leaveMethodScope();
            $this->tracker->endMethod();

            return;
        }

        if (array_key_exists($node->getType(), self::CONTROL_STRUCTURE_NODE_KINDS)) {
            $this->tracker->popControl();
        }
    }

    /**
     * Return the deepest control-flow nesting recorded for each callable.
     *
     * @return array<string, array{depth: int, line: int}>
     */
    public function nestingByMethod(): array
    {
        return $this->tracker->nestingByMethod();
    }

    /**
     * Return the number of return statements recorded for each callable.
     *
     * @return array<string, int>
     */
    public function returnsByMethod(): array
    {
        return $this->returns;
    }

    /**
     * Return the number of try blocks recorded for each callable.
     *
     * @return array<string, int>
     */
    public function tryCatchCountsByMethod(): array
    {
        return $this->tryCatch;
    }

    /**
     * Return boolean-condition measurements grouped by callable.
     *
     * @return array<string, list<array{line: int, count: int}>>
     */
    public function booleanConditionsByMethod(): array
    {
        return $this->recorder->conditionsByMethod();
    }

    /**
     * Return empty catch locations with their enclosing class and method.
     *
     * @return list<array{line: int, method: string|null, class: string|null}>
     */
    public function emptyCatches(): array
    {
        return $this->empty;
    }
}
