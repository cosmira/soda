<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use PhpToken;

/**
 * Extracts maintenance markers and disabled code from PHP comments.
 */
final class SourceCommentIssueScanner
{
    /**
     * Report at most one marker and one code fragment per physical comment line.
     *
     * @throws ParserException
     *
     * @return array{
     *   todoFixme: list<array{line: int, kind: string, text: string}>,
     *   commentedCode: list<array{line: int, text: string}>
     * }
     */
    public static function scan(string $source): array
    {
        $markers = [];
        $commented = [];
        foreach (PhpToken::tokenize($source) as $lexeme) {
            if (! $lexeme->is([T_COMMENT, T_DOC_COMMENT])) {
                continue;
            }

            foreach (self::commentLines($lexeme) as $line => $text) {
                $kind = self::marker($text);
                if ($kind !== null) {
                    $markers[] = ['line' => $line, 'kind' => $kind, 'text' => $text];
                }

                if ($lexeme->id === T_COMMENT && CommentedCodeDetector::isCommentedCode($text)) {
                    $commented[] = ['line' => $line, 'text' => $text];
                }
            }
        }

        return ['todoFixme' => $markers, 'commentedCode' => $commented];
    }

    /**
     * Preserve physical offsets even when empty lines separate comment paragraphs.
     *
     * @throws ParserException
     *
     * @return iterable<int, string>
     */
    private static function commentLines(PhpToken $comment): iterable
    {
        $text = str_replace(["\r\n", "\r"], "\n", $comment->text);
        foreach (explode("\n", $text) as $offset => $part) {
            $line = self::normalizeLine($part);
            if ($line === '') {
                continue;
            }

            yield $comment->line + $offset => $line;
        }
    }

    /**
     * Inline examples, variables and qualified class names are not maintenance notes.
     *
     * @throws ParserException
     */
    private static function marker(string $text): ?string
    {
        $unicode = mb_check_encoding($text, 'UTF-8') ? 'u' : '';
        $pattern = <<<'REGEX'
            ~(?:
                (?<![`\\])(?:\\\\)*+(?:\\`)?(`++).*?(?<!`)\1(?!`)
                | (?:->|::)\h*(?:\w|[^\x00-\x7f])++
            )(*SKIP)(*F)
            | (?<![$\\])\b(?:TODO|FIXME)\b(?!\h*::|\\)
            ~ix
            REGEX;
        $found = preg_match($pattern.$unicode, $text, $matches);
        if ($found === false) {
            throw new ParserException('Cannot scan comments: '.preg_last_error_msg());
        }

        if ($found === 0) {
            return null;
        }

        return strtoupper($matches[0] ?? throw new ParserException('Matched comment marker is missing.'));
    }

    /**
     * Remove comment delimiters and surrounding whitespace before inspecting its text.
     *
     * @throws ParserException
     */
    private static function normalizeLine(string $line): string
    {
        $clean = preg_replace(
            ['~^\s*(?:/\*\*?|//+|#|\*/?)\s?~', '~\s*\*/\s*$~'],
            '',
            str_replace("\t", ' ', $line),
        ) ?? throw new ParserException('Cannot scan comments: '.preg_last_error_msg());
        $clean = trim($clean);

        return strlen($clean) <= 2 && trim($clean, '*') === '' ? '' : $clean;
    }
}
