<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Documentation;

use Cosmira\Soda\Analysis\ParserException;
use PhpParser\Comment\Doc;
use PhpParser\Node;

final class MultilinePhpDocComment
{
    /**
     * Require a multiline PHPDoc block with a description before its tags.
     *
     * @throws ParserException
     */
    public function isValid(Node $node): bool
    {
        $comment = $node->getDocComment();
        $isDoc = $comment instanceof Doc;

        if (! $isDoc) {
            return false;
        }

        return $this->isMultilineWithDescription($comment);
    }

    /**
     * Check the block layout and the presence of a written description.
     *
     * @throws ParserException
     */
    private function isMultilineWithDescription(Doc $comment): bool
    {
        $lines = preg_split('/\R/u', trim($comment->getText()));
        if ($lines === false) {
            throw new ParserException('Cannot parse PHPDoc: '.preg_last_error_msg());
        }

        $closing = count($lines) - 1;

        return $closing >= 2
            && trim($lines[0]) === '/**'
            && trim($lines[$closing] ?? '') === '*/'
            && $this->hasDescription(array_slice($lines, 1, -1));
    }

    /**
     * Find prose before the first tag, excluding tag continuations.
     *
     * @param list<string> $lines
     *
     * @throws ParserException
     */
    private function hasDescription(array $lines): bool
    {
        $fence = null;
        foreach ($lines as $line) {
            $content = trim(ltrim(trim($line), '*'));
            $marker = $this->fence($content);
            if ($fence !== null) {
                if ($content === $marker && str_starts_with($marker, $fence)) {
                    $fence = null;
                }

                continue;
            }

            if ($marker !== null) {
                $fence = $marker;

                continue;
            }

            if (str_starts_with($content, '@')) {
                return false;
            }

            $letters = preg_match('/\p{L}/u', $content);
            if ($letters === false) {
                throw new ParserException('Cannot parse PHPDoc: '.preg_last_error_msg());
            }

            if ($letters === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * A code fence begins with at least three backticks or tildes.
     */
    private function fence(string $line): ?string
    {
        $length = max(strspn($line, '`'), strspn($line, '~'));

        return $length >= 3 ? substr($line, 0, $length) : null;
    }
}
