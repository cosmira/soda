<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\ClassFactsExtractor;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;

#[Rule(
    label: 'Closure rebinding:',
    advice: 'Pass an explicit collaborator instead of changing a closure scope at runtime.',
)]
final class NoClosureRebinding extends Check
{
    /**
     * Report each matching PHP construct at its original source position.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, Expr\CallLike::class) as $node) {
            if (! $this->isClosureRebinding($node)) {
                continue;
            }

            yield new Violation(
                rule: $this->id(),
                file: $file->path,
                value: 1,
                threshold: 0,
                line: $node->getStartLine(),
                message: 'Closure rebinding bypasses visible scope and ownership. Use an explicit collaborator contract.',
            );
        }
    }

    /**
     * Determine whether closure rebinding applies to the supplied input.
     */
    private function isClosureRebinding(Expr\CallLike $node): bool
    {
        if (! CallableIdentity::isInvocation($node)) {
            return false;
        }

        if ($node instanceof Expr\StaticCall) {
            return $this->isClosureMethod($node, 'bind');
        }

        if (! $node instanceof Expr\MethodCall && ! $node instanceof Expr\NullsafeMethodCall) {
            return false;
        }

        return match ($this->methodName($node->name)) {
            'bindto' => true,
            'call'   => $this->isClosure($node->var),
            default  => false,
        };
    }

    /**
     * An arbitrary service can also expose call(). Only direct closure expressions prove rebinding.
     */
    private function isClosure(Expr $receiver): bool
    {
        if ($receiver instanceof Expr\CallLike && ! CallableIdentity::isInvocation($receiver)) {
            return true;
        }

        return in_array($receiver->getType(), ['Expr_Closure', 'Expr_ArrowFunction'], true)
            || ($receiver instanceof Expr\StaticCall && $this->isClosureMethod($receiver, 'fromcallable'));
    }

    /**
     * Name resolution distinguishes native Closure imports from namespaced lookalikes.
     */
    private function isClosureMethod(Expr\StaticCall $call, string $method): bool
    {
        return ClassFactsExtractor::namedType($call->class) === 'closure'
            && $this->methodName($call->name) === $method;
    }

    /**
     * Braced string literals also fix the method name at parse time.
     */
    private function methodName(Identifier|Expr $name): ?string
    {
        return match (true) {
            $name instanceof Identifier          => $name->toLowerString(),
            $name instanceof String_             => strtolower($name->value),
            default                              => null,
        };
    }

    /**
     * Return the stable identifier used in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_closure_rebinding';
    }
}
