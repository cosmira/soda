<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Structure;

use function array_key_exists;
use function array_reverse;

use Cosmira\Soda\Analysis\CallableIdentity;

use function is_string;

use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;

/**
 * @internal
 */
final readonly class TellDontAskQuestionProbe
{
    /**
     * Compose the fingerprint that identifies receivers in probed queries.
     *
     * @param TellDontAskReceiverFingerprint $fingerprint Builds comparable receiver and argument identities for call matching.
     */
    public function __construct(
        private TellDontAskReceiverFingerprint $fingerprint,
    ) {}

    /**
     * Resolve a variable to queries recorded in the nearest enclosing alias scope.
     *
     * @param list<array<string, list<array{receiver: string, receiverKey: string, method: string, result?: string}>>> $questionAliases
     *
     * @return list<array{receiver: string, receiverKey: string, method: string, result?: string}>
     */
    private function aliasedQuestions(string $variable, array $questionAliases): array
    {
        foreach (array_reverse($questionAliases, true) as $aliases) {
            if (array_key_exists($variable, $aliases)) {
                return array_map(
                    static fn (array $question): array => [...$question, 'result' => $variable],
                    $aliases[$variable],
                );
            }
        }

        return [];
    }

    /**
     * Extract a query receiver and method name from a call expression.
     *
     * @return list<array{receiver: string, receiverKey: string, method: string, result?: string}>
     */
    private function questionFromCall(MethodCall|NullsafeMethodCall|StaticCall $expr): array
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
        ]];
    }

    /**
     * Find receiver queries in a condition, including variables holding earlier query results.
     *
     * @param list<array<string, list<array{receiver: string, receiverKey: string, method: string, result?: string}>>> $questionAliases
     *
     * @return list<array{receiver: string, receiverKey: string, method: string, result?: string}>
     */
    public function questions(Expr $expr, array $questionAliases): array
    {
        return match (true) {
            $expr instanceof Variable && is_string($expr->name)                                                      => $this->aliasedQuestions('$'.$expr->name, $questionAliases),
            $expr instanceof MethodCall, $expr instanceof NullsafeMethodCall, $expr instanceof StaticCall            => $this->questionFromCall($expr),
            $expr instanceof BooleanNot                                                                              => $this->questions($expr->expr, $questionAliases),
            $expr instanceof BinaryOp && in_array($expr->getOperatorSigil(), ['&&', '||', 'and', 'or', 'xor'], true) => [
                ...$this->questions($expr->left, $questionAliases),
                ...$this->questions($expr->right, $questionAliases),
            ],
            default => [],
        };
    }
}
