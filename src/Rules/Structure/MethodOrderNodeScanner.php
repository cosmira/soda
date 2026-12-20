<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Structure;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\Complexity\StatementLists;
use Cosmira\Soda\Analysis\FileFacts;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

final readonly class MethodOrderNodeScanner
{
    /**
     * Analyze each declaration independently of its surrounding lexical scope.
     *
     * @return list<MethodOrderClassAnalysis>
     */
    public function scan(FileFacts $file): array
    {
        $out = [];
        foreach ($this->nodes($file->nodes) as $node) {
            if (! $node instanceof Stmt\ClassLike) {
                continue;
            }

            $out[] = $this->analyseClass($node);
        }

        return $out;
    }

    /**
     * Restrict order constraints to private helpers with one unambiguous caller.
     */
    private function analyseClass(Stmt\ClassLike $class): MethodOrderClassAnalysis
    {
        $sequences = [];
        $private = [];
        foreach ($class->getMethods() as $method) {
            $name = $method->name->toLowerString();
            if ($method->isPrivate() && ! $method->isAbstract()) {
                $private[$name] = true;
            }

            $sequences[] = [$method, $name, $this->sequence($method)];
        }

        $owners = $this->owners($class, $sequences);
        $analysis = [];
        foreach ($sequences as [$method, $name, $sequence]) {
            $calls = $this->exclusiveCalls($sequence, $owners, $private, $name);
            $analysis[] = new MethodOrderMethod($method->name->toString(), $name, $method->getStartLine(), $calls);
        }

        return new MethodOrderClassAnalysis($class->name?->toString() ?? 'anonymous@'.$class->getStartLine(), $analysis);
    }

    /**
     * Count indirect uses too; unresolved calls cannot establish exclusive ownership.
     *
     * @param list<array{Stmt\ClassMethod, string, array<int, string>}> $sequences
     *
     * @return array<string, string|false>
     */
    private function owners(Stmt\ClassLike $class, array $sequences): array
    {
        $bodies = [];
        $direct = [];
        foreach ($sequences as [$method, $name, $sequence]) {
            array_push($bodies, ...($method->stmts ?? []));
            foreach (array_keys($sequence) as $call) {
                $direct[$call] = $name;
            }
        }

        $members = [...$class->getProperties(), ...($class->getMethod('__construct')->params ?? [])];
        foreach ($members as $member) {
            array_push($bodies, ...($member->hooks ?? []));
        }

        $owners = [];
        foreach ($this->possibleCalls($bodies) as $call) {
            if ($call instanceof Expr\Array_ || $call->name instanceof Expr) {
                return [];
            }

            $target = $call->name->toLowerString();
            $caller = $direct[spl_object_id($call)] ?? false;
            $owners[$target] = ($owners[$target] ?? $caller) === $caller ? $caller : false;
        }

        return $owners;
    }

    /**
     * Include callback arrays and calls inside deferred bodies.
     *
     * @param list<Node> $bodies
     *
     * @return iterable<Expr\Array_|Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall>
     */
    private function possibleCalls(array $bodies): iterable
    {
        $separateScope = static fn (Node $node): bool => $node instanceof Stmt\ClassLike || $node->getType() === 'Stmt_Function';
        foreach ($this->nodes($bodies, $separateScope) as $call) {
            if (! $call instanceof Expr\Array_ && ! $call instanceof Expr\MethodCall
                && ! $call instanceof Expr\NullsafeMethodCall && ! $call instanceof Expr\StaticCall) {
                continue;
            }

            yield $call;
        }
    }

    /**
     * Traverse parser children in source order without following attached parent links.
     *
     * @param array<Node>                 $nodes
     * @param (callable(Node): bool)|null $prune
     *
     * @return iterable<Node>
     */
    private function nodes(array $nodes, ?callable $prune = null): iterable
    {
        foreach ($nodes as $node) {
            yield $node;
            if ($prune !== null && $prune($node)) {
                continue;
            }

            $keys = array_fill_keys($node->getSubNodeNames(), null);
            $fields = array_replace($keys, array_intersect_key(get_object_vars($node), $keys));
            $groups = array_map(
                static fn (mixed $value): array => array_filter(is_array($value) ? $value : [$value], static fn (mixed $child): bool => $child instanceof Node),
                $fields,
            );

            foreach ($groups as $children) {
                yield from $this->nodes($children, $prune);
            }
        }
    }

    /**
     * Read only direct expression statements in a straight-line caller.
     *
     * @return array<int, string> Targets indexed by call node identity.
     */
    private function sequence(Stmt\ClassMethod $method): array
    {
        $calls = [];
        foreach (StatementLists::executable($method->stmts ?? []) as $statement) {
            if (! $statement instanceof Stmt\Expression) {
                return [];
            }

            if (StatementLists::isExit($statement)) {
                break;
            }

            $expression = $statement->expr;
            $direct = $expression instanceof Expr\MethodCall || $expression instanceof Expr\StaticCall;
            $target = $direct && CallableIdentity::isInvocation($expression) ? $this->target($expression) : null;
            if ($target !== null) {
                $calls[spl_object_id($expression)] = $target;
            }
        }

        return $calls;
    }

    /**
     * Preserve only helpers whose ownership is established by the complete class.
     *
     * @param array<int, string>          $sequence
     * @param array<string, string|false> $owners
     * @param array<string, true>         $private
     *
     * @return list<string>
     */
    private function exclusiveCalls(array $sequence, array $owners, array $private, string $caller): array
    {
        $calls = [];
        foreach ($sequence as $target) {
            if ($target === $caller || ! array_key_exists($target, $private) || ($owners[$target] ?? false) !== $caller) {
                continue;
            }

            $calls[] = $target;
        }

        return $calls;
    }

    /**
     * Resolve case-insensitive lexical calls without guessing dynamic receivers.
     */
    private function target(Expr\MethodCall|Expr\StaticCall $call): ?string
    {
        if ($call->name instanceof Expr) {
            return null;
        }

        $local = $call instanceof Expr\MethodCall
            ? $call->var instanceof Expr\Variable && $call->var->name === 'this'
            : ! $call->class instanceof Expr && $call->class->toLowerString() === 'self';

        return $local ? strtolower($call->name->toString()) : null;
    }
}
