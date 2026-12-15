<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Complexity\NoNonIteratingLoops;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NoNonIteratingLoopsTest extends TestCase
{
    #[TestWith(['foreach ($items as $item) { return $item; }', 1])]
    #[TestWith(['while (ready()) { work(); break; }', 1])]
    #[TestWith(['for (;;) { if (ok()) { return; } else { throw new Exception; } }', 1])]
    #[TestWith(['do { exit; } while (ready());', 1])]
    #[TestWith(['foreach ($items as $item) { if ($item) { return $item; } }', 0])]
    #[TestWith(['while (ready()) { if (skip()) { continue; } break; }', 0])]
    #[TestWith(['while (ready()) { continue; }', 0])]
    #[TestWith(['while (ready()) { $f = function () { return; }; }', 0])]
    #[TestWith(['do { work(); break; } while (false);', 0])]
    public function testFindings(string $code, int $count): void
    {
        $findings = FiveRuleFixture::findings(new NoNonIteratingLoops, '<?php'.PHP_EOL.$code);
        self::assertCount($count, $findings);
        foreach ($findings as $finding) {
            self::assertSame('no_non_iterating_loops', $finding->rule);
            self::assertSame(2, $finding->line);
            self::assertSame(1, $finding->value);
            self::assertSame(0, $finding->threshold);
        }
    }

    public function testStandardRule(): void
    {
        self::assertSame(NoNonIteratingLoops::class, RuleCatalog::standardDefinitions()['no_non_iterating_loops']['class']);
    }
}
