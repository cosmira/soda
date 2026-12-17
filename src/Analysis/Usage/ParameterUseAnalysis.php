<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Usage;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Tracks reads of an incoming parameter before its value is definitely overwritten.
 *
 * @phpstan-type State array{alive: bool, used: bool, continues: bool, jumps?: array<int, bool>}
 */
final readonly class ParameterUseAnalysis
{
    /**
     * Retain the declaration only for the duration of its lexical callable analysis.
     *
     * @param Node\Param $parameter Incoming parameter whose reads and overwrites are being tracked.
     */
    public function __construct(private Node\Param $parameter) {}

    /**
     * A by-reference output write is useful even without reading the incoming value.
     */
    public function isUsed(Node\FunctionLike $callable): bool
    {
        $state = $this->scan($callable->getStmts() ?? [], ['alive' => true, 'used' => false, 'continues' => true]);

        return $state['used'];
    }

    /**
     * Distinguish value reads, writes, nested scopes, and branch exits.
     *
     * @param State $state
     *
     * @return State
     */
    private function node(Node $node, array $state): array
    {
        if (in_array($node->getType(), ['Stmt_Class', 'Stmt_Interface', 'Stmt_Trait', 'Stmt_Enum', 'Stmt_Function'], true)) {
            return $state;
        }

        if (in_array($node->getType(), ['Stmt_Break', 'Stmt_Continue'], true)) {
            $level = get_object_vars($node)['num']->value ?? 1;
            if (! is_int($level)) {
                return $state;
            }

            $target = $node->getType() === 'Stmt_Continue' ? -$level : $level;

            return ['alive' => false, 'used' => false, 'continues' => false, 'jumps' => [$target => $state['alive']]];
        }

        if ($node instanceof Stmt\Foreach_) {
            return $this->iteration($node, $state);
        }

        if ($node instanceof Stmt\If_) {
            return $this->branches($node, $state);
        }

        if ($node instanceof Stmt\TryCatch) {
            return $this->tryCatch($node, $state);
        }

        if ($node instanceof Stmt\Switch_) {
            return $this->switchPaths($node, $state);
        }

        return $node instanceof Expr ? $this->expression($node, $state) : $this->children($node, $state);
    }

    /**
     * An exit in try does not prevent a catch or finally body from reading an incoming value.
     *
     * @param State $state
     *
     * @return State
     */
    private function tryCatch(Stmt\TryCatch $node, array $state): array
    {
        $paths = [$this->scan($node->stmts, $state)];
        foreach ($node->catches as $catch) {
            $entry = $catch->var === null ? $state : $this->write($catch->var, $state);
            $paths[] = $this->scan($catch->stmts, $entry);
        }

        $joined = $this->join($paths);
        if (! $node->finally instanceof Node) {
            return $joined;
        }

        // An exception can reach finally before the try body overwrites an input.
        $finally = $this->scan($node->finally->stmts, $state);

        $jumps = $finally['continues'] ? $joined['jumps'] ?? [] : [];
        $outgoing = array_map(static fn (bool $alive): bool => $alive && $finally['alive'], $jumps);

        return $this->mergeJumps([
            'jumps'     => $finally['jumps'] ?? [],
            'alive'     => $joined['alive'] && $finally['alive'],
            'used'      => $joined['used'] || $finally['used'],
            'continues' => $joined['continues'] && $finally['continues'],
        ], $outgoing);
    }

    /**
     * The iterable is evaluated even when there is no first key or value.
     *
     * @param State $state
     *
     * @return State
     */
    private function iteration(Stmt\Foreach_ $loop, array $state): array
    {
        $entry = $this->scan([$loop->expr], $state);
        $body = $loop->byRef ? $this->unbind([$loop->valueVar], $entry) : $this->write($loop->valueVar, $entry);
        if ($loop->keyVar instanceof Expr) {
            $body = $this->write($loop->keyVar, $body);
        }

        return $this->join([$entry, $this->scan($loop->stmts, $body)]);
    }

    /**
     * Unset and global detach a local name without writing through an incoming reference.
     *
     * @param list<Node> $targets
     * @param State      $state
     *
     * @return State
     */
    private function unbind(array $targets, array $state): array
    {
        $result = $state;
        foreach ($targets as $target) {
            if (ParameterRead::isVariable($target, $this->parameter)) {
                $result['alive'] = false;

                continue;
            }

            $result = $this->scan([$target], $result);
        }

        return $result;
    }

    /**
     * Test labels in order before selecting default. Fallthrough skips the next test.
     *
     * @param State $state
     *
     * @return State
     */
    private function switchPaths(Stmt\Switch_ $node, array $state): array
    {
        $remaining = $this->scan([$node->cond], $state);
        $entries = [];
        foreach ($node->cases as $index => $case) {
            if ($case->cond === null) {
                continue;
            }

            $remaining = $this->scan([$case->cond], $remaining);
            $entries[$index] = $remaining;
        }

        $path = $this->join([]);
        foreach ($node->cases as $index => $case) {
            $entry = $entries[$index] ?? $remaining;
            $path = $this->scan($case->stmts, $this->join([$path, $entry]));
        }

        return count($entries) === count($node->cases) ? $this->join([$path, $remaining]) : $path;
    }

    /**
     * Conditions short-circuit within an arm; default is selected only after all conditions fail.
     *
     * @param State $state
     *
     * @return State
     */
    private function matchPaths(Expr\Match_ $node, array $state): array
    {
        $remaining = $this->scan([$node->cond], $state);
        // An unmatched value can throw after reading the subject, without continuing.
        $paths = [array_replace($remaining, ['continues' => false])];
        $default = null;
        foreach ($node->arms as $arm) {
            if ($arm->conds === null) {
                $default = $arm->body;

                continue;
            }

            $entries = [];
            foreach ($arm->conds as $condition) {
                $remaining = $this->scan([$condition], $remaining);
                $entries[] = $remaining;
            }

            $paths[] = $this->scan([$arm->body], $this->join($entries));
        }

        if ($default !== null) {
            $paths[] = $this->scan([$default], $remaining);
        }

        return $this->join($paths);
    }

    /**
     * Model expression reads and writes separately from statement-level branch exits.
     *
     * @param State $state
     *
     * @return State
     */
    private function expression(Expr $node, array $state): array
    {
        return match (true) {
            $node instanceof Node\FunctionLike                                                                                               => $this->capture($node, $state),
            $node instanceof Expr\Ternary                                                                                                    => $this->ternary($node, $state),
            $node instanceof Expr\Match_                                                                                                     => $this->matchPaths($node, $state),
            in_array($node->getType(), ['Expr_Assign', 'Expr_AssignRef'], true)                                                              => $this->assignment($node, $state),
            ParameterRead::isScopeSnapshot($node, $this->parameter)                                                                          => $this->snapshot($node, $state),
            $node instanceof Expr\FuncCall                                                                                                   => $this->call($node, $state),
            ParameterRead::isVariable($node, $this->parameter)                                                                               => array_replace($state, ['used' => $state['alive']]),
            default                                                                                                                          => $this->children($node, $state),
        };
    }

    /**
     * Arguments run before the scope is read. Rebinding a variadic array leaves the original argument slots intact.
     *
     * @param State $state
     *
     * @return State
     */
    private function snapshot(Expr $node, array $state): array
    {
        $result = $this->children($node, $state);
        $name = $node instanceof Expr\FuncCall ? ParameterRead::functionName($node) : null;
        $originalSlots = $this->parameter->variadic && ! $name instanceof Expr
            && in_array($name?->toLowerString(), ['func_get_arg', 'func_get_args'], true);
        $result['used'] = $result['used'] || ($result['continues'] && ($result['alive'] || $originalSlots));

        return $result;
    }

    /**
     * All paths must overwrite the parameter to make a later read independent of its input.
     *
     * @param State $state
     *
     * @return State
     */
    private function branches(Stmt\If_ $node, array $state): array
    {
        $remaining = $this->scan([$node->cond], $state);
        $paths = [$this->scan($node->stmts, $remaining)];
        foreach ($node->elseifs as $branch) {
            $remaining = $this->scan([$branch->cond], $remaining);
            $paths[] = $this->scan($branch->stmts, $remaining);
        }

        $paths[] = $this->scan($node->else->stmts ?? [], $remaining);

        return $this->join($paths);
    }

    /**
     * Closures explicitly capture values; arrow parameters shadow implicit capture.
     *
     * @param State $state
     *
     * @return State
     */
    private function capture(Node\FunctionLike $node, array $state): array
    {
        if ($node instanceof Expr\Closure) {
            return $this->closure($node, $state);
        }

        if ($this->isShadowed($node)) {
            return $state;
        }

        $captured = $this->scan($node->getStmts() ?? [], $state);

        return array_replace($state, ['used' => $captured['used']]);
    }

    /**
     * The selected ternary arm can overwrite the input only if both paths do so.
     *
     * @param State $state
     *
     * @return State
     */
    private function ternary(Expr\Ternary $node, array $state): array
    {
        $remaining = $this->scan([$node->cond], $state);

        return $this->join([$this->scan([$node->if], $remaining), $this->scan([$node->else], $remaining)]);
    }

    /**
     * PHP evaluates every input before writing an output, even when named arguments put it first.
     *
     * @param State $state
     *
     * @return State
     */
    private function call(Expr\FuncCall $call, array $state): array
    {
        $output = ParameterWriteTargets::from($call)[0] ?? null;
        if (! $output instanceof Expr || ! ParameterRead::isVariable($output, $this->parameter)) {
            $result = $this->children($call, $state);
            $name = ParameterRead::functionName($call);
            if (! $name instanceof Expr && in_array($name?->toLowerString(), ['exit', 'die'], true)) {
                $result['continues'] = false;
            }

            return $result;
        }

        $inputs = [];
        foreach ($call->getArgs() as $argument) {
            if ($argument->value === $output) {
                continue;
            }

            $inputs[] = $argument;
        }

        $result = $this->scan($inputs, $state);
        $written = $this->write($output, $result);
        $name = ParameterRead::functionName($call);

        // A pattern error can leave these destinations untouched.
        return ! $name instanceof Expr && in_array($name?->toLowerString(), ['preg_match', 'preg_match_all', 'preg_replace_callback_array'], true)
            ? $this->join([$result, $written]) : $written;
    }

    /**
     * Evaluate the right-hand value before replacing a parameter; reference writes are useful output.
     *
     * @param Expr\Assign|Expr\AssignRef $node
     * @param State                      $state
     *
     * @return State
     */
    private function assignment(Expr $node, array $state): array
    {
        $current = $this->scan([$node->expr], $state);

        return $node->getType() === 'Expr_AssignRef' ? $this->unbind([$node->var], $current) : $this->write($node->var, $current);
    }

    /**
     * Destructuring binds values in order. Keys and offset expressions still read locals.
     *
     * @param State $state
     *
     * @return State
     */
    private function write(Expr $target, array $state): array
    {
        if (ParameterRead::isVariable($target, $this->parameter)) {
            $state['used'] = $state['used'] || ($state['alive'] && $this->parameter->byRef);
            $state['alive'] = false;

            return $state;
        }

        if (! $target instanceof Expr\List_) {
            return $this->scan([$target], $state);
        }

        $result = $state;
        foreach ($target->items as $item) {
            if ($item === null) {
                continue;
            }

            $result = $this->scan([$item->key], $result);
            $result = $item->byRef ? $this->unbind([$item->value], $result) : $this->write($item->value, $result);
        }

        return $result;
    }

    /**
     * Explicit closure capture reads an incoming value at closure creation.
     *
     * @param State $state
     *
     * @return State
     */
    private function closure(Expr\Closure $node, array $state): array
    {
        foreach ($node->uses as $use) {
            if (! ParameterRead::isVariable($use->var, $this->parameter)) {
                continue;
            }

            $state['used'] = $state['alive'];

            break;
        }

        return $state;
    }

    /**
     * A named arrow parameter shadows the outer input instead of capturing it.
     */
    private function isShadowed(Node\FunctionLike $node): bool
    {
        foreach ($node->getParams() as $parameter) {
            if (ParameterRead::isVariable($parameter->var, $this->parameter)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Process straight-line statements in order and join conditional paths conservatively.
     *
     * @param array<array-key, mixed> $nodes
     * @param State                   $state
     *
     * @return State
     */
    private function scan(array $nodes, array $state): array
    {
        $result = $state;
        foreach ($nodes as $node) {
            if ($result['used'] || ! $result['continues']) {
                break;
            }

            if (! $node instanceof Node) {
                continue;
            }

            $result = $this->step($node, $result);
        }

        return $result;
    }

    /**
     * A jump leaves the current statement list. Sibling paths may still enter nested loops.
     *
     * @param State $state
     *
     * @return State
     */
    private function step(Node $node, array $state): array
    {
        $pending = $state['jumps'] ?? [];
        if ($pending !== []) {
            $state['jumps'] = [];
        }
        $result = $this->node($node, $state);
        if (in_array($node->getType(), ['Stmt_Return', 'Expr_Throw', 'Expr_Exit'], true)) {
            $result['continues'] = false;
        }

        if (in_array($node->getType(), ['Stmt_While', 'Stmt_For'], true)) {
            $result = $this->join([$state, $result]);
        }
        if (in_array($node->getType(), ['Stmt_Switch', 'Stmt_While', 'Stmt_For', 'Stmt_Foreach', 'Stmt_Do'], true)) {
            // Positive levels break, negative levels continue. Both count loops and switches.
            $result = $this->resume($result, -1, 1);
            $outer = [];
            foreach ($result['jumps'] ?? [] as $level => $alive) {
                $outer[$level - ($level <=> 0)] = $alive;
            }

            $result['jumps'] = $outer;
        }

        return $pending === [] ? $result : $this->mergeJumps($result, $pending);
    }

    /**
     * Only continue reaches the condition of a do-while loop.
     *
     * @param State $state
     *
     * @return State
     */
    private function resume(array $state, int ...$targets): array
    {
        $jumps = $state['jumps'] ?? [];
        foreach ($targets as $target) {
            if (! array_key_exists($target, $jumps)) {
                continue;
            }

            $state['continues'] = true;
            $state['alive'] = $state['alive'] || $jumps[$target];
            unset($jumps[$target]);
        }

        $state['jumps'] = $jumps;

        return $state;
    }

    /**
     * A surviving input on any path to a jump target can be read after it.
     *
     * @param State            $state
     * @param array<int, bool> $jumps
     *
     * @return State
     */
    private function mergeJumps(array $state, array $jumps): array
    {
        $pending = $state['jumps'] ?? [];
        foreach ($jumps as $level => $alive) {
            $pending[$level] = $alive || ($pending[$level] ?? false);
        }

        $state['jumps'] = $pending;

        return $state;
    }

    /**
     * Retain input values surviving any continuing path and reads from every path.
     *
     * @param list<State> $paths
     *
     * @return State
     */
    private function join(array $paths): array
    {
        $result = ['alive' => false, 'used' => false, 'continues' => false];
        foreach ($paths as $path) {
            $result = $this->mergeJumps($result, $path['jumps'] ?? []);
            $result['used'] = $result['used'] || $path['used'];
            $result['alive'] = $result['alive'] || ($path['alive'] && $path['continues']);
            $result['continues'] = $result['continues'] || $path['continues'];
        }

        return $result;
    }

    /**
     * A short-circuit expression always evaluates its left operand.
     */
    private function canSkip(Node $node, string $field): bool
    {
        return $field === 'right' && in_array($node->getType(), [
            'Expr_BinaryOp_BooleanAnd', 'Expr_BinaryOp_BooleanOr',
            'Expr_BinaryOp_LogicalAnd', 'Expr_BinaryOp_LogicalOr', 'Expr_BinaryOp_Coalesce',
        ], true);
    }

    /**
     * A bare variable statement has no consumer. Loop bodies can be skipped entirely.
     *
     * @param State $state
     *
     * @return State
     */
    private function children(Node $node, array $state): array
    {
        $result = $state;
        foreach ($node->getSubNodeNames() as $field) {
            if ($field === 'cond' && $node->getType() === 'Stmt_Do') {
                $result = $this->resume($result, -1);
            }

            $child = get_object_vars($node)[$field];
            if ($node->getType() === 'Stmt_Expression' && $child instanceof Expr && $child->getType() === 'Expr_Variable') {
                continue;
            }

            $children = is_array($child) ? $child : [$child];

            $next = in_array($node->getType(), ['Stmt_Unset', 'Stmt_Global'], true)
                ? $this->unbind($children, $result)
                : $this->scan($children, $result);
            $result = $this->canSkip($node, $field) ? $this->join([$result, $next]) : $next;
        }

        return $result;
    }
}
