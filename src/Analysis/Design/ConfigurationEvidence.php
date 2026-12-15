<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Design;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt;

/**
 * Tracks local receiver types for direct calls and contiguous configuration sequences.
 *
 * @internal
 */
trait ConfigurationEvidence
{
    /**
     * Parser kind shared by sequence termination and supported direct calls.
     */
    private const RETURN_STATEMENT = 'Stmt_Return';

    /**
     * Inspect statement lists independently without stitching branches together.
     */
    private function sequences(Stmt\ClassMethod|Stmt\Function_ $callable, string $identity): array
    {
        $lists = [$callable->stmts ?? []];
        foreach ($this->bodyNodes($callable->stmts ?? []) as $node) {
            $parts = get_object_vars($node);
            $statements = $parts['stmts'] ?? null;
            $nested = $node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike;
            if (! $nested && is_array($statements)) {
                $lists[] = $statements;
            }
        }

        $rows = [];
        foreach ($lists as $statements) {
            foreach (array_keys($statements) as $index) {
                $row = $this->configurationSequence($statements, $index, $identity);
                if ($row !== null) {
                    $rows[$row['line']] = $row;
                }
            }
        }

        return array_values($rows);
    }

    /**
     * Require local construction and stop at aliases, intervening statements, or escaped receivers.
     */
    private function configurationSequence(array $statements, int $index, string $identity): ?array
    {
        $instance = $this->freshObject($this->localAssignment($statements[$index]));
        if ($instance === null) {
            return null;
        }

        $sequence = $this->configurationCalls(array_slice($statements, $index + 1), $instance['receiver']);
        $minimum = $sequence['returnsObject'] ? 2 : 3;
        if (count($sequence['calls']) < $minimum) {
            return null;
        }

        return ['name' => $identity, 'line' => $statements[$index]->getStartLine(), 'type' => $instance['type'], ...$sequence];
    }

    /**
     * Bound receiver calls by the first escape, intervening statement or return.
     */
    private function configurationCalls(array $statements, string $receiver): array
    {
        $calls = [];
        $returnsObject = false;
        foreach ($statements as $next) {
            if ($this->isReturnedReceiver($next, $receiver)) {
                $returnsObject = true;
                break;
            }

            $call = $this->directCall($next);
            $same = $call !== null && $call['receiver'] === $receiver;
            if (! $same || ! $this->hasConfigurationArguments($call['call'], $receiver)) {
                break;
            }

            $syntax = $call['call'];
            $calls[] = ['method' => $call['name'], 'line' => $syntax->getStartLine(), 'arguments' => count($syntax->args)];
            if ($next->getType() === self::RETURN_STATEMENT) {
                break;
            }
        }

        return ['calls' => $calls, 'returnsObject' => $returnsObject];
    }

    /**
     * A direct return completes construction without inventing an execution method.
     */
    private function isReturnedReceiver(Stmt $statement, string $receiver): bool
    {
        $parts = get_object_vars($statement);
        $value = $parts['expr'] ?? null;

        return $statement->getType() === self::RETURN_STATEMENT && $value instanceof Expr\Variable && $value->name === $receiver;
    }

    /**
     * Recognize a direct assignment of a newly constructed exact named type.
     *
     * @param array{receiver: string, value: Expr}|null $assignment
     *
     * @return array{receiver: string, type: string}|null
     */
    private function freshObject(?array $assignment): ?array
    {
        $value = $assignment['value'] ?? null;
        if (! $value instanceof Expr\New_ || ! $value->class instanceof Node\Name) {
            return null;
        }

        return ['receiver' => $assignment['receiver'], 'type' => strtolower($value->class->toString())];
    }

    /**
     * Recognize a named local assignment without claiming a value's type.
     *
     * @return array{receiver: string, value: Expr}|null
     */
    private function localAssignment(Stmt $statement): ?array
    {
        if (! $statement instanceof Stmt\Expression || ! $statement->expr instanceof Expr\Assign) {
            return null;
        }

        $assignment = $statement->expr;
        $named = $assignment->var instanceof Expr\Variable && is_string($assignment->var->name);

        return $named ? ['receiver' => $assignment->var->name, 'value' => $assignment->expr] : null;
    }

    /**
     * Resolve direct statement calls with literal receivers and member names.
     *
     * @return array{receiver: string, name: string, call: Expr\MethodCall}|null
     */
    private function directCall(Stmt $statement): ?array
    {
        $parts = get_object_vars($statement);
        $call = $parts['expr'] ?? null;
        $supported = in_array($statement->getType(), ['Stmt_Expression', self::RETURN_STATEMENT], true);
        if (! $supported || ! $call instanceof Expr\MethodCall) {
            return null;
        }

        $named = $call->var instanceof Expr\Variable && is_string($call->var->name) && $call->name instanceof Identifier;

        return $named ? ['receiver' => $call->var->name, 'name' => $call->name->toLowerString(), 'call' => $call] : null;
    }

    /**
     * Simple arguments neither execute code nor expose the configured receiver.
     */
    private function hasConfigurationArguments(Expr\MethodCall $call, string $receiver): bool
    {
        foreach ($call->args as $argument) {
            if (! $argument instanceof Node\Arg || $argument->byRef || $argument->unpack || $argument->name instanceof Identifier) {
                return false;
            }

            if (! $this->isSimpleConfigurationValue($argument->value, $receiver)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Preserve literals and unrelated named local values, leaving computed arguments unknown.
     */
    private function isSimpleConfigurationValue(Expr $value, string $receiver): bool
    {
        $kind = $value->getType();
        if (in_array($kind, ['Scalar_Int', 'Scalar_Float', 'Scalar_String'], true)) {
            return true;
        }

        if ($value instanceof Expr\ConstFetch) {
            $name = strtolower($value->name->toString());

            return in_array($name, ['true', 'false', 'null'], true);
        }

        return $value instanceof Expr\Variable && is_string($value->name) && ! in_array($value->name, [$receiver, 'this'], true);
    }

    /**
     * Require a known receiver and an exactly typed first argument at a local call site.
     *
     * @return list<array{type: string, owner: string, method: string, line: int}>
     */
    private function invocations(Stmt\ClassMethod|Stmt\Function_ $callable): array
    {
        $types = $this->parameterTypes($callable);
        $calls = [];
        foreach ($callable->stmts ?? [] as $statement) {
            $types = $this->assignedTypes($statement, $types);
            $call = $this->directCall($statement);
            if ($call === null) {
                continue;
            }

            $owner = $this->invocationOwner($call['call'], $types);
            $receiver = $types[$call['receiver']] ?? null;
            if ($receiver !== null && $owner !== null) {
                $syntax = $call['call'];
                $calls[] = ['type' => $receiver, 'owner' => $owner, 'method' => $call['name'], 'line' => $syntax->getStartLine()];
            }
        }

        return $calls;
    }

    /**
     * Update exact local types only for direct construction or variable aliases.
     *
     * @param array<string, string> $types
     *
     * @return array<string, string>
     */
    private function assignedTypes(Stmt $statement, array $types): array
    {
        $assignment = $this->localAssignment($statement);
        if ($assignment === null) {
            return $types;
        }

        $instance = $this->freshObject($assignment);
        $type = $instance['type'] ?? null;
        $value = $assignment['value'];
        if ($value instanceof Expr\Variable && is_string($value->name)) {
            $type = $types[$value->name] ?? null;
        }

        $target = $assignment['receiver'];
        unset($types[$target]);
        if ($type !== null) {
            $types[$target] = $type;
        }

        return $types;
    }

    /**
     * Exclude named, unpacked, reference, and untyped owner arguments.
     *
     * @param array<string, string> $types
     */
    private function invocationOwner(Expr\MethodCall $call, array $types): ?string
    {
        $argument = $call->args[0] ?? null;
        if (! $argument instanceof Node\Arg || $argument->byRef || $argument->unpack || $argument->name instanceof Identifier) {
            return null;
        }

        $value = $argument->value;

        return $value instanceof Expr\Variable && is_string($value->name) ? ($types[$value->name] ?? null) : null;
    }
}
