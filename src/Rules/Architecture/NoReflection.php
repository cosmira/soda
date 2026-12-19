<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\ClassFactsExtractor;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;

#[Rule(
    label: 'Reflection usage:',
    advice: 'Keep reflection close to the code that needs runtime information.',
)]
final class NoReflection extends Check
{
    /**
     * Match resolved native types even when the analyzed PHP version differs from the host.
     */
    private const REFLECTORS = [
        'reflectionclass', 'reflectionobject', 'reflectionmethod', 'reflectionfunction',
        'reflectionparameter', 'reflectionproperty', 'reflectionclassconstant', 'reflectionconstant',
        'reflectionenum', 'reflectionenumunitcase', 'reflectionenumbackedcase', 'reflectionextension',
        'reflectionzendextension', 'reflectiongenerator', 'reflectionfiber',
    ];

    /**
     * Report each matching PHP construct at its original source position.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, Expr\New_::class) as $node) {
            $type = $node->class instanceof Name ? ClassFactsExtractor::resolvedName($node->class)->toLowerString() : null;
            if (! in_array($type, self::REFLECTORS, true)) {
                continue;
            }

            yield new Violation(
                rule: $this->id(),
                file: $file->path,
                value: 1,
                threshold: 0,
                line: $node->getStartLine(),
                message: $this->message($node, $type),
            );
        }
    }

    /**
     * Operation-specific advice applies only while the reflector's use is known.
     */
    private function message(Expr\New_ $node, string $type): string
    {
        return match ($this->directOperation($node)) {
            'newinstancewithoutconstructor'                                           => 'This skips the constructor. Check which invariants the object needs before use. Prefer a factory when you own the type.',
            'getfilename'                                                             => 'Internal PHP types and functions can return false from getFileName(). Check that the caller handles it before using the path.',
            'getparameters', 'getnumberofparameters', 'getnumberofrequiredparameters' => 'Check the callable signature with optional and variadic parameters. A parameter count alone cannot show which arguments are required.',
            'getattributes'                                                           => 'Check what happens when no attributes match or a repeatable attribute appears twice.',
            default                                                                   => $this->lookup($type),
        };
    }

    /**
     * A first-class callable or indirect use does not execute an operation on the new reflector.
     */
    private function directOperation(Expr\New_ $node): ?string
    {
        $attributes = $node->getAttributes();
        if (! (($attributes['parent'] ?? null) instanceof Expr\MethodCall)
            && ! (($attributes['parent'] ?? null) instanceof Expr\NullsafeMethodCall)) {
            return null;
        }

        $call = $attributes['parent'];
        $name = $call->var === $node && CallableIdentity::isInvocation($call) ? $call->name : null;

        return $name instanceof Node\Identifier ? $name->toLowerString() : null;
    }

    /**
     * A stored reflector can support several operations. Its type tells us what to verify.
     */
    private function lookup(string $type): string
    {
        return match ($type) {
            'reflectionclass', 'reflectionobject'                           => 'Check which class can reach this lookup. A subclass may override a method or inherit different metadata than the caller expects.',
            'reflectionmethod'                                              => 'Check that the method exists on each supported version of the target class. A rename can leave a string lookup behind.',
            'reflectionfunction', 'reflectionparameter'                     => 'Check which callables this lookup accepts. Internal functions and user closures can expose different signature and source information.',
            'reflectionproperty'                                            => 'This lookup depends on a property name. Check what happens if the property is renamed, missing or uninitialized.',
            default                                                         => 'Check whether the requested metadata varies at runtime and which callers need it.',
        };
    }

    /**
     * Return the stable identifier used in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_reflection';
    }
}
