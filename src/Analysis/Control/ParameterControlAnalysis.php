<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Control;

use Cosmira\Soda\Analysis\Usage\AssignmentSyntax;
use Cosmira\Soda\Analysis\Usage\ParameterWriteTargets;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Tracks parameter aliases and dispatch to distinct operations.
 *
 * @phpstan-type Origins array<string, array<int, string>>
 */
final class ParameterControlAnalysis
{
    use RecognizesModeParameters;

    /**
     * Mode-selection locations grouped by incoming parameter.
     *
     * @var array<string, non-empty-list<int>>
     */
    private array $findings = [];

    /**
     * Only a declared boolean distinguishes a flag from a truthiness check on input data.
     *
     * @var list<string>
     */
    private array $booleanInputs = [];

    /**
     * PHPUnit supplies the scenario, while explicit dispatch remains visible.
     */
    private bool $parameterizedTest = false;

    /**
     * Return parameter names and the dispatch source lines, keeping each callable isolated.
     *
     * @return array{modes: array<string, non-empty-list<int>>, flags: list<string>}
     */
    public function analyze(Node\FunctionLike $callable): array
    {
        $this->findings = [];
        $this->booleanInputs = [];
        $this->parameterizedTest = $this->isParameterizedTest($callable);
        $origins = [];
        foreach ($callable->getParams() as $parameter) {
            if (! $parameter->var instanceof Expr\Variable || ! is_string($parameter->var->name)) {
                continue;
            }

            $name = $parameter->var->name;
            $origins[$name] = [$name];
            if (! $parameter->variadic && $this->isBooleanInput($callable, $parameter->type)) {
                $this->booleanInputs[] = $name;
            }
        }

        $body = $callable->getType() === 'PropertyHook'
            ? $this->operands(get_object_vars($callable)['body'] ?? null)
            : ($callable->getStmts() ?? []);
        $this->scan($body, $origins);

        return ['modes' => $this->findings, 'flags' => $this->booleanInputs];
    }

    /**
     * Sequential assignments replace aliases; branches conservatively merge possible origins.
     *
     * @param Node[]  $nodes
     * @param Origins $origins
     *
     * @return Origins|null
     */
    private function scan(array $nodes, array $origins): ?array
    {
        $current = $origins;
        foreach ($nodes as $node) {
            if ($node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike) {
                continue;
            }

            // Choosing which exception to throw explains a failure. Its arguments can still dispatch work.
            if (! $node->getAttribute('parent') instanceof Expr\Throw_) {
                $this->record($node, $current);
            }

            $current = $this->nextOrigins($node, $current);

            if ($current === null || $this->isTerminating($node)) {
                return null;
            }

        }

        return $current;
    }

    /**
     * A callback receives its arguments from a caller that can require a fixed signature.
     */
    private function isBooleanInput(Node\FunctionLike $callable, ?Node $type): bool
    {
        return in_array($callable->getType(), ['Stmt_ClassMethod', 'Stmt_Function'], true)
            && $type instanceof Node\Identifier
            && $type->toLowerString() === 'bool';
    }

    /**
     * Keep each parameter's dispatch sites together, including direct aliases.
     *
     * @param Origins $origins
     */
    private function record(Node $node, array $origins): void
    {
        $dispatch = (new LiteralDispatch)->of($node);
        $parameters = $dispatch === null
            ? $this->booleanModes($node, $origins, $this->parameterizedTest ? [] : $this->booleanInputs)
            : $this->literalModes($dispatch, $origins);

        foreach ($parameters as $parameter) {
            $lines = $this->findings[$parameter] ?? [];
            $lines[] = $node->getStartLine();
            $this->findings[$parameter] = $lines;
        }
    }

    /**
     * Join aliases from conditional child paths without claiming a definite branch outcome.
     *
     * @param Origins $origins
     *
     * @return Origins|null
     */
    private function branches(Node $node, array $origins): ?array
    {
        if ($node instanceof Stmt\If_) {
            return $this->conditionalOrigins($node, $origins);
        }

        if ($node instanceof Stmt\TryCatch && ! $node->finally instanceof Node) {
            return $this->tryOrigins($node, $origins);
        }

        if ($this->hasOrderedIteration($node)) {
            return $this->iterationOrigins($node, $origins);
        }

        $current = $origins;
        $fields = get_object_vars($node);
        foreach ($node->getSubNodeNames() as $field) {
            $branch = $this->scan($this->operands($fields[$field] ?? null), $current);
            if ($branch === null || $branch === $current) {
                continue;
            }

            $current = AssignmentSyntax::hasSequentialChildren($node)
                ? $branch
                : $this->joinedOrigins([$current, $branch]);
        }

        return $current;
    }

    /**
     * Only direct aliases retain an input identity; computed discriminators are separate values.
     *
     * @param Origins $origins
     *
     * @return array<int, string>
     */
    private function origins(Node $expression, array $origins): array
    {
        $name = $this->variableName($expression);

        return $name === null ? [] : ($origins[$name] ?? []);
    }

    /**
     * A direct or literally named variable has one binding. Destructuring is not an alias.
     */
    private function variableName(Node $node): ?string
    {
        $name = $node instanceof Expr\Variable ? array_key_first(ParameterWriteTargets::bindings($node)) : null;

        return is_string($name) ? $name : null;
    }

    /**
     * Assignment right-hand sides run before their target binding is replaced.
     *
     * @param Origins $origins
     *
     * @return Origins|null
     */
    private function nextOrigins(Node $node, array $origins): ?array
    {
        if ($node instanceof Stmt\Foreach_) {
            return $this->loopOrigins($node, $origins);
        }

        $assignment = $this->expression($node);
        $name = $assignment instanceof Expr\Assign ? $this->variableName($assignment->var) : null;
        if (! $assignment instanceof Expr\Assign || $name === null) {
            $current = $this->branches($node, $origins);
            if ($current === null) {
                return null;
            }

            if ($assignment instanceof Expr\Assign || in_array($node->getType(), ['Stmt_Unset', 'Stmt_Global'], true)) {
                return $this->withoutBindings($assignment ?? $node, $current);
            }

            $target = AssignmentSyntax::computedTarget($assignment);
            if ($target !== null) {
                unset($current[$target]);
            }

            return $current;
        }

        $current = $this->scan([$assignment->expr], $origins);
        if ($current === null) {
            return null;
        }

        $current[$name] = $this->aliasOrigins($assignment->expr, $current, $this->booleanInputs);

        return $current;
    }

    /**
     * A while condition is a single expression. A for condition is a list.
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
     * A nested jump or goto in a do loop can bypass assignments, so preserve the possible incoming bindings.
     */
    private function hasOrderedIteration(Node $node): bool
    {
        if ($node->getType() !== 'Stmt_Do') {
            return in_array($node->getType(), ['Stmt_For', 'Stmt_While'], true);
        }

        $jumps = ['Stmt_Break', 'Stmt_Continue'];
        $statements = $this->operands(get_object_vars($node)['stmts'] ?? null);
        $nested = array_filter($statements, static fn (Node $statement): bool => ! in_array($statement->getType(), $jumps, true));

        $jumps[] = 'Stmt_Goto';

        return ! (new NodeFinder)->findFirst($nested, static fn (Node $child): bool => in_array($child->getType(), $jumps, true)) instanceof Node;
    }

    /**
     * A do loop runs its body before the first condition. Later passes can introduce new aliases.
     *
     * @param Origins $origins
     *
     * @return Origins|null
     */
    private function iterationOrigins(Node $node, array $origins): ?array
    {
        $fields = get_object_vars($node);
        $isFor = $node->getType() === 'Stmt_For';
        $init = $isFor ? $this->operands($fields['init'] ?? null) : [];
        $updates = $isFor ? $this->operands($fields['loop'] ?? null) : [];
        $conditions = $this->operands($fields['cond'] ?? null);
        $isDo = $node->getType() === 'Stmt_Do';
        $entry = $isDo ? $origins : $this->scan([...$init, ...$conditions], $origins);
        $pass = [];
        foreach ($this->operands($fields['stmts'] ?? null) as $statement) {
            if ($statement->getType() === 'Stmt_Break') {
                if ($entry === null) {
                    return null;
                }

                $beforeBreak = $this->scan($pass, $entry);

                return $isDo ? $beforeBreak : $this->joinedOrigins([$entry, $beforeBreak]);
            }

            if ($statement->getType() === 'Stmt_Continue') {
                break;
            }

            $pass[] = $statement;
        }

        $pass = [...$pass, ...$updates, ...$conditions];
        $firstExit = $isDo ? $this->scan($pass, $origins) : $entry;

        return $this->repeatedOrigins($pass, $firstExit);
    }

    /**
     * A later pass matters only when another binding can carry an input into it.
     *
     * @param list<Node>   $pass
     * @param Origins|null $entry
     *
     * @return Origins|null
     */
    private function repeatedOrigins(array $pass, ?array $entry): ?array
    {
        $current = $entry;
        while ($current !== null) {
            $next = $this->joinedOrigins([$current, $this->scan($pass, $current)]);
            if ($next === $current) {
                return $current;
            }

            $current = $next;
        }

        return null;
    }

    /**
     * The body sees new bindings, while an empty iterable preserves the old ones.
     *
     * @param Origins $origins
     *
     * @return Origins|null
     */
    private function loopOrigins(Stmt\Foreach_ $node, array $origins): ?array
    {
        $entry = $this->scan([$node->expr], $origins);
        if ($entry === null) {
            return null;
        }

        return $this->joinedOrigins([$entry, $this->scan($node->stmts, $this->withoutBindings($node, $entry))]);
    }

    /**
     * Only paths reaching the next statement can donate an input identity to it.
     *
     * @param Origins $origins
     *
     * @return Origins|null
     */
    private function conditionalOrigins(Stmt\If_ $conditional, array $origins): ?array
    {
        $remaining = $this->scan([$conditional->cond], $origins);
        if ($remaining === null) {
            return null;
        }

        $paths = [$this->scan($conditional->stmts, $remaining)];
        foreach ($conditional->elseifs as $elseif) {
            $remaining = $this->scan([$elseif->cond], $remaining);
            if ($remaining === null) {
                return $this->conditionalJoin($conditional, $paths, $origins);
            }

            $paths[] = $this->scan($elseif->stmts, $remaining);
        }

        $paths[] = $conditional->else instanceof Node ? $this->scan($conditional->else->stmts, $remaining) : $remaining;

        return $this->conditionalJoin($conditional, $paths, $origins);
    }

    /**
     * A variable condition may carry control dependence even after its direct alias was replaced.
     *
     * @param list<Origins|null> $paths
     * @param Origins            $origins
     *
     * @return Origins|null
     */
    private function conditionalJoin(Stmt\If_ $conditional, array $paths, array $origins): ?array
    {
        $joined = $this->joinedOrigins($paths);
        if (count(array_filter($paths, is_array(...))) < 2) {
            return $joined;
        }

        $conditions = [$conditional->cond];
        foreach ($conditional->elseifs as $elseif) {
            $conditions[] = $elseif->cond;
        }

        $inputs = $this->conditionInputs($conditions, $origins);
        if ($inputs === []) {
            return $joined;
        }

        foreach ($origins as $name => $sources) {
            $influences = $inputs === null ? $sources : array_intersect($sources, $inputs);
            $origins[$name] = $this->hasUniformFinalLiteral($conditional, $paths, $name) ? [] : $influences;
        }

        return $this->joinedOrigins([$origins, $joined]);
    }

    /**
     * A computed discriminator may still depend on the input. Only direct bindings prove independence.
     *
     * @param list<Expr> $conditions
     * @param Origins    $origins
     *
     * @return list<string>|null
     */
    private function conditionInputs(array $conditions, array $origins): ?array
    {
        $inputs = [];
        $variables = (new NodeFinder)->find($conditions, static fn (Node $node): bool => $node instanceof Expr\Variable || $node instanceof Node\FunctionLike);

        foreach ($variables as $node) {
            $sources = $this->origins($node, $origins);
            if ($sources === []) {
                return null;
            }

            array_push($inputs, ...$sources);
        }

        return $inputs;
    }

    /**
     * The same final literal on every reaching arm is independent of which condition selected it.
     *
     * @param list<Origins|null> $paths
     */
    private function hasUniformFinalLiteral(Stmt\If_ $conditional, array $paths, string $name): bool
    {
        $bodies = [$conditional->stmts];
        foreach ($conditional->elseifs as $elseif) {
            $bodies[] = $elseif->stmts;
        }

        $bodies[] = $conditional->else->stmts ?? [];
        $values = [];
        foreach ($bodies as $index => $body) {
            if (($paths[$index] ?? null) === null) {
                continue;
            }

            $assignment = $this->expression(array_pop($body));
            $value = (new LiteralDispatch)->literal(AssignmentSyntax::assignedScalar($assignment, $name));
            if ($value === null) {
                return false;
            }

            $values[$value] = true;
        }

        return count($values) === 1;
    }

    /**
     * Replacing a local leaves aliases copied before the write intact.
     *
     * @param Origins $origins
     *
     * @return Origins
     */
    private function withoutBindings(Node $node, array $origins): array
    {
        $current = $origins;
        foreach (ParameterWriteTargets::from($node) as $target) {
            $current = array_diff_key($current, ParameterWriteTargets::bindings($target));
        }

        return $current;
    }

    /**
     * Missing alternatives contribute their unchanged path; exhausted paths contribute nothing.
     *
     * @param list<Origins|null> $paths
     *
     * @return ($paths is array{Origins, Origins|null} ? Origins : Origins|null)
     */
    private function joinedOrigins(array $paths): ?array
    {
        $origins = null;
        foreach ($paths as $path) {
            if ($path === null) {
                continue;
            }

            $origins ??= [];
            foreach ($path as $name => $sources) {
                $origins[$name] = array_values(array_unique([...($origins[$name] ?? []), ...$sources]));
            }
        }

        return $origins;
    }

    /**
     * A failure can precede a write. Only handlers that continue can preserve the old value.
     *
     * @param Origins $origins
     *
     * @return Origins|null
     */
    private function tryOrigins(Stmt\TryCatch $node, array $origins): ?array
    {
        $success = $this->scan($node->stmts, $origins);
        $failure = $this->joinedOrigins([$origins, $success]);
        $paths = [$success];

        foreach ($node->catches as $catch) {
            $paths[] = $this->scan($catch->stmts, $this->withoutBindings($catch, $failure));
        }

        return $this->joinedOrigins($paths);
    }
}
