<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Structure;

use function array_key_last;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\CallableScopes;
use Cosmira\Soda\Analysis\ClassFactsExtractor;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * @phpstan-type ReceiverEvents array{writes: array<string, list<int>>, escapes: array<string, list<int>>, opaque: list<int>}
 *
 * @internal
 */
trait TellDontAskScopes
{
    use CallableScopes;

    /**
     * Reflection list detection uses the same member names as queries and commands.
     */
    private readonly TellDontAskReceiverFingerprint $fingerprint;

    /**
     * Nested variable-to-query alias maps used when resolving conditions.
     *
     * @var list<array<string, list<array{receiver: string, receiverKey: string, method: string, result?: string}>>>
     */
    private array $scopes = [];

    /**
     * The parent scope records its binding events before any closure body is visited.
     *
     * @var array<int, ReceiverEvents>
     */
    private array $captureEvents = [];

    /**
     * Associate a variable with query results in the active alias scope.
     *
     * @param list<array{receiver: string, receiverKey: string, method: string, result?: string}> $questions
     */
    private function record(string $variable, array $questions): void
    {
        $scopeIndex = array_key_last($this->scopes);

        if ($scopeIndex === null) {
            return;
        }

        $top = $this->scopes[$scopeIndex];

        if ($questions === []) {
            unset($top[$variable]);
            $this->scopes[$scopeIndex] = $top;

            return;
        }

        $top[$variable] = $questions;
        $this->scopes[$scopeIndex] = $top;
    }

    /**
     * A native parameter type only identifies the receiver until its binding changes.
     *
     * @param list<Node>               $nodes
     * @param array<string, list<int>> $writes
     */
    private function markInternalReceivers(Node\FunctionLike $owner, array $nodes, array $writes): void
    {
        $internal = [];
        foreach ($owner->getParams() as $parameter) {
            $name = $parameter->var instanceof Expr\Variable ? $parameter->var->name : null;
            $type = ClassFactsExtractor::namedType($parameter->type);
            if (is_string($name) && $type !== null && class_exists($type, false) && (new \ReflectionClass($type))->isInternal()) {
                $internal[$name] = true;
            }
        }

        $this->markVariables($nodes, array_diff_key($internal, $writes));
    }

    /**
     * Only the exact receiver expression inherits the native type.
     *
     * @param list<Node>          $nodes
     * @param array<string, true> $names
     */
    private function markVariables(array $nodes, array $names): void
    {
        foreach ($nodes as $node) {
            if (! $node instanceof Expr\Variable || ! is_string($node->name) || ! array_key_exists($node->name, $names)) {
                continue;
            }

            $node->setAttribute('sodaInternalReceiver', true);
        }
    }

    /**
     * ReflectionClass::getProperties() yields ReflectionProperty instances.
     *
     * @param array<Node>              $statements
     * @param array<string, list<int>> $writes
     */
    private function markReflectedProperties(array $statements, array $writes): void
    {
        $previous = null;
        foreach ($statements as $statement) {
            if ($statement->getType() === 'Stmt_Nop') {
                continue;
            }

            $assignment = $previous instanceof Stmt\Expression ? $previous->expr : null;
            $previous = $statement;
            if (! $statement instanceof Stmt\Foreach_ || ! $statement->valueVar instanceof Expr\Variable) {
                continue;
            }

            $name = $statement->valueVar->name;
            if (is_string($name) && count($writes[$name] ?? []) === 1 && $this->isReflectedPropertyList($statement->expr, $assignment)) {
                $this->markVariables($this->bindingNodes($statement->stmts), [$name => true]);
            }
        }
    }

    /**
     * Accept a direct call or the immediately preceding assignment to the loop input.
     */
    private function isReflectedPropertyList(Expr $source, ?Expr $assignment): bool
    {
        $assigned = $source instanceof Expr\Variable && $assignment instanceof Expr\Assign
            && $assignment->var instanceof Expr\Variable && $assignment->var->name === $source->name;
        $call = $assigned ? $assignment->expr : $source;

        return $call instanceof Expr\MethodCall && CallableIdentity::isInvocation($call)
            && $call->var instanceof Expr\New_
            && in_array(ClassFactsExtractor::namedType($call->var->class), ['reflectionclass', 'reflectionobject'], true)
            && strtolower($this->fingerprint->callName($call) ?? '') === 'getproperties';
    }

    /**
     * Assignments take effect after their right-hand side has been evaluated.
     *
     * @param array<string,list<int>> $writes
     * @param array<string,list<int>> $escapes
     * @param list<int>               $opaque
     */
    private function writtenReceiverBindings(Node $node, array &$writes, array &$escapes, array &$opaque): void
    {
        foreach ($this->bindingTargets($node) as $target) {
            $position = $node instanceof Expr ? $node->getEndFilePos() : $target->getEndFilePos();
            if ($target instanceof Expr\Variable && ! is_string($target->name)) {
                $opaque[] = $position;
            }

            $name = $this->receiverSlot($target);
            if ($name === null) {
                continue;
            }

            $this->recordBindingEvent($writes, $name, $position, $target);
            $escape = match (true) {
                $node instanceof Stmt\Foreach_                                                     => $node->expr->getEndFilePos(),
                in_array($node->getType(), ['Stmt_Global', 'Stmt_Static', 'Expr_AssignRef'], true) => $node->getEndFilePos(),
                default                                                                            => null,
            };
            if ($escape !== null) {
                $this->recordBindingEvent($escapes, $name, $escape);
            }
        }
    }

    /**
     * Dynamic execution can replace bindings without a direct assignment target.
     */
    private function hasOpaqueReceiverBindings(Node $node): bool
    {
        if (in_array($node->getType(), ['Expr_Eval', 'Expr_Include', 'Stmt_Goto'], true)) {
            return true;
        }

        return $node instanceof Expr\FuncCall && CallableIdentity::isInvocation($node) && ($node->name instanceof Expr || ClassFactsExtractor::resolvedName($node->name)->toLowerString() === 'extract');
    }

    /**
     * Every position remains available for the subsequent lexical comparison.
     *
     * @param array<string,list<int>> $events
     */
    private function recordBindingEvent(array &$events, string $name, int $position, ?Node $target = null): void
    {
        $events[$name][] = $position;
        $base = $this->indexedContainer($target);
        if ($base !== null) {
            $group = $base.'[*]';
            $events[$group][] = $position;
        }
    }

    /**
     * By-value captures retain only binding changes before the closure was created.
     *
     * @param array<string, int>       $parameters
     * @param array<string, true>|null $captures
     *
     * @return ReceiverEvents
     */
    private function capturedReceiverEvents(Node\FunctionLike $owner, array $parameters, ?array $captures): array
    {
        $key = spl_object_id($owner);
        $outer = $this->captureEvents[$key] ?? ['writes' => [], 'escapes' => [], 'opaque' => []];
        unset($this->captureEvents[$key]);

        $position = $owner->getStartFilePos();
        $preceding = static fn (int $event): bool => $event < $position;
        foreach (['writes', 'escapes'] as $kind) {
            $slots = [];
            foreach ($outer[$kind] as $slot => $events) {
                $name = substr($slot, 0, strcspn($slot, '[-'));
                if (array_key_exists($name, $parameters) || ($captures !== null && ! array_key_exists('$'.$name, $captures))) {
                    continue;
                }

                $slots[$slot] = array_values(array_filter($events, $preceding));
            }

            $outer[$kind] = $slots;
        }

        $outer['opaque'] = array_values(array_filter($outer['opaque'], $preceding));

        return $outer;
    }

    /**
     * Equal receiver inputs require the same last write and no preceding reference escape.
     *
     * @param ReceiverEvents $events
     */
    private function stampReceiverBinding(Node $node, string $name, array $events, int $initial): void
    {
        ['writes' => $writes, 'escapes' => $escapes, 'opaque' => $opaque] = $events;
        $position = $node->getStartFilePos();
        $changes = $writes[$name] ?? [];
        $references = $escapes[$name] ?? [];
        if (count($this->scopes) === 1 && $node instanceof Expr\Variable) {
            $global = 'GLOBALS['.var_export($name, true).']';
            array_push($changes, ...($writes[$global] ?? []), ...($writes['GLOBALS[]'] ?? []));
            array_push($references, ...($escapes[$global] ?? []), ...($escapes['GLOBALS[]'] ?? []));
        }

        $base = $this->indexedContainer($node);
        if ($base !== null) {
            $overlap = $base.($name === $base.'[]' ? '[*]' : '[]');
            array_push($changes, ...($writes[$overlap] ?? []));
            array_push($references, ...($escapes[$overlap] ?? []));
        }

        $unsafe = array_filter([...$opaque, ...$references], static fn (int $event): bool => $event < $position);
        $preceding = array_filter($changes, static fn (int $event): bool => $event < $position);
        $version = $name.':'.max([$initial, ...$preceding, ...$unsafe]);
        $node->setAttribute('sodaReceiverVersion', $version);
        $node->setAttribute('sodaReceiverBinding', $unsafe === [] || $name === 'this' ? $version : false);
    }
}
