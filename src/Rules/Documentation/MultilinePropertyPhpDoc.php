<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Documentation;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\ParserException;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Property;
use PhpParser\NodeFinder;
use PhpToken;

#[Rule(
    label: 'Multiline property PHPDoc:',
    advice: 'Describe each property in a multiline PHPDoc block before any tags; tags alone do not explain its purpose.',
    severity: 'error',
    default: 1,
    comparison: 'min',
)]
final class MultilinePropertyPhpDoc extends Check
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
                foreach (($class instanceof Interface_ ? [] : $class->getProperties()) as $member) {
                    yield from $this->violations($file, $class, $member);
                }

                $constructor = $class->getMethod('__construct');
                if ($constructor !== null) {
                    yield from $this->promotedViolations($file, $class, $constructor);
                }
            }
        } catch (ParserException $parserException) {
            yield new Violation(rule: 'parse_error', file: $file->path, value: 1, threshold: 0, message: $parserException->getMessage());
        }
    }

    /**
     * Treat promoted parameters as property declarations with their own visibility.
     *
     * @throws ParserException
     *
     * @return iterable<Violation>
     */
    private function promotedViolations(FileFacts $file, ClassLike $class, ClassMethod $constructor): iterable
    {
        $comments = new MultilinePhpDocComment;
        $documented = null;
        foreach ($constructor->params as $parameter) {
            $name = $parameter->var instanceof Variable ? $parameter->var->name : null;
            if (! $parameter->isPromoted() || ! is_string($name)) {
                continue;
            }

            $visibility = $this->visibility($parameter);
            $selected = in_array($visibility, $this->visibilities, true);
            if (! $selected || $comments->isValid($parameter)) {
                continue;
            }

            $documented ??= $this->documentedParameters($constructor, $comments);
            if (array_key_exists($name, $documented)) {
                continue;
            }

            yield new Violation(
                rule: $this->id(), file: $file->path, value: 0, threshold: 1,
                class: $class->name?->toString() ?? 'anonymous@'.$class->getStartLine(),
                line: $parameter->getStartLine(),
                message: sprintf('%s property::%s must have a multiline PHPDoc comment with a description before any tags', ucfirst($visibility), $name),
            );
        }
    }

    /**
     * Index exact tag targets once per constructor.
     *
     * @throws ParserException
     *
     * @return array<string, true>
     */
    private function documentedParameters(ClassMethod $constructor, MultilinePhpDocComment $comments): array
    {
        if (! $comments->isValid($constructor)) {
            return [];
        }

        $comment = $constructor->getDocComment()?->getText() ?? '';
        $comment = preg_replace('/^\h*\*\h?/m', '', str_replace(["\r\n", "\r"], "\n", $comment)) ?? $this->failDocblock();

        $pattern = <<<'REGEX'
            #^\h*
            (?:
                (?<fence>(?<marker>[`~])\k<marker>{2,}+)[^\n]*(?:\n|\z)
                .*?(?:^\h*\k<fence>\k<marker>*\h*$|\z)
                (*SKIP)(*F)
            |
                @(?:phpstan-|psalm-)?param(?=[\h\n])\h*
                (?<annotation>.+?)(?=^\h*(?:@[a-zA-Z]|`{3,}|~{3,})|\z)
            )
            #msx
            REGEX;
        if (preg_match_all($pattern, $comment, $tags, PREG_SET_ORDER) === false) {
            $this->failDocblock();
        }

        $names = [];
        foreach (array_column($tags, 'annotation') as $tag) {
            $hasType = preg_match('/^(?:\??[a-zA-Z_\x80-\xff\\\\]|-?[0-9]|[\'"(]|\$this\b)/', ltrim($tag));
            if ($hasType === false) {
                $this->failDocblock();
            }

            $name = $hasType === 1 ? $this->annotationTarget($tag) : null;
            if ($name !== null) {
                $names[$name] = true;
            }
        }

        return $names;
    }

    /**
     * Quoted keys and callable parameters cannot supply the promoted field's tag target.
     *
     * @throws ParserException
     */
    private function annotationTarget(string $annotation): ?string
    {
        $typeSource = preg_replace('/\'(?:[^\'\\\\]++|\\\\.)*+\'|"(?:[^"\\\\]++|\\\\.)*+"/s', "'literal'", $annotation) ?? $this->failDocblock();
        $depth = 0;
        foreach (PhpToken::tokenize('<?php '.$typeSource) as $token) {
            if ($token->id === T_VARIABLE && $depth === 0 && $token->text !== '$this') {
                return substr($token->text, 1);
            }

            $depth += match ($token->text) {
                '<', '(', '[', '{'       => 1,
                '>', '>>', ')', ']', '}' => -strlen($token->text),
                default                  => 0,
            };
            if ($depth < 0) {
                return null;
            }
        }

        return null;
    }

    /**
     * Capture the error before another pattern can overwrite it.
     *
     * @throws ParserException
     */
    private function failDocblock(): never
    {
        throw new ParserException('Cannot parse PHPDoc: '.preg_last_error_msg());
    }

    /**
     * Report each declared name, preserving shared property and constant locations.
     *
     * @throws ParserException
     *
     * @return iterable<Violation>
     */
    private function violations(FileFacts $file, ClassLike $class, Property $member): iterable
    {
        $visibility = $this->visibility($member);
        $isSelected = in_array($visibility, $this->visibilities, true);
        if (! $isSelected || (new MultilinePhpDocComment)->isValid($member)) {
            return;
        }

        foreach ($member->props as $item) {
            $name = $item->name->toString();
            yield new Violation(
                rule: $this->id(),
                file: $file->path,
                value: 0,
                threshold: 1,
                class: $class->name?->toString() ?? 'anonymous@'.$class->getStartLine(),
                line: $member->getStartLine(),
                message: sprintf('%s property::%s must have a multiline PHPDoc comment with a description before any tags', ucfirst($visibility), $name),
            );
        }
    }

    /**
     * Return the explicit visibility shared by methods, properties and constants.
     */
    private function visibility(Property|Param $member): string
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
        return 'multiline_property_phpdoc';
    }
}
