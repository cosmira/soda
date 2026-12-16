<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Complexity\NoListRebuildInLoop;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NoListRebuildInLoopTest extends TestCase
{
    #[TestWith(['foreach ($rows as $row) { %s }'])]
    #[TestWith(['for ($i = 0; $i < 10; ++$i) { %s }'])]
    #[TestWith(['while (ready()) { if ($ok) { %s } }'])]
    #[TestWith(['foreach ($rows as $row) { %s continue; }'])]
    #[TestWith(['do { %s } while (ready());'])]
    public function testLocalList(string $loop): void
    {
        $source = '<?php function run($rows) { $items = [1, 2]; '.sprintf($loop, "\n".'$items = [...$items, transform($row)];').' }';
        $hits = FiveRuleFixture::findings(new NoListRebuildInLoop, $source);
        self::assertCount(1, $hits);
        self::assertSame('no_list_rebuild_in_loop', $hits[0]->rule);
        self::assertSame(2, $hits[0]->line);
    }

    #[TestWith(['$items = []; foreach ($rows as $row) { $items = [...$items, $row]; }', 1])]
    #[TestWith(['$items = []; while (ready()) { $items = [...$items, 1]; $items = [...$items, 2]; }', 2])]
    #[TestWith(['$items = []; $items = [...$items, 1];', 0])]
    #[TestWith(['while (ready()) { $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = [4 => 2]; while (ready()) { $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = [...$seed]; while (ready()) { $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; foreach ($rows as $items) { $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; while (ready()) { $items = [...$items, 1]; unset($items[0]); }', 0])]
    #[TestWith(['$items = []; while (ready()) { mutate($items); $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; while (ready()) { $items = [...$items, ...$row]; }', 0])]
    #[TestWith(['$items = []; while (ready()) { $items = [...$items, "id" => 1]; }', 0])]
    #[TestWith(['$items = []; while (ready()) { $items = [...$items, &$row]; }', 0])]
    #[TestWith(['$items = []; while (ready()) { $items = [...$other, 1]; }', 0])]
    #[TestWith(['$items = []; while (ready()) { $items = [...$items, array_pop($items)]; }', 0])]
    #[TestWith(['$items = []; while (ready()) { $f = function () { $items = [...$items, 1]; }; }', 0])]
    #[TestWith(['$items = []; while (ready()) { $items = []; $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; while (ready()) { $items[] = 1; }', 0])]
    #[TestWith(['$items = []; do { $items = [...$items, 1]; } while (false);', 0])]
    #[TestWith(['$items = []; foreach ($rows as $row) { $items = [...$items, 1]; break; }', 0])]
    #[TestWith(['$items = []; while (ready()) { extract($row); $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; while (ready()) { $GLOBALS["items"] = $map; $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; while (ready()) { $$key = $map; $items = [...$items, 1]; }', 0])]
    #[TestWith(['$alias =& $items; $items = []; while (ready()) { $alias[5] = 1; $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; for (; false;) { $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; for (; false, ready();) { $items = [...$items, 1]; }', 1])]
    #[TestWith(['$items = []; for (; ready(), false;) { $items = [...$items, 1]; }', 0])]
    public function testBoundaries(string $code, int $count): void
    {
        self::assertCount($count, FiveRuleFixture::findings(new NoListRebuildInLoop, '<?php '.$code));
    }

    public function testOptional(): void
    {
        self::assertArrayNotHasKey('no_list_rebuild_in_loop', RuleCatalog::standardDefinitions());
    }
}
