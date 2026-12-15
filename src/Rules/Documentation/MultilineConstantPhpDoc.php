<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Documentation;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\ParserException;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;

#[Rule(
    label: 'Multiline constant PHPDoc:',
    advice: 'Describe each constant in a multiline PHPDoc block before any tags; tags alone do not explain its purpose.',
    severity: 'error',
    default: 1,
    comparison: 'min',
)]
final class MultilineConstantPhpDoc extends Check
{
    /**
     * Select the member visibilities that require written documentation.
     *
     * @param list<'public'|'protected'|'private'> $visibilities
     */
    public function __construct(private readonly array $visibilities = ['public']) {}

    /**
     * Produce diagnostics directly from the declaration that needs documentation.
     *
     * @return iterable<Violation>
     */
    public function checkFile(FileFacts $file): iterable
    {
        try {
            foreach ((new NodeFinder)->findInstanceOf($file->nodes, ClassLike::class) as $class) {
                foreach ($class->getConstants() as $member) {
                    yield from $this->violations($file, $class, $member);
                }
            }
        } catch (ParserException $parserException) {
            yield new Violation(rule: 'parse_error', file: $file->path, value: 1, threshold: 0, message: $parserException->getMessage());
        }
    }

    /**
     * Report each declared name, preserving shared property and constant locations.
     *
     * @throws ParserException
     *
     * @return iterable<Violation>
     */
    private function violations(FileFacts $file, ClassLike $class, ClassConst $member): iterable
    {
        $visibility = $this->visibility($member);
        $isSelected = in_array($visibility, $this->visibilities, true);
        if (! $isSelected || (new MultilinePhpDocComment)->isValid($member)) {
            return;
        }

        foreach ($member->consts as $item) {
            $name = $item->name->toString();
            yield new Violation(
                rule: $this->id(),
                file: $file->path,
                value: 0,
                threshold: 1,
                class: $class->name?->toString() ?? 'anonymous@'.$class->getStartLine(),
                line: $member->getStartLine(),
                message: sprintf('%s constant::%s must have a multiline PHPDoc comment with a description before any tags', ucfirst($visibility), $name),
            );
        }
    }

    /**
     * Return the explicit visibility shared by methods, properties and constants.
     */
    private function visibility(ClassConst $member): string
    {
        if ($member->isProtected()) {
            return 'protected';
        }

        return $member->isPrivate() ? 'private' : 'public';
    }

    /**
     * Identify this rule in reports.
     */
    public function id(): string
    {
        return 'multiline_constant_phpdoc';
    }
}
