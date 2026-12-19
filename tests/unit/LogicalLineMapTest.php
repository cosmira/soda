<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\LogicalLineMap;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class LogicalLineMapTest extends TestCase
{
    #[TestWith([PHP_INT_MIN, PHP_INT_MAX, 3])]
    #[TestWith([3, 5, 1])]
    #[TestWith([2, 4, 2])]
    #[TestWith([4, 4, 1])]
    #[TestWith([5, 6, 0])]
    #[TestWith([7, 2, 0])]
    #[TestWith([8, PHP_INT_MAX, 0])]
    #[TestWith([PHP_INT_MIN, 1, 0])]
    public function testInclusiveRangesAcrossCommentGaps(int $start, int $end, int $expected): void
    {
        $map = LogicalLineMap::fromSource("<?php\nfirst(); second();\n// skip\nthird();\n\n/* skip */\nlast();");
        self::assertSame($expected, $map->countBetween($start, $end));
    }

    public function testCountsTemplateOutputButIgnoresCompilerPayload(): void
    {
        $map = LogicalLineMap::fromSource("output\n<?php __halt_compiler();\nignored\n<?php ignored();");

        self::assertSame(2, $map->count());
        self::assertSame(0, $map->countBetween(3, 4));
    }

    public function testFileWithoutCode(): void
    {
        $map = LogicalLineMap::fromSource("<?php\n// empty");
        self::assertSame(0, $map->count());
        self::assertSame(0, $map->countBetween(1, 2));
    }

    #[TestWith(["\n"])]
    #[TestWith(["\r\n"])]
    #[TestWith(["\r"])]
    public function testCountsCodeInsideMultilineStringsAndStandalonePunctuation(string $newline): void
    {
        $source = implode($newline, ['<?php', 'function text() {', '    return "one', 'two', 'three";', '    // end', '}']);
        $map = LogicalLineMap::fromSource($source);

        self::assertSame(5, $map->count());
        self::assertSame(3, $map->countBetween(3, 5));
        self::assertSame(0, $map->countBetween(6, 6));
        self::assertSame(1, $map->countBetween(7, 7));
    }
}
