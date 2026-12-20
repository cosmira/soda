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
     * PHP-Parser uses the same node type for direct and computed local names.
     */
    private const VARIABLE = 'Expr_Variable';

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
        $body = $callable->getType() === 'PropertyHook'
            ? $this->operands(get_object_vars($callable)['body'] ?? null)
            : ($callable->getStmts() ?? []);
        $state = $this->scan($body, ['alive' => true, 'used' => false, 'continues' => true]);

        return $state['used'];
    }

    /**
     * Distinguish value reads, writes, nested scopes, and branch exits.
     *
     * @param State $state
     *
     * @return State
     */
    private function node(Node $node, string $kind, array $state): array
    {
        if (in_array($kind, ['Stmt_Class', 'Stmt_Interface', 'Stmt_Trait', 'Stmt_Enum', 'Stmt_Function'], true)) {
            return $state;
        }

        if (in_array($kind, ['Stmt_Break', 'Stmt_Continue'], true)) {
            return $this->jump($node, $kind, $state);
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
     * An omitted level targets the nearest loop or switch. Negative keys track continues.
     *
     * @param State $state
     *
     * @return State
     */
    private function jump(Node $node, string $kind, array $state): array
    {
        $operand = $this->operands(get_object_vars($node)['num'] ?? null)[0] ?? null;
        $levels = $operand === null ? ['value' => 1] : get_object_vars($operand);
        if (! is_int($levels['value'] ?? null)) {
            return $state;
        }

        $level = $levels['value'];
        $target = $kind === 'Stmt_Continue' ? -$level : $level;

        return ['alive' => false, 'used' => false, 'continues' => false, 'jumps' => [$target => $state['alive']]];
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
        $outgoing = $finally['alive'] ? $jumps : array_fill_keys(array_keys($jumps), false);

        return $this->mergeJumps([
            'jumps'     => $finally['jumps'] ?? [],
            'alive'     => $joined['alive'] && $finally['alive'],
            'used'      => $joined['used'] || $finally['used'],
            'continues' => $joined['continues'] && $finally['continues'],
        ], $outgoing);
    }

    /**
     * Test before the body except in do-while. Only fallthrough and continue reach the update.
     *
     * @param State $state
     *
     * @return State
     */
    private function loop(Node $loop, array $state): array
    {
        $fields = get_object_vars($loop);
        $isFor = $loop->getType() === 'Stmt_For';
        $isDo = $loop->getType() === 'Stmt_Do';
        $conditions = $this->operands($fields['cond'] ?? null);
        $condition = $this->isConditionTrue(end($conditions));
        $initial = $isFor ? $this->scan($this->operands($fields['init'] ?? null), $state) : $state;
        $entry = $isDo ? $initial : $this->scan($conditions, $initial);
        if (! $isDo && $condition === false) {
            return $entry;
        }

        $body = $this->resume($this->scan($this->operands($fields['stmts'] ?? null), $entry), -1);
        $update = $isFor ? $this->operands($fields['loop'] ?? null) : [];
        $next = $this->scan($isDo ? $conditions : $update, $body);
        if ($condition === true) {
            $next['alive'] = false;
            $next['continues'] = false;

            return $next;
        }

        return $isDo ? $next : $this->join([$entry, $next]);
    }

    /**
     * An omitted for condition is true. Other expressions may finish on the first test.
     */
    private function isConditionTrue(Node|false $condition): ?bool
    {
        if ($condition === false) {
            return true;
        }

        $kind = $condition->getType();
        if ($kind === 'Expr_ConstFetch') {
            $name = $this->operands(get_object_vars($condition)['name'] ?? null)[0] ?? null;
            if (! $name instanceof Node || $name->getType() === 'Name_Relative') {
                return null;
            }

            $fields = array_filter(get_object_vars($name), is_string(...));
            $constants = ['true' => true, 'false' => false, 'null' => false];

            return $constants[strtolower($fields['name'] ?? '')] ?? null;
        }

        if (in_array($kind, ['Scalar_Int', 'Scalar_Float', 'Scalar_String'], true) && property_exists($condition, 'value')) {
            return ! in_array($condition->value, [0, 0.0, '', '0'], true);
        }

        return $this->isNonEmptyArray($condition);
    }

    /**
     * A spread alone can expand to zero elements.
     */
    private function isNonEmptyArray(Node $source): ?bool
    {
        if ($source->getType() !== 'Expr_Array') {
            return null;
        }

        $items = $this->operands(get_object_vars($source)['items'] ?? null);
        if ($items === []) {
            return false;
        }

        return in_array(false, array_column($items, 'unpack'), true) ? true : null;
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
        $nonEmpty = $this->isNonEmptyArray($loop->expr);
        if ($nonEmpty === false || $entry['used'] || ! $entry['continues']) {
            return $entry;
        }

        $body = $loop->byRef ? $this->unbind([$loop->valueVar], $entry) : $this->write($loop->valueVar, $entry);
        if ($loop->keyVar instanceof Expr) {
            $body = $this->write($loop->keyVar, $body);
        }

        $result = $this->scan($loop->stmts, $body);

        return $nonEmpty === true ? $result : $this->join([$entry, $result]);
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
        $assignment = ParameterWriteTargets::assignment($node);

        return match (true) {
            $node->getType() === 'Expr_AssignOp_Coalesce'                                                                                    => $this->children($node, $state),
            $assignment instanceof Expr                                                                                                      => $this->assignment($assignment, $state),
            $node instanceof Node\FunctionLike                                                                                               => $this->capture($node, $state),
            $node instanceof Expr\Ternary                                                                                                    => $this->ternary($node, $state),
            $node instanceof Expr\Match_                                                                                                     => $this->matchPaths($node, $state),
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
     * Computed locations run before the right-hand value; simple locations are fetched at the write.
     *
     * @param Expr\Assign|Expr\AssignRef|Expr\AssignOp $node
     * @param State                                    $state
     *
     * @return State
     */
    private function assignment(Expr $node, array $state): array
    {
        if ($this->receiverField($node->var) !== null) {
            [$computed, $bindings] = $this->assignmentAddress($node->var);

            return $this->scan([...$computed, $node->expr, ...$bindings], $state);
        }

        $name = $node->var->getType() === self::VARIABLE
            ? ($this->operands(get_object_vars($node->var)['name'] ?? null)[0] ?? null)
            : null;
        if ($name instanceof Expr && ! ParameterRead::isVariable($node->var, $this->parameter)) {
            $operands = $this->hasFixedName($name) ? [$node->expr, $name] : [$name, $node->expr];

            return $this->scan($operands, $state);
        }

        $current = $this->scan([$node->expr], $state);

        return match ($node->getType()) {
            'Expr_AssignRef' => $this->unbind([$node->var], $current),
            'Expr_Assign'    => $this->write($node->var, $current),
            default          => $this->scan([$node->var], $current),
        };
    }

    /**
     * Separate computed dereference operands from local variables fetched by the write.
     *
     * @return array{list<Node>, list<Node>}
     */
    private function assignmentAddress(Expr $target): array
    {
        $computed = [];
        $bindings = [];
        $pending = [$target];
        while ($pending !== []) {
            $operand = array_pop($pending);
            $fields = get_object_vars($operand);
            $kind = $operand->getType();
            if ($kind === 'Expr_StaticPropertyFetch') {
                // Class lookup runs before the right side, even for a simple variable.
                array_push($computed, ...$this->operands($fields['class'] ?? null));
                array_push($pending, ...$this->operands($fields['name'] ?? null));

                continue;
            }

            $parts = match ($kind) {
                'Expr_ArrayDimFetch'        => [$fields['dim'] ?? null, $fields['var'] ?? null],
                'Expr_PropertyFetch'        => [$fields['name'] ?? null, $fields['var'] ?? null],
                default                     => null,
            };
            if ($parts !== null) {
                array_push($pending, ...$this->operands($parts));

                continue;
            }

            if ($this->hasFixedName($operand)) {
                $bindings[] = $operand;

                continue;
            }

            $computed[] = $operand;
        }

        return [$computed, $bindings];
    }

    /**
     * PHP compiles literal variable names to the same local fetch as direct variable names.
     */
    private function hasFixedName(Node $node): bool
    {
        if ($node->getType() !== self::VARIABLE) {
            return false;
        }

        $name = $this->operands(get_object_vars($node)['name'] ?? null)[0] ?? null;

        return $name === null || $name->getType() === 'Scalar_String';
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
     * @param array<array-key, Node|null> $nodes
     * @param State                       $state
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

            if ($node === null) {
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
        $kind = $node->getType();
        $loop = in_array($kind, ['Stmt_While', 'Stmt_For', 'Stmt_Do'], true);
        $result = $loop
            ? $this->loop($node, $state)
            : $this->node($node, $kind, $state);
        if (in_array($kind, ['Stmt_Return', 'Expr_Throw', 'Expr_Exit'], true)) {
            $result['continues'] = false;
        }

        if ($loop || in_array($kind, ['Stmt_Switch', 'Stmt_Foreach'], true)) {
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
     * Continue reaches the loop update or test. Break resumes after the loop.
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

            $state['alive'] = ($state['continues'] && $state['alive']) || $jumps[$target];
            $state['continues'] = true;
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
     * Short-circuit operators and coalescing assignments may skip their right operand.
     */
    private function canSkip(Node $node, string $field): bool
    {
        return $field === match ($node->getType()) {
            'Expr_BinaryOp_BooleanAnd', 'Expr_BinaryOp_BooleanOr',
            'Expr_BinaryOp_LogicalAnd', 'Expr_BinaryOp_LogicalOr', 'Expr_BinaryOp_Coalesce' => 'right',
            'Expr_AssignOp_Coalesce'                                                        => 'expr',
            default                                                                         => null,
        };
    }

    /**
     * A syntax field can hold a single node or a sequence with omitted entries.
     *
     *
     * @return list<Node>
     */
    private function operands(mixed $child): array
    {
        if (! is_array($child)) {
            return $child instanceof Node ? [$child] : [];
        }

        return array_values(array_filter($child, static fn (mixed $value): bool => $value instanceof Node));
    }

    /**
     * The receiver is evaluated before the rest of each access in a PHP dereference chain.
     */
    private function receiverField(Node $node): ?string
    {
        return match ($node->getType()) {
            'Expr_ArrayDimFetch', 'Expr_PropertyFetch', 'Expr_MethodCall', 'Expr_NullsafePropertyFetch', 'Expr_NullsafeMethodCall' => 'var',
            'Expr_StaticPropertyFetch', 'Expr_StaticCall', 'Expr_ClassConstFetch'                                                  => 'class',
            default                                                                                                                => null,
        };
    }

    /**
     * Keep each null path out of later accesses until the entire chain has been evaluated.
     *
     * @param State      $state
     * @param State|null $skipped
     *
     * @return State
     */
    private function access(Node $node, string $receiver, array $state, ?array &$skipped): array
    {
        $fields = get_object_vars($node);
        $target = $this->operands($fields[$receiver] ?? null)[0] ?? null;
        $field = $target === null ? null : $this->receiverField($target);
        $result = $target !== null && $field !== null
            ? $this->access($target, $field, $state, $skipped)
            : $this->scan([$target], $state);

        if (in_array($node->getType(), ['Expr_NullsafePropertyFetch', 'Expr_NullsafeMethodCall'], true)) {
            $skipped = $skipped === null ? $result : $this->join([$skipped, $result]);
        }

        foreach (array_diff($node->getSubNodeNames(), [$receiver]) as $field) {
            $result = $this->scan($this->operands($fields[$field] ?? null), $result);
        }

        return $result;
    }

    /**
     * Discarding a variable value still evaluates a computed name.
     *
     * @param State $state
     *
     * @return State
     */
    private function children(Node $node, array $state): array
    {
        $receiver = $this->receiverField($node);
        if ($receiver !== null) {
            $skipped = null;
            $result = $this->access($node, $receiver, $state, $skipped);

            return $skipped === null ? $result : $this->join([$skipped, $result]);
        }

        $result = $state;
        $type = $node->getType();
        $fields = get_object_vars($node);
        foreach ($node->getSubNodeNames() as $field) {
            $children = $this->operands($fields[$field] ?? null);
            if ($type === 'Stmt_Expression' && $children !== [] && $this->hasFixedName($children[0])) {
                continue;
            }

            $next = in_array($type, ['Stmt_Unset', 'Stmt_Global'], true)
                ? $this->unbind($children, $result)
                : $this->scan($children, $result);
            $result = $this->canSkip($node, $field) ? $this->join([$result, $next]) : $next;
        }

        return $result;
    }
}
