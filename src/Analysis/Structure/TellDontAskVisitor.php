<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Structure;

use Cosmira\Soda\Analysis\AnonymousClassBoundary;
use Cosmira\Soda\Analysis\ConditionExtractor;
use Cosmira\Soda\Analysis\FactVisitor;
use Cosmira\Soda\Analysis\FileFacts;

use function is_string;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\If_;

/**
 * Finds the "ask, then tell" shape: query the same receiver in a branch condition and then command it.
 *
 * @internal
 *
 * @phpstan-import-type AskThenTell from FileFacts
 * @phpstan-import-type ReceiverEvents from TellDontAskScopes
 */
final class TellDontAskVisitor extends FactVisitor
{
    use TellDontAskScopes;

    /**
     * Arrow functions carry outer bindings implicitly.
     */
    private const ARROW_FUNCTION = 'Expr_ArrowFunction';

    /**
     * Query-then-command findings with their source and callable context.
     *
     * @var list<AskThenTell>
     */
    private array $result = [];

    /**
     * Resolves variables read in conditions back to the queries that filled them.
     */
    private readonly TellDontAskQuestionProbe $questionProbe;

    /**
     * Collects the commands issued after a query was already answered.
     */
    private readonly TellDontAskCommandCollector $commandCollector;

    /**
     * Share one receiver fingerprint between the probe and the command collector.
     */
    public function __construct()
    {
        $this->fingerprint = new TellDontAskReceiverFingerprint;
        $this->questionProbe = new TellDontAskQuestionProbe($this->fingerprint);
        $this->commandCollector = new TellDontAskCommandCollector($this->fingerprint);
    }

    /**
     * File variables share a scope across statements, including namespace blocks.
     */
    #[\Override]
    public function beforeTraverse(array $nodes): ?array
    {
        $this->scopes = [[]];
        $this->captureEvents = [];
        $this->bindReceiverKeys($nodes);

        return null;
    }

    /**
     * Collect facts before traversing the children of this syntax node.
     */
    #[\Override]
    protected function doEnterNode(Node $node): void
    {
        if (AnonymousClassBoundary::isInside($node)) {
            return;
        }

        match ($node->getType()) {
            'Expr_Closure', self::ARROW_FUNCTION => $this->pushAliasScope($node),
            'Stmt_ClassMethod', 'Stmt_Function'  => $this->startMethod($node),
            'Expr_Assign'                        => $this->recordAlias($node),
            'Stmt_If'                            => $this->collectFromIf($node),
            'Stmt_While', 'Stmt_For'             => $this->collectFromLoop($node),
            'Stmt_Expression'                    => $this->collectFromExpression($node),
            default                              => null,
        };
    }

    /**
     * Restore analysis state after traversing the children of this syntax node.
     */
    #[\Override]
    protected function doLeaveNode(Node $node): void
    {
        if (AnonymousClassBoundary::isInside($node)) {
            return;
        }

        $named = in_array($node->getType(), ['Stmt_ClassMethod', 'Stmt_Function'], true);
        if ($named) {
            $this->leaveMethodScope();
        }

        if ($named || in_array($node->getType(), ['Expr_Closure', self::ARROW_FUNCTION], true)) {
            array_pop($this->scopes);
        }
    }

    /**
     * Return query-then-command findings recorded during traversal.
     *
     * @return list<AskThenTell>
     */
    public function violations(): array
    {
        return $this->result;
    }

    /**
     * Start method using the current analysis state.
     */
    private function startMethod(Node $node): void
    {
        /** @var ClassMethod|Function_ $node */
        $this->enterMethodScope($node);
        $this->scopes[] = [];
        $this->bindReceiverKeys($node);
    }

    /**
     * Only variables captured by value can preserve an outer query.
     */
    private function pushAliasScope(Node $node): void
    {
        /** @var Expr\Closure|Expr\ArrowFunction $node */
        $index = array_key_last($this->scopes);
        $aliases = $index === null ? [] : $this->scopes[$index];
        $captures = null;
        if ($node instanceof Expr\Closure) {
            $captures = $node->static ? [] : ['$this' => true];
            foreach ($node->uses as $use) {
                if ($use->byRef || ! is_string($use->var->name)) {
                    continue;
                }

                $captures['$'.$use->var->name] = true;
            }

            $aliases = array_intersect_key($aliases, $captures);
        }

        $parameters = [];
        foreach ($node->getParams() as $parameter) {
            if (! $parameter->var instanceof Expr\Variable || ! is_string($parameter->var->name)) {
                continue;
            }

            unset($aliases['$'.$parameter->var->name]);
            $parameters[$parameter->var->name] = $parameter->getEndFilePos();
        }

        $this->scopes[] = $aliases;
        $this->bindReceiverKeys($node, $parameters, $captures);
    }

    /**
     * Record alias in the current analysis scope.
     */
    private function recordAlias(Node $node): void
    {
        $isAssignment = $node instanceof Assign;
        if (! $isAssignment) {
            return;
        }

        $cannotRecordAlias = ! $node->var instanceof Expr\Variable || ! is_string($node->var->name);
        if ($cannotRecordAlias) {
            return;
        }

        $key = '$'.$node->var->name;
        $questions = $this->questionProbe->questions($node->expr, array_slice($this->scopes, -1));
        $this->record($key, $questions);
    }

    /**
     * Each condition guards its own branch and all remaining alternatives.
     */
    private function collectFromIf(Node $node): void
    {
        /** @var If_ $node */
        $branches = [$node, ...$node->elseifs];
        $commands = [];
        foreach ($branches as $branch) {
            $commands[] = $this->commandCollector->fromStatements($branch->stmts);
        }

        $commands[] = $this->commandCollector->fromStatements($node->else->stmts ?? []);
        foreach ($branches as $index => $branch) {
            $this->collectFromConditional($branch->cond, $branch->getStartLine(), ...array_slice($commands, $index));
        }
    }

    /**
     * Match conditional queries to commands executed by their branch statements.
     *
     * @param list<array{receiver: string, receiverKey: string, method: string, arguments: list<string>}> ...$commandGroups
     */
    private function collectFromConditional(Expr $condition, int $line, array ...$commandGroups): void
    {
        $questions = $this->questionProbe->questions($condition, array_slice($this->scopes, -1));

        if ($questions === []) {
            return;
        }

        $method = $this->currentMethod();
        $class = strstr($method ?? '', '::', true);
        foreach (array_merge([], ...$commandGroups) as $command) {
            $question = $this->firstMatch($questions, $command);

            if ($question === null) {
                continue;
            }

            $this->result[] = [
                'line'     => $line,
                'method'   => $method,
                'class'    => $class === false ? null : $class,
                'receiver' => $command['receiver'],
                'question' => $question['method'],
                'command'  => $command['method'],
            ];
        }
    }

    /**
     * Match a queried receiver to a subsequent command while excluding calls on the owner itself.
     *
     * @param list<array{receiver: string, receiverKey: string, method: string, result?: string}>   $questions
     * @param array{receiver: string, receiverKey: string, method: string, arguments: list<string>} $command
     *
     * @return array{receiver: string, receiverKey: string, method: string, result?: string}|null
     */
    private function firstMatch(array $questions, array $command): ?array
    {
        $receiver = $command['receiver'];
        if ($receiver === '$this' || in_array(strtolower($receiver), ['self', 'static', 'parent'], true)) {
            return null;
        }

        foreach ($questions as $question) {
            if ($question['receiverKey'] !== $command['receiverKey']) {
                continue;
            }

            if (strcasecmp($question['method'], $command['method']) === 0) {
                continue;
            }

            if (in_array($question['result'] ?? null, $command['arguments'], true)) {
                continue;
            }

            return $question;
        }

        return null;
    }

    /**
     * Only a standalone expression discards the result of its command.
     */
    private function collectFromExpression(Node $node): void
    {
        /** @var Node\Stmt\Expression $node */
        $expr = $node->expr;
        if ($expr->getType() === 'Expr_Ternary') {
            /** @var Ternary $expr */
            $this->collectFromConditional($expr->cond, $expr->getStartLine(), $this->commandCollector->fromExpr($expr));

            return;
        }

        if (in_array($expr->getType(), ['Expr_BinaryOp_BooleanAnd', 'Expr_BinaryOp_LogicalAnd', 'Expr_BinaryOp_BooleanOr', 'Expr_BinaryOp_LogicalOr'], true)) {
            /** @var BinaryOp $expr */
            $this->collectFromConditional($expr->left, $expr->getStartLine(), $this->commandCollector->fromExpr($expr));
        }
    }

    /**
     * Only the last for-condition controls entry into the body.
     */
    private function collectFromLoop(Node $loop): void
    {
        /** @var Node\Stmt\While_|Node\Stmt\For_ $loop */
        $condition = ConditionExtractor::extract($loop);
        if ($condition instanceof Expr) {
            $this->collectFromConditional($condition, $loop->getStartLine(), $this->commandCollector->fromStatements($loop->stmts));
        }
    }

    /**
     * Receiver keys retain lexical binding versions without keeping AST nodes in collected facts.
     *
     * @param Node\FunctionLike|Node[] $owner
     * @param array<string,int>        $parameters
     * @param array<string, true>|null $captures
     */
    private function bindReceiverKeys(Node\FunctionLike|array $owner, array $parameters = [], ?array $captures = null): void
    {
        $statements = is_array($owner) ? $owner : ($owner->getStmts() ?? []);
        $nodes = $this->bindingNodes($statements);
        ['writes' => $writes, 'escapes' => $escapes, 'opaque' => $opaque] = is_array($owner)
            ? ['writes' => [], 'escapes' => [], 'opaque' => []]
            : $this->capturedReceiverEvents($owner, $parameters, $captures);
        if ($owner instanceof Node\FunctionLike) {
            $escapes = array_merge_recursive($escapes, $this->incomingReferenceBindings($owner));
        }
        foreach ($nodes as $node) {
            $this->writtenReceiverBindings($node, $writes, $escapes, $opaque);
            $this->escapedReceiverBindings($node, $escapes);
            if ($this->hasOpaqueReceiverBindings($node)) {
                $opaque[] = $node->getEndFilePos();
            }
        }

        $this->markReflectedProperties($statements, $writes);
        if ($owner instanceof Node\FunctionLike) {
            $this->markInternalReceivers($owner, $nodes, $writes);
        }

        foreach ($parameters as $name => $position) {
            $writes[$name][] = $position;
        }

        $events = ['writes' => $writes, 'escapes' => $escapes, 'opaque' => $opaque];
        $position = $owner instanceof Node ? $owner->getStartFilePos() : -1;
        $this->markReceiverVersions($nodes, $events, $captures, $position);
    }

    /**
     * Nested bodies see a snapshot at creation, whereas uncaptured names start in the new scope.
     *
     * @param list<Node>               $nodes
     * @param ReceiverEvents           $events
     * @param array<string, true>|null $captures
     */
    private function markReceiverVersions(array $nodes, array $events, ?array $captures, int $position): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Expr\Closure || $node->getType() === self::ARROW_FUNCTION) {
                $this->captureEvents[spl_object_id($node)] = $events;
            }

            $name = $this->receiverSlot($node);
            if ($name === null) {
                continue;
            }

            $local = $node instanceof Expr\Variable && $captures !== null && $name !== 'this' && ! array_key_exists('$'.$name, $captures);
            $this->stampReceiverBinding($node, $name, $events, $local ? $position : -1);
        }
    }

    /**
     * Reference parameters and captures can change through another lexical owner.
     *
     * @return array<string, list<int>>
     */
    private function incomingReferenceBindings(Node\FunctionLike $owner): array
    {
        $escapes = [];
        $this->referenceBindings($owner->getParams(), -1, $escapes);
        if ($owner instanceof Expr\Closure) {
            $this->referenceBindings($owner->uses, $owner->getStartFilePos(), $escapes);
        }

        return $escapes;
    }

    /**
     * Unknown callees may modify direct variable arguments after argument evaluation.
     *
     * @param array<string,list<int>> $escapes
     */
    private function escapedReceiverBindings(Node $node, array &$escapes): void
    {
        /** @var int|null $at */
        $at = $node->getAttribute('sodaReceiverEscapeAt');
        if ($node instanceof Expr\AssignRef) {
            $at = $node->getEndFilePos();
        }

        if (is_int($at)) {
            $target = $node instanceof Expr\AssignRef ? $node->expr : $node;
            $name = $this->receiverSlot($target);
            if ($name !== null) {
                $this->recordBindingEvent($escapes, $name, $at, $target);
            }
        }

        if ($node instanceof Expr\Closure) {
            $this->referenceBindings($node->uses, $node->getStartFilePos(), $escapes);
        }
    }

    /**
     * A parameter escapes at entry, a capture when its closure is created.
     *
     * @param array<array-key, Node\Param|Node\ClosureUse> $bindings
     * @param array<string,list<int>>                      $escapes
     */
    private function referenceBindings(array $bindings, int $position, array &$escapes): void
    {
        foreach ($bindings as $binding) {
            if (! $binding->byRef || ! $binding->var instanceof Expr\Variable || ! is_string($binding->var->name)) {
                continue;
            }

            $this->recordBindingEvent($escapes, $binding->var->name, $position);
        }
    }
}
