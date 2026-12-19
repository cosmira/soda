<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\ParserException;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;

#[Rule(
    label: 'Unused imports:',
    advice: 'Remove the unused entry from the import list.',
)]
final class NoUnusedImports extends Check
{
    /**
     * Stable identifier for configuration and reports.
     */
    #[\Override]
    public function id(): string
    {
        return 'no_unused_imports';
    }

    /**
     * Separate namespace blocks never share imports, even when their names match.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        try {
            $namespaces = array_filter($file->nodes, static fn (Node $node): bool => $node instanceof Stmt\Namespace_);
            if ($namespaces === []) {
                yield from $this->unused($file, $file->nodes);
            }

            foreach ($namespaces as $namespace) {
                yield from $this->unused($file, $namespace->stmts);
            }
        } catch (ParserException $parserException) {
            yield new Violation(rule: 'parse_error', file: $file->path, value: 1, threshold: 0, message: $parserException->getMessage());
        }
    }

    /**
     * Only later statements can refer to an alias. Group members may have different kinds.
     *
     * @param array<Node> $statements
     *
     * @throws ParserException
     *
     * @return iterable<Violation>
     */
    private function unused(FileFacts $file, array $statements): iterable
    {
        $pending = [];
        foreach ($statements as $statement) {
            if ($statement instanceof Use_ || $statement instanceof Stmt\GroupUse) {
                foreach ($this->imports($statement) as $key => $item) {
                    $pending[$key] = $item;
                }

                continue;
            }

            if ($pending === []) {
                continue;
            }

            foreach ($this->references($statement, $file->source) as $key) {
                unset($pending[$key]);
            }
        }

        foreach ($pending as $item) {
            yield new Violation(
                rule: $this->id(), file: $file->path, value: 1, threshold: 0,
                line: $item->getStartLine(),
                message: sprintf('Unused import %s. Remove this entry.', $item->getAlias()),
            );
        }
    }

    /**
     * Mixed groups give each alias its own import kind.
     *
     * @return iterable<string, Node\UseItem>
     */
    private function imports(Use_|Stmt\GroupUse $statement): iterable
    {
        foreach ($statement->uses as $item) {
            $type = $item->type === Use_::TYPE_UNKNOWN ? $statement->type : $item->type;
            yield $this->key($type, $item->getAlias()->toString()) => $item;
        }
    }

    /**
     * PHPDoc can be the sole consumer of an imported type or annotation.
     *
     * @throws ParserException
     *
     * @return iterable<string>
     */
    private function references(Node $statement, string $source): iterable
    {
        $nodes = (new NodeFinder)->find($statement, static fn (Node $node): bool => $node instanceof Node\Name || $node->getComments() !== []);
        foreach ($nodes as $node) {
            if ($node instanceof Node\Name) {
                yield $this->reference($node, $source);
            }

            foreach ($node->getComments() as $comment) {
                if (! $comment instanceof Doc) {
                    continue;
                }

                yield from $this->documentedNames($comment);
            }
        }
    }

    /**
     * Descriptive prose before the first tag cannot bind a type.
     *
     * @throws ParserException
     *
     * @return iterable<string>
     */
    private function documentedNames(Doc $comment): iterable
    {
        $text = $comment->getText();
        if (! str_contains($text, '@')) {
            return;
        }

        $doc = preg_replace([
            '/(?<![\w.+-])[\w.+-]+@[\w.-]+/',
            <<<'REGEX'
            ~(?: @(?:
                    (?:phpstan-|psalm-)?(?:return|param|var|method|property(?:-read|-write)?)
                  | (?:phpstan|psalm)-(?:type|assert(?:-if-(?:true|false))?)
                )\s+ | \G(?!\A) )
             [^@'"]*+ (?<![\w\x80-\xff]) \K (?: "(?:[^"\\\r\n]++|\\.)*+" | '(?:[^'\\\r\n]++|\\.)*+' )
            ~x
            REGEX,
            <<<'REGEX'
            ~[{,]\s*(?:\*\h*)?
             (?: [\w\x80-\xff-]+ | "(?:[^"\\]++|\\.)*+" | '(?:[^'\\]++|\\.)*+' )
             \??\s*:(?!:) # Keep class constants such as Status::Open.
            ~x
            REGEX,
        ], ' ', $text)
            ?? throw new ParserException('Cannot parse PHPDoc: '.preg_last_error_msg());
        $tags = strstr($doc, '@');
        if ($tags === false) {
            return;
        }

        if (preg_match_all('/(?<!::)(?<![\\\\$\\w\\x80-\\xff])[a-zA-Z_\\x80-\\xff][\\w\\x80-\\xff]*/', $tags, $matches, PREG_SET_ORDER) === false) {
            throw new ParserException('Cannot parse PHPDoc: '.preg_last_error_msg());
        }

        foreach (array_column($matches, 0) as $alias) {
            yield $this->key(Use_::TYPE_NORMAL, $alias);
        }
    }

    /**
     * NameResolver expands aliases. The original spelling distinguishes an import from a fully qualified name.
     */
    private function reference(Node\Name $node, string $source): string
    {
        $spelling = substr($source, $node->getStartFilePos(), $node->getEndFilePos() - $node->getStartFilePos() + 1);
        $separator = strpos($spelling, '\\');
        if ($separator !== false) {
            return $this->key(Use_::TYPE_NORMAL, substr($spelling, 0, $separator));
        }

        /** @var Node|null $parent */
        $parent = $node->getAttribute('parent');
        $kind = match (true) {
            $parent instanceof Node\Expr\FuncCall   => Use_::TYPE_FUNCTION,
            $parent instanceof Node\Expr\ConstFetch => Use_::TYPE_CONSTANT,
            default                                 => Use_::TYPE_NORMAL,
        };

        return $this->key($kind, $spelling);
    }

    /**
     * PHP keeps separate alias tables and preserves case only for constants.
     */
    private function key(int $kind, string $alias): string
    {
        return $kind.':'.($kind === Use_::TYPE_CONSTANT ? $alias : strtolower($alias));
    }
}
