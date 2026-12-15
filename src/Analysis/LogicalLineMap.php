<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use PhpToken;

/** Maps source lines that contain executable or declarative PHP syntax. */
final readonly class LogicalLineMap
{
    /**
     * Retain the physical source lines that contain executable PHP tokens.
     *
     * @param array<int, true> $codeLines
     */
    private function __construct(
        /**
         * Physical line numbers containing code rather than only whitespace or comments.
         */
        private array $codeLines,
    ) {}

    /**
     * Build a map from PHP source while ignoring whitespace and comments.
     */
    public static function fromSource(string $source): self
    {
        $lines = [];

        foreach (PhpToken::tokenize($source) as $lexeme) {
            if ($lexeme->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG, T_CLOSE_TAG])) {
                continue;
            }

            $text = str_replace(["\r\n", "\r"], "\n", $lexeme->text);
            foreach (explode("\n", $text) as $offset => $part) {
                if (trim($part) === '') {
                    continue;
                }

                $lines[$lexeme->line + $offset] = true;
            }
        }

        return new self($lines);
    }

    /**
     * Return the total number of logical code lines.
     */
    public function count(): int
    {
        return count($this->codeLines);
    }

    /**
     * Count logical code lines inside an inclusive source range.
     */
    public function countBetween(int $startLine, int $endLine): int
    {
        $count = 0;

        foreach (array_keys($this->codeLines) as $line) {
            $isWithinRange = $line >= $startLine && $line <= $endLine;
            if ($isWithinRange) {
                $count++;
            }
        }

        return $count;
    }
}
