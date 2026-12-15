<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Structure;

use Cosmira\Soda\Analysis\CallableIdentity;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\If_;

/**
 * @internal
 */
final readonly class TellDontAskCommandCollector
{
    /**
     * Compose the fingerprint that identifies receivers in collected commands.
     *
     * @param TellDontAskReceiverFingerprint $fingerprint Builds comparable receiver and argument identities for call matching.
     */
    public function __construct(
        private TellDontAskReceiverFingerprint $fingerprint,
    ) {}

    /**
     * Extract a command receiver and method name from a concrete call expression.
     *
     * @return list<array{receiver: string, receiverKey: string, method: string, arguments: list<string>}>
     */
    private function commandFromCall(MethodCall|NullsafeMethodCall|StaticCall $expr): array
    {
        $receiverKey = $this->fingerprint->forCall($expr);
        $receiver = $expr instanceof StaticCall ? $receiverKey : $this->fingerprint->fromExpr($expr->var);
        $method = $this->fingerprint->callName($expr);
        $isIncompleteCall = $receiver === null || $receiverKey === null || $method === null || ! CallableIdentity::isInvocation($expr);

        if ($isIncompleteCall) {
            return [];
        }

        return [[
            'receiver'    => $receiver,
            'receiverKey' => $receiverKey,
            'method'      => $method,
            'arguments'   => $this->argumentVariables($expr),
        ]];
    }

    /**
     * Record only complete argument values; a nested read does not forward the result.
     *
     * @return list<string>
     */
    private function argumentVariables(MethodCall|NullsafeMethodCall|StaticCall $call): array
    {
        $variables = [];
        foreach ($call->getArgs() as $argument) {
            $value = $argument->value;
            if ($value instanceof Expr\Variable && is_string($value->name) && ! $argument->unpack) {
                $variables[] = '$'.$value->name;
            }
        }

        return $variables;
    }

    /**
     * Collect command calls from an expression and its conditional branches.
     *
     * @return list<array{receiver: string, receiverKey: string, method: string, arguments: list<string>}>
     */
    public function fromExpr(Expr $expr): array
    {
        $isCall = $expr instanceof MethodCall || $expr instanceof NullsafeMethodCall || $expr instanceof StaticCall;
        if ($isCall) {
            return $this->commandFromCall($expr);
        }

        if ($expr instanceof Ternary) {
            return [
                ...$this->fromExpr($expr->if ?? $expr->cond),
                ...$this->fromExpr($expr->else),
            ];
        }

        $isConjunction = $expr instanceof BinaryOp\BooleanAnd || $expr instanceof BinaryOp\LogicalAnd;

        if ($isConjunction) {
            return $this->fromExpr($expr->right);
        }

        return [];
    }

    /**
     * Collect command calls from the supplied branch statements.
     *
     * @param list<Node> $statements
     *
     * @return list<array{receiver: string, receiverKey: string, method: string, arguments: list<string>}>
     */
    public function fromStatements(array $statements): array
    {
        $commands = [];

        foreach ($statements as $statement) {
            if ($statement instanceof Expression) {
                $commands = [...$commands, ...$this->fromExpr($statement->expr)];

                continue;
            }

            $isIf = $statement instanceof If_;

            if (! $isIf) {
                continue;
            }

            $commands = [...$commands, ...$this->fromStatements($statement->stmts)];

            foreach ($statement->elseifs as $elseif) {
                $commands = [...$commands, ...$this->fromStatements($elseif->stmts)];
            }

            $elseStatements = $statement->else->stmts ?? [];

            if ($elseStatements !== []) {
                $commands = [...$commands, ...$this->fromStatements($elseStatements)];
            }
        }

        return $commands;
    }
}
