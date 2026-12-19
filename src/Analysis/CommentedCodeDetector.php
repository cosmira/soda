<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use PhpParser\Error;
use PhpParser\ParserFactory;

use function preg_match;
use function str_starts_with;
use function strlen;
use function trim;

final class CommentedCodeDetector
{
    /**
     * Syntax-like candidates still require a complete PHP statement or fragment.
     */
    private const EXPLICIT_CODE_PATTERNS = [
        '/\b(?:final\s+|abstract\s+)?(?:class|interface|trait|enum)\s+[A-Za-z_\\\\]/',
        '/\bfunction\s+[A-Za-z_]/',
        '/\bfn\s*\(/',
        '/\bnew\s+[A-Za-z_\\\\][A-Za-z0-9_\\\\]*\s*\(/',
        '/\b(?:public|protected|private)\b(?:\s+(?:static|readonly|final))*\s+(?:function|\$|const)\b/',
    ];

    /**
     * Recognize disabled PHP statements while excluding inline examples.
     *
     * @throws ParserException
     */
    public static function isCommentedCode(string $commentLine): bool
    {
        $line = trim(preg_replace('/`+[^`]*`+/', '', $commentLine) ?? throw new ParserException('Cannot scan comments: '.preg_last_error_msg()));

        if (strlen($line) < 3 || str_starts_with($line, '@')) {
            return false;
        }

        return (self::hasPatternMatch($line, self::EXPLICIT_CODE_PATTERNS) || self::signalScore($line) >= 3)
            && self::isPhpSyntax(trim($commentLine));
    }

    /**
     * Pattern order determines which regular-expression errors can occur before a match.
     *
     * @param list<string> $patterns
     *
     * @throws ParserException
     */
    private static function hasPatternMatch(string $line, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if (self::isPatternMatch($pattern, $line)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Combine syntax-like signals to estimate whether a comment contains disabled code.
     *
     * @throws ParserException
     */
    private static function signalScore(string $line): int
    {
        $score = 0;
        foreach ([
            '/\$\w+/'                                               => 2,
            '/(?:->|::)\s*[A-Za-z_]/'                               => 2,
            '/\b(?:if|elseif|foreach|for|while|switch|catch)\s*\(/' => 2,
            '/\b(?:return|throw|yield)\b/'                          => 1,
            '/=\s*[^=]/'                                            => 1,
            '/[;{}]\s*$/'                                           => 1,
            '/\b(?:null|true|false)\b/'                             => 1,
        ] as $pattern => $weight) {
            $score += self::isPatternMatch($pattern, $line) ? $weight : 0;
        }

        return $score;
    }

    /**
     * Parse the entire line; declaration words embedded in prose are insufficient.
     *
     * @throws ParserException
     */
    private static function isPhpSyntax(string $line): bool
    {
        $closing = self::closingDelimiters($line);
        if ($closing === '' && self::isIllustration($line)) {
            return false;
        }

        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        foreach ([['', ';'], ['', ' {}'], ['abstract class Commented {', '}'],
            ['abstract class Commented {', ' {}}'], ['$value = [', '];'], ['$value', ';'], ['try {}', ''],
            ['if (true) {}', ''], ['switch ($value) {', '}'],
        ] as [$prefix, $suffix]) {
            try {
                $parser->parse('<?php '.$prefix."\n".$line."\n".$closing.$suffix);

                return true;
            } catch (Error) {
                continue;
            }
        }

        return false;
    }

    /**
     * Adding a semicolon or body can turn sample values, equations and headings into valid PHP.
     *
     * @throws ParserException
     */
    private static function isIllustration(string $line): bool
    {
        if (self::isPatternMatch('~[;,}]\s*(?://.*|#.*|/\*.*\*/)?$~', $line)) {
            return false;
        }

        return self::hasPatternMatch($line, [
            '/^(?:class|interface|trait|enum)\s+[a-z]\w*$/',
            '/^[a-zA-Z_]\w*:\s+/',
            '/^\$\w+\s*=\s*(?:\[.*\]|".*"|\'.*\')$/',
            '/^(?:[\w.]+\.\s+)?\$\w+\s*[<>]=?\s*\$\w+/',
        ]);
    }

    /**
     * Unfinished argument lists and control bodies can continue on the next comment line.
     */
    private static function closingDelimiters(string $line): string
    {
        $pairs = ['(' => ')', '[' => ']', '{' => '}'];
        $closing = [];
        foreach (token_get_all('<?php '.$line) as $lexeme) {
            if (is_array($lexeme) && ! in_array($lexeme[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true)) {
                continue;
            }

            $symbol = is_array($lexeme) ? '{' : $lexeme;
            if (array_key_exists($symbol, $pairs)) {
                $closing[] = $pairs[$symbol];

                continue;
            }

            if ($symbol === end($closing)) {
                array_pop($closing);
            }
        }

        return implode('', array_reverse($closing));
    }

    /**
     * Determine whether pattern match applies to the supplied input.
     *
     * @throws ParserException
     */
    private static function isPatternMatch(string $pattern, string $line): bool
    {
        $found = preg_match($pattern, $line);

        return $found === false ? throw new ParserException('Cannot scan comments: '.preg_last_error_msg()) : $found === 1;
    }
}
