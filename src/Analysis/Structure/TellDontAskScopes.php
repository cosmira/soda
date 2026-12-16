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
            if ($node instanceof Expr\Variable && is_string($node->name) && isset($names[$node->name])) {
                $node->setAttribute('sodaInternalReceiver', true);
            }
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
        if ($source instanceof Expr\Variable && $assignment instanceof Expr\Assign
            && $assignment->var instanceof Expr\Variable && $assignment->var->name === $source->name) {
            return $this->isReflectionCall($assignment->expr);
        }

        return $this->isReflectionCall($source);
    }

    /**
     * A project class with a getProperties method can expose its own domain objects.
     */
    private function isReflectionCall(Expr $source): bool
    {
        return $source instanceof Expr\MethodCall && CallableIdentity::isInvocation($source)
            && $source->var instanceof Expr\New_
            && in_array(ClassFactsExtractor::namedType($source->var->class), ['reflectionclass', 'reflectionobject'], true)
            && strtolower($this->fingerprint->callName($source) ?? '') === 'getproperties';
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
            if ($name !== null) {
                $this->recordBindingEvent($writes, $name, $position, $target);
                $this->unstableReceiverBinding($node, $name, $escapes);
            }
        }
    }

    /**
     * Loop targets and reference-bound names cannot establish an unchanged input value.
     *
     * @param array<string,list<int>> $escapes
     */
    private function unstableReceiverBinding(Node $node, string $name, array &$escapes): void
    {
        if ($node instanceof Stmt\Foreach_) {
            // A loop target can have different values on separate iterations of the same syntax.
            $this->recordBindingEvent($escapes, $name, $node->expr->getEndFilePos());

            return;
        }

        if (in_array($node->getType(), ['Stmt_Global', 'Stmt_Static', 'Expr_AssignRef'], true)) {
            $this->recordBindingEvent($escapes, $name, $node->getEndFilePos());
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

        return $node instanceof Expr\FuncCall && CallableIdentity::isInvocation($node) && ($node->name instanceof Expr || $node->name->toLowerString() === 'extract');
    }

    /**
     * Every position remains available for the subsequent lexical comparison.
     *
     * @param array<string,list<int>> $events
     */
    private function recordBindingEvent(array &$events, string $name, int $position, ?Node $target = null): void
    {
        $events[$name] = [...($events[$name] ?? []), $position];
        $base = $this->indexedContainer($target);
        if ($base !== null) {
            $group = $base.'[*]';
            $events[$group] = [...($events[$group] ?? []), $position];
        }
    }

    /**
     * Equal receiver inputs require the same last write and no preceding reference escape.
     *
     * @param array{writes: array<string,list<int>>, escapes: array<string,list<int>>, opaque: list<int>} $events
     */
    private function stampReceiverBinding(Node $node, string $name, array $events): void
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
        $version = $name.':'.max([-1, ...$preceding, ...$unsafe]);
        $node->setAttribute('sodaReceiverVersion', $version);
        $node->setAttribute('sodaReceiverBinding', $unsafe === [] || $name === 'this' ? $version : false);
    }
}
