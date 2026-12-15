<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

#[Rule(
    label: 'Forwarding arrow functions:',
    advice: 'Pass the private method directly when the consumer calls it positionally.',
)]
final class PreferFirstClassCallable extends Check
{
    /**
     * Identify the rule in configuration and reports.
     */
    public function id(): string
    {
        return 'prefer_first_class_callable';
    }

    /**
     * Forwarding arrow functions.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        $finder = new NodeFinder;
        foreach ($finder->findInstanceOf($file->nodes, Stmt\ClassLike::class) as $class) {
            foreach ($class->getMethods() as $method) {
                if ($method->isStatic() || $finder->findFirstInstanceOf($method, Stmt\ClassLike::class) instanceof Node) {
                    continue;
                }

                yield from $this->callbacks($file, $class, $method);
            }
        }
    }

    /**
     * Restrict suggestions to callbacks passed as arguments in the declaring class.
     *
     * @return iterable<Violation>
     */
    private function callbacks(FileFacts $file, Stmt\ClassLike $class, Stmt\ClassMethod $method): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($method, Node\Arg::class) as $argument) {
            $arrow = $argument->value;
            if (! $arrow instanceof Expr\ArrowFunction || ! $arrow->expr instanceof Expr\MethodCall) {
                continue;
            }

            $call = $arrow->expr;
            if (! $call->var instanceof Expr\Variable || $call->var->name !== 'this' || ! $call->name instanceof Node\Identifier) {
                continue;
            }

            $target = $class->getMethod($call->name->toString());
            if (! $target instanceof Stmt\ClassMethod || ! $this->isForwarder($arrow, $call, $target, $file->source)) {
                continue;
            }

            yield new Violation(
                rule: $this->id(), file: $file->path, value: 1, threshold: 0,
                line: $arrow->getStartLine(),
                message: sprintf('For positional callbacks, pass $this->%s(...) directly.', $call->name),
            );
        }
    }

    /**
     * A wrapper can adapt argument defaults, references, or the return contract.
     */
    private function isForwarder(Expr\ArrowFunction $arrow, Expr\MethodCall $call, Stmt\ClassMethod $target, string $source): bool
    {
        if (! $target->isPrivate() || $target->isStatic() || $arrow->static || $arrow->attrGroups !== []) {
            return false;
        }

        if ($arrow->byRef || $target->byRef || ! $this->doesForwardInput($arrow, $call, $target)) {
            return false;
        }

        return $this->hasSameType($arrow->params[0]->type, $target->params[0]->type, $source)
            && $this->hasSameType($arrow->returnType, $target->returnType, $source);
    }

    /**
     * Only a single unchanged positional argument can replace this adapter.
     */
    private function doesForwardInput(Expr\ArrowFunction $arrow, Expr\MethodCall $call, Stmt\ClassMethod $target): bool
    {
        if ($call->isFirstClassCallable() || count($arrow->params) !== 1 || count($target->params) !== 1 || count($call->args) !== 1) {
            return false;
        }

        $input = $arrow->params[0];

        return $this->isPlainParameter($input) && $this->isPlainParameter($target->params[0])
            && $this->isDirectArgument($call->getArgs()[0], $input);
    }

    /**
     * Named and unpacked arguments can change binding at the target.
     */
    private function isDirectArgument(Node\Arg $argument, Node\Param $input): bool
    {
        return ! $argument->name instanceof Node\Identifier && ! $argument->unpack && ! $argument->byRef
            && $argument->value instanceof Expr\Variable && $input->var->name === $argument->value->name;
    }

    /**
     * Parameter attributes and defaults belong to the wrapper signature.
     */
    private function isPlainParameter(Node\Param $parameter): bool
    {
        return ! $parameter->byRef && ! $parameter->variadic && ! $parameter->default instanceof Node && $parameter->attrGroups === [];
    }

    /**
     * Both declarations share a lexical scope, including imports and type aliases.
     */
    private function hasSameType(?Node $left, ?Node $right, string $source): bool
    {
        if (! $left instanceof Node || ! $right instanceof Node) {
            return $left === $right;
        }

        return substr($source, $left->getStartFilePos(), $left->getEndFilePos() - $left->getStartFilePos() + 1)
            === substr($source, $right->getStartFilePos(), $right->getEndFilePos() - $right->getStartFilePos() + 1);
    }
}
