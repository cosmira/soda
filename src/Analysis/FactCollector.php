<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use Cosmira\Soda\Analysis\Usage\MemberReferences;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * Parses one PHP file and extracts quality metrics, complexity, and per-method aggregates.
 */
final readonly class FactCollector
{
    use MemberReferences;

    /**
     * Reuse the PHP parser between files; visitors belong to a single collection.
     */
    private Parser $parser;

    /**
     * Use the standard PHP parser, or supply one for integration and instrumentation.
     */
    public function __construct(?Parser $parser = null)
    {
        $this->parser = $parser ?? (new ParserFactory)->createForNewestSupportedVersion();
    }

    /**
     * Parse once, collect the requested facts, and retain this file's AST for checks.
     *
     * @param list<string>|null $required
     *
     * @throws ParserException
     */
    public function collect(string $file, ?array $required = null): FileFacts
    {
        $source = $this->read($file);

        try {
            $nodes = array_values($this->parser->parse($source) ?? throw new ParserException('Cannot parse '.$file));
            $metrics = AstFacts::collect($nodes, LogicalLineMap::fromSource($source), $required, $source);
        } catch (Error $error) {
            throw new ParserException('Cannot parse '.$file.': '.$error->getMessage(), $error->getCode(), $error);
        }

        $needs = static fn (string $analysis): bool => $required === null || in_array($analysis, $required, true);
        if ($needs('classBehavior')) {
            $metrics['staticAccessors'] = $this->staticAccessors($nodes);
        }

        if ($needs('forwardingArrows')) {
            $metrics['forwardingArrows'] = $this->forwardingArrows($nodes, $source);
        }

        if ($needs('classConstants')) {
            $metrics['constantOwners'] = $this->constantOwners($nodes, $file);
            $metrics['constantReads'] = $this->constantReads($nodes);
        }

        $commentIssues = $needs('comments')
            ? SourceCommentIssueScanner::scan($source)
            : ['todoFixme' => [], 'commentedCode' => []];
        $metrics['todoFixme'] = $commentIssues['todoFixme'];
        $metrics['commentedCode'] = $commentIssues['commentedCode'];

        return new FileFacts($file, $source, $nodes, $metrics);
    }

    /**
     * Keep the original class spelling for case-sensitive PSR-4 paths.
     *
     * @param list<Node> $nodes
     *
     * @return list<array{class: string, name: string, line: int}>
     */
    private function constantReads(array $nodes): array
    {
        $reads = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, Node\Expr\ClassConstFetch::class) as $fetch) {
            $name = match (true) {
                $fetch->name instanceof Node\Identifier     => $fetch->name->toString(),
                $fetch->name instanceof Node\Scalar\String_ => $fetch->name->value,
                default                                     => null,
            };
            if (! $fetch->class instanceof Node\Name || $name === null || strtolower($name) === 'class') {
                continue;
            }

            $class = $this->referencedClass($fetch->class);
            if ($class !== null) {
                $reads[] = ['class' => $class, 'name' => $name, 'line' => $fetch->getStartLine()];
            }
        }

        return $reads;
    }

    /**
     * Keep empty owners too, so local declarations take priority over installed sources.
     *
     * @param list<Node> $nodes
     *
     * @throws ParserException
     *
     * @return array<string, array<string, string>>
     */
    private function constantOwners(array $nodes, string $file): array
    {
        $owners = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, Node\Stmt\ClassLike::class) as $type) {
            $owner = $type->namespacedName;
            if ($owner === null) {
                continue;
            }

            $deprecated = [];
            foreach ($type->getConstants() as $declaration) {
                $note = $this->deprecationNote((string) $declaration->getDocComment(), $file);
                if ($note === null) {
                    continue;
                }

                foreach ($declaration->consts as $constant) {
                    $deprecated[$constant->name->toString()] = $note;
                }
            }

            $key = $owner->toLowerString();
            $owners[$key] = array_key_exists($key, $owners) ? [] : $deprecated;
        }

        return $owners;
    }

    /**
     * An empty note still marks the constant as deprecated.
     *
     * @throws ParserException
     */
    private function deprecationNote(string $doc, string $file): ?string
    {
        $pattern = <<<'REGEX'
            #(*ANYCRLF)(*BSR_ANYCRLF)
            ^\h*(?:(?:/\*\*|\*)\h*)?
            (?:
                (?<fence>(?<marker>[`~])\k<marker>{2,}+)[^\r\n]*(?:\R|\z)
                (?s:.*?)(?:^\h*\*?\h*\k<fence>\k<marker>*\h*$|\z)
                (*SKIP)(*F)
            |
                @deprecated(?=\s|\*/)\h*(?<note>.*?)(?:\*/|$)
            )
            #mx
            REGEX;
        $found = preg_match($pattern, $doc, $match);

        if ($found === 1) {
            return trim($match['note'] ?? throw new ParserException('Matched deprecation tag has no note in '.$file));
        }

        return $found === false ? throw new ParserException('Cannot parse PHPDoc in '.$file.': '.preg_last_error_msg()) : null;
    }

    /**
     * Custom streams can support reading without implementing url_stat.
     *
     * @throws ParserException
     */
    private function read(string $file): string
    {
        $local = ! str_contains($file, '://') || str_starts_with($file, 'file://');
        $source = $local && (! is_file($file) || ! is_readable($file)) ? false : file_get_contents($file);

        return $source === false ? throw new ParserException('Cannot read '.$file) : $source;
    }
}
