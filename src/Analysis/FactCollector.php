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
        $nodes = $this->parse($source, $file);
        $lineMap = LogicalLineMap::fromSource($source);

        $metrics = AstFacts::collect($nodes, $lineMap, $required, $source);
        $functions = $this->namespaceFunctions($nodes);
        if ($functions !== []) {
            $this->resolveLocalCalls($nodes, $functions);
        }

        if ($required === null || in_array('classBehavior', $required, true)) {
            $metrics['staticAccessors'] = $this->staticAccessors($nodes);
        }

        if ($required === null || in_array('forwardingArrows', $required, true)) {
            $metrics['forwardingArrows'] = $this->forwardingArrows($nodes, $source);
        }

        if ($required === null || in_array('classConstants', $required, true)) {
            $metrics['constantOwners'] = $this->constantOwners($nodes);
            $metrics['constantReads'] = $this->constantReads($nodes);
        }

        $needsComments = $required === null || in_array('comments', $required, true);
        $commentIssues = $needsComments
            ? SourceCommentIssueScanner::scan($source)
            : ['todoFixme' => [], 'commentedCode' => []];
        $metrics['todoFixme'] = $commentIssues['todoFixme'];
        $metrics['commentedCode'] = $commentIssues['commentedCode'];

        return new FileFacts($file, $source, $nodes, $metrics);
    }

    /**
     * PHP-Parser leaves a global fallback for unqualified calls. Unconditional declarations
     * in this file take precedence even when the call precedes the declaration.
     *
     * @param list<Node>          $nodes
     * @param array<string, true> $functions
     */
    private function resolveLocalCalls(array $nodes, array $functions): void
    {
        foreach ((new NodeFinder)->findInstanceOf($nodes, Node\Expr\FuncCall::class) as $call) {
            /** @var Node\Name|null $local */
            $local = $call->name->getAttribute('namespacedName');
            if ($local instanceof Node\Name && array_key_exists($local->toLowerString(), $functions)) {
                $local->setAttribute('parent', $call);
                $call->name = $local;
            }
        }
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
            if (! $fetch->class instanceof Node\Name || ! $fetch->name instanceof Node\Identifier || $fetch->name->toLowerString() === 'class') {
                continue;
            }

            $class = $this->referencedClass($fetch->class);
            if ($class !== null) {
                $reads[] = ['class' => $class, 'name' => $fetch->name->toString(), 'line' => $fetch->getStartLine()];
            }
        }

        return $reads;
    }

    /**
     * Keep empty owners too, so local declarations take priority over installed sources.
     *
     * @param list<Node> $nodes
     *
     * @return array<string, array<string, string>>
     */
    private function constantOwners(array $nodes): array
    {
        $owners = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, Node\Stmt\ClassLike::class) as $type) {
            $owner = $type->namespacedName;
            if ($owner === null) {
                continue;
            }

            $deprecated = [];
            foreach ($type->getConstants() as $declaration) {
                $doc = (string) $declaration->getDocComment();
                if (preg_match('~^\s*(?:/\*\*|\*)\h*@deprecated(?=\s|\*/)\h*([^\r\n]*?)(?:\*/|$)~m', $doc, $match) !== 1) {
                    continue;
                }

                /** @var array{0: string, 1: string} $match */
                $note = trim($match[1]);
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

    /**
     * Parse PHP while preserving the source path and original parser error.
     *
     * @return list<Node>
     */
    private function parse(string $source, string $file): array
    {
        try {
            $nodes = $this->parser->parse($source);
        } catch (Error $error) {
            throw new ParserException(
                sprintf('Cannot parse %s: %s', $file, $error->getMessage()),
                $error->getCode(),
                $error,
            );
        }

        return array_values($nodes ?? throw new ParserException('Cannot parse '.$file));
    }
}
