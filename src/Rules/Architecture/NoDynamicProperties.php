<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\ClassFactsExtractor;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node;
use PhpParser\NodeFinder;

#[Rule(
    label: 'Dynamic properties:',
    advice: 'Declare typed state or hydrate a named value object with a stable shape.',
)]
final class NoDynamicProperties extends Check
{
    /**
     * Report each matching PHP construct at its original source position.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, Node\Attribute::class) as $node) {
            if (ClassFactsExtractor::resolvedName($node->name)->toLowerString() !== 'allowdynamicproperties') {
                continue;
            }

            yield new Violation(
                rule: $this->id(),
                file: $file->path,
                value: 1,
                threshold: 0,
                line: $node->getStartLine(),
                message: 'Dynamic properties hide object shape. Declare typed properties or hydrate a named value object.',
            );
        }
    }

    /**
     * Return the stable identifier used in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_dynamic_properties';
    }
}
