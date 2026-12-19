<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Usage\PreferIncludes;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PreferIncludesTest extends TestCase
{
    #[DataProvider('comparisons')]
    public function testPositionQuestions(string $expression, int $count): void
    {
        self::assertCount($count, $this->findings('<?php $answer = '.$expression.';'));
    }

    public static function comparisons(): iterable
    {
        yield 'found check' => ['strpos($text, "seed") !== false', 1];
        yield 'not found check' => ['strpos($text, "seed") === false', 1];
        yield 'swapped operands' => ['false !== strpos($text, "seed")', 1];
        yield 'loose comparison' => ['strpos($text, "seed") == false', 1];
        yield 'multibyte haystack' => ['mb_strpos($text, "seed") !== false', 0];
        yield 'offset excludes earlier matches' => ['strpos($text, "seed", 3) !== false', 0];
        yield 'loose inequality loses position zero' => ['false != strpos($text, "seed")', 1];
        yield 'unpacking after a zero offset' => ['strpos($text, "seed", 0, ...$args) !== false', 0];
        yield 'unpacked encoding after a zero offset' => ['mb_strpos($text, "seed", 0, ...$args) == false', 0];
        yield 'unpacked offset' => ['strpos($text, ...$args) !== false', 0];
        yield 'positive offset excludes zero' => ['strpos($text, "seed", 3) == false', 0];
        yield 'named offset first' => ['strpos(offset: 3, haystack: $text, needle: "seed") !== false', 0];
        yield 'explicit zero offset' => ['strpos($text, "seed", 0) !== false', 1];
        yield 'fallback is not a comparison' => ['strpos($text, "seed") ?? false', 0];
        yield 'named search' => ['strpos(needle: "seed", haystack: $text) !== false', 1];
        yield 'negated statement' => ['!strpos($text, "seed")', 0];
        yield 'position arithmetic' => ['strpos($text, "seed") + 3', 0];
        yield 'comparison with another call' => ['strpos($text, "seed") !== strpos($other, "seed")', 0];
        yield 'comparison with zero' => ['strpos($text, "seed") !== 0', 0];
        yield 'other function against false' => ['array_search($seed, $list) !== false', 0];
        yield 'first-class callable' => ['strpos(...) !== false', 0];
    }

    public static function looseSearches(): iterable
    {
        yield ['strpos($text, "seed") != false'];
        yield ['false == mb_strpos($text, "seed")'];
        yield ['strpos($text, "seed", 0) != false'];
        yield ['mb_strpos($text, "seed", 0, "UTF-8") == false'];
    }

    #[DataProvider('looseSearches')]
    public function testLooseComparisonRequiresAChoiceAtPositionZero(string $expression): void
    {
        $findings = $this->findings('<?php $found = '.$expression.';');
        self::assertCount(1, $findings);
        $finding = $findings[0];
        self::assertStringContainsString('position zero', $finding->message);
        self::assertStringNotContainsString('str_contains', $finding->message);
    }

    public function testNamesBothFunctionsWithEvidence(): void
    {
        $findings = $this->findings('<?php $found = strpos($text, "seed") !== false;');
        self::assertCount(1, $findings);
        self::assertSame('prefer_includes', $findings[0]->rule);
        self::assertSame(1, $findings[0]->value);
        self::assertSame(0, $findings[0]->threshold);
        self::assertStringContainsString('str_contains()', $findings[0]->message);
        self::assertStringContainsString('strpos()', $findings[0]->message);
    }

    public function testStandardRunnerEnablesTheRule(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-includes-');
        self::assertIsString($path);
        file_put_contents($path, '<?php $found = strpos($text, "seed") !== false;');

        try {
            $result = (new Runner)->check([$path], Soda::configure()->with(RuleCatalog::standard())->checks());
            $findings = $result->violations->filter(fn ($item): bool => $item->rule === 'prefer_includes')->values()->all();
            self::assertCount(1, $findings);
            self::assertSame($path, $findings[0]->file);
        } finally {
            unlink($path);
        }
    }

    private function findings(string $source): array
    {
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse($source);

        return iterator_to_array((new PreferIncludes)->checkFile(new FileFacts('/includes.php', $source, $nodes, [])));
    }
}
