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
     * @param list<int> $codeLines Distinct lines in token order.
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
        $halted = false;

        foreach (PhpToken::tokenize($source) as $lexeme) {
            if ($halted && $lexeme->id === T_INLINE_HTML) {
                break;
            }

            $halted = $halted || $lexeme->id === T_HALT_COMPILER;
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

        return new self(array_keys($lines));
    }

    /**
     * Return the total number of logical code lines.
     *
     * @return non-negative-int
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
        if ($startLine > $endLine) {
            return 0;
        }

        return $this->countThrough($endLine) - $this->countThrough(max(1, $startLine) - 1);
    }

    /**
     * The first line beyond the boundary gives the number of preceding code lines.
     */
    private function countThrough(int $line): int
    {
        $low = 0;
        $high = $this->count();
        while ($low < $high) {
            $middle = intdiv($low + $high, 2);
            if ($this->codeLines[$middle] <= $line) {
                $low = $middle + 1;

                continue;
            }

            $high = $middle;
        }

        return $low;
    }
}
