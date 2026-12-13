<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;

#[Rule(
    label: 'Reflection usage:',
    advice: 'Prefer factories for known types and isolate runtime metadata discovery.',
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
            if (! $node->class instanceof Name || ! in_array($node->class->toLowerString(), self::REFLECTORS, true)) {
                continue;
            }

            yield new Violation(
                rule: $this->id(),
                file: $file->path,
                value: 1,
                threshold: 0,
                line: $node->getStartLine(),
                message: 'This code creates a native reflector. Prefer a factory for known types. If the task requires runtime metadata, keep reflection at the discovery boundary.',
            );
        }
    }

    /**
     * Return the stable identifier used in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_reflection';
    }
}
