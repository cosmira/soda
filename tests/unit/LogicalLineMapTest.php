<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\LogicalLineMap;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class LogicalLineMapTest extends TestCase
{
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
