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
     */
    private static function marker(string $text): ?string
    {
        $prose = preg_replace('/`+[^`]*`+/', ' ', $text) ?? $text;
        if (preg_match('/(?<![$\\\\]|->|::)\b(?:TODO|FIXME)\b(?!::|\\\\)/i', $prose, $matches) !== 1) {
            return null;
        }

        return strtoupper($matches[0]);
    }

    /**
     * Remove comment delimiters and surrounding whitespace before inspecting its text.
     */
    private static function normalizeLine(string $line): string
    {
        $clean = str_replace("\t", ' ', $line);
        $clean = preg_replace('/^\s*(?:\/\*\*?|\/\/+|#|\*\/?|\*)\s?/', '', $clean) ?? $clean;
        $clean = preg_replace('/\s*\*\/\s*$/', '', $clean) ?? $clean;
        $clean = trim($clean);

        return strlen($clean) <= 2 && trim($clean, '*') === '' ? '' : $clean;
    }
}
