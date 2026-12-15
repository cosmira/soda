<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use Cosmira\Soda\Analysis\Usage\ForwardingArrows;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * Parses one PHP file and extracts quality metrics, complexity, and per-method aggregates.
 */
final readonly class FactCollector
{
    use ForwardingArrows;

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
        if ($required === null || in_array('classBehavior', $required, true)) {
            $metrics['staticAccessors'] = $this->staticAccessors($nodes);
        }

        if ($required === null || in_array('forwardingArrows', $required, true)) {
            $metrics['forwardingArrows'] = $this->forwardingArrows($nodes, $source);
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
     * Keep named accessor calls as scalars for resolution after all declarations are known.
     */
    private function staticAccessors(array $nodes): array
    {
        $calls = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, StaticCall::class) as $call) {
            if (! $call->class instanceof Name || ! $call->name instanceof Identifier || $call->isFirstClassCallable()) {
                continue;
            }

            $method = $call->name->toLowerString();
            if (in_array($method, ['instance', 'getinstance'], true)) {
                $calls[] = ['class' => $this->accessorClass($call), 'method' => $method, 'line' => $call->getStartLine()];
            }
        }

        return $calls;
    }

    /**
     * Late-bound receivers can select overrides outside the lexical declaration.
     */
    private function accessorClass(StaticCall $call): ?string
    {
        $name = $call->class instanceof Name ? $call->class->toLowerString() : null;
        if (! in_array($name, ['self', 'static', 'parent'], true)) {
            return $name;
        }

        $owner = $call->getAttribute(self::PARENT_ATTRIBUTE);
        while ($owner instanceof Node && ! $owner instanceof Class_) {
            $owner = $owner->getAttribute(self::PARENT_ATTRIBUTE);
        }

        if (! $owner instanceof Class_ || ($name === 'static' && ! $owner->isFinal())) {
            return null;
        }

        return $name === 'parent' ? $owner->extends?->toLowerString() : $owner->namespacedName?->toLowerString();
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

        return $nodes ?? throw new ParserException('Cannot parse '.$file);
    }
}
