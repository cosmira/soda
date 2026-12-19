<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Complexity\NoListRebuildInLoop;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NoListRebuildInLoopTest extends TestCase
{
    use ParsesPhpSnippets;

    #[TestWith(['namespace Demo; $items = []; do { $items = [...$items, 1]; } while (namespace\false);', 1])]
    public function testRelativeConstantsWithOriginalParserNodes(string $body, int $count): void
    {
        $file = new FileFacts('loop.php', '<?php '.$body, $this->parseSnippet($body), []);

        self::assertCount($count, [...(new NoListRebuildInLoop)->checkFile($file)]);
    }

    #[TestWith(['namespace Batch { if (ready()) { %s } }'])]
    #[TestWith(['switch ($mode) { case 1: %s break; }'])]
    #[TestWith(['$collect = function () { try { %s } finally { audit(); } };'])]
    #[TestWith(['class Bag { public array $items { get { if (ready()) { %s } return []; } } }'])]
    public function testNestedBodiesAreCheckedOnce(string $context): void
    {
        $loop = '$ids = []; foreach ($rows as $row) { $ids = [...$ids, $row]; }';
        $source = '<?php '.sprintf($context, $loop);

        self::assertCount(1, FiveRuleFixture::findings(new NoListRebuildInLoop, $source));
    }

    public function testPropertyGetter(): void
    {
        $source = '<?php class Batch { public array $items { get {
            $items = [];
            while (ready()) { $items = [...$items, 1]; }
            return $items;
        } } }';

        self::assertCount(1, FiveRuleFixture::findings(new NoListRebuildInLoop, $source));
    }

    #[TestWith(['$value', 0])]
    #[TestWith(['fn () => 1', 0])]
    #[TestWith(['function () { $items = []; while (ready()) { $items = [...$items, 1]; } }', 1])]
    public function testExpressionRoot(string $expression, int $count): void
    {
        $file = new FileFacts('example.php', '<?php '.$expression.';', [$this->firstExpression($expression.';')], []);

        self::assertCount($count, [...(new NoListRebuildInLoop)->checkFile($file)]);
    }

    public function testExpressionSeparatesInitializationFromLoop(): void
    {
        $source = '<?php $items = []; mutate($items); while (ready()) { $items = [...$items, 1]; }';
        [$initial, $call, $loop] = $this->parsePhpFile($source);
        $file = new FileFacts('example.php', $source, [$initial, $call->expr, $loop], []);

        self::assertSame([], [...(new NoListRebuildInLoop)->checkFile($file)]);
    }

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

    #[TestWith(['$items = []; while (ready()) { $items = [...$items, 1]; match (code()) { default => exit }; }', 0])]
    #[TestWith(['$items = []; while (ready()) { try { $items = [...$items, 1]; } finally { throw new Failure; } }', 0])]
    #[TestWith(['$items = []; while (ready()) { try { $items = [...$items, 1]; } finally { cleanup(); } }', 1])]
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
    #[TestWith(['$items = []; foreach ([] as $row) { $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; foreach ([work()] as $row) { $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; foreach ([...$rows] as $row) { $items = [...$items, 1]; }', 1])]
    #[TestWith(['$items = []; foreach ([1, 2] as $row) { $items = [...$items, 1]; }', 1])]
    #[TestWith(['$items = []; while (0) { $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; while ("0") { $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; while (null) { $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; while ([]) { $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; while ([...$rows]) { $items = [...$items, 1]; }', 1])]
    #[TestWith(['$items = []; for (;;) { $items = [...$items, 1]; }', 1])]
    #[TestWith(['$items = []; for (; ready(), 0;) { $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; do { $items = [...$items, 1]; } while (\false);', 0])]
    #[TestWith(['$items = []; do { $items = [...$items, 1]; } while (false);', 0])]
    #[TestWith(['$items = []; foreach ($rows as $row) { $items = [...$items, 1]; break; }', 0])]
    #[TestWith(['$items = []; while (ready()) { extract($row); $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; while (ready()) { $GLOBALS["items"] = $map; $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; while (ready()) { $$key = $map; $items = [...$items, 1]; }', 0])]
    #[TestWith(['function other(&$items) {} function run() { $items = []; while (ready()) { $items = [...$items, 1]; } }', 1])]
    #[TestWith(['function run(&$items) { $items = []; while (ready()) { $items = [...$items, 1]; } }', 0])]
    #[TestWith(['$f = function () use (&$items) { $items = []; while (ready()) { $items = [...$items, 1]; } };', 0])]
    #[TestWith(['$f = function () use (&$items) {}; $items = []; while (ready()) { $items = [...$items, 1]; }', 0])]
    #[TestWith(['function run() { global $items; $items = []; while (ready()) { $items = [...$items, 1]; } }', 0])]
    #[TestWith(['foreach ($rows as &$row) { $items = []; } $items = []; while (ready()) { $items = [...$items, 1]; }', 1])]
    #[TestWith(['foreach ($rows as &$items) {} $items = []; while (ready()) { $items = [...$items, 1]; }', 0])]
    #[TestWith(['function &run() { $items = []; while (ready()) { $items = [...$items, 1]; } return $items; }', 1])]
    #[TestWith(['function run() { $f = function () { $alias =& $items; }; $items = []; while (ready()) { $items = [...$items, 1]; } }', 1])]
    #[TestWith(['$items = []; while (ready()) { $f = function ($items) { return $items; }; $items = [...$items, 1]; }', 1])]
    #[TestWith(['$items = []; while (ready()) { $f = function () use (&$items) {}; $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; while (ready()) { $f = fn () => count($items); $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; while (ready()) { $f = fn ($items) => count($items); $items = [...$items, 1]; }', 1])]
    #[TestWith(['$alias =& $items; $items = []; while (ready()) { $alias[5] = 1; $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; for (; false;) { $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; for (; false, ready();) { $items = [...$items, 1]; }', 1])]
    #[TestWith(['$items = []; for (; ready(), false;) { $items = [...$items, 1]; }', 0])]
    #[TestWith(['$items = []; while (ready()) { $items = [...$items, 1]; if (more()) { continue; } break; }', 1])]
    #[TestWith(['$items = []; while (ready()) { $items = [...$items, 1]; continue 1; }', 1])]
    #[TestWith(['$items = []; while (ready()) { $items = [...$items, 1]; foreach ($rows as $row) { continue; } break; }', 0])]
    #[TestWith(['$items = []; while (ready()) { $items = [...$items, 1]; foreach ($rows as $row) { continue 2; } break; }', 1])]
    #[TestWith(['$items = []; while (ready()) { if (skip()) { continue; } $items = [...$items, 1]; break; }', 0])]
    #[TestWith(['$items = []; while (ready()) { $items = [...$items, 1]; switch ($key) { case 1: continue 2; } break; }', 1])]
    #[TestWith(['while (ready()) { $items = []; foreach ($rows as $row) { $items = [...$items, 1]; continue 2; } }', 0])]
    #[TestWith(['$items = []; while (ready()) { if (done()) { $items = [...$items, 1]; break; } else { continue; } }', 0])]
    #[TestWith(['$items = []; while (ready()) { if (more()) { $items = [...$items, 1]; continue; } break; }', 1])]
    #[TestWith(['$items = []; while (ready()) { foreach ($rows as $row) { $items = [...$items, 1]; break; } }', 1])]
    #[TestWith(['$items = []; while (ready()) { if (done()) { $items = [...$items, 1]; break; } }', 0])]
    public function testBoundaries(string $code, int $count): void
    {
        self::assertCount($count, FiveRuleFixture::findings(new NoListRebuildInLoop, '<?php '.$code));
    }

    #[TestWith(['final', "list<int>\n * @throws DomainException", 1])]
    #[TestWith(['final', "list<int>\r * @throws DomainException", 1])]
    #[TestWith(['final', "list<int>\n * |array<string, int>\n * @throws DomainException", 0])]
    #[TestWith(['final', "list<int>\n * @throws DomainException\n * @phpstan-return array<string, int>", 0])]
    #[TestWith(['final', 'list<array{id: int, names: list<string>}>', 1])]
    #[TestWith(['', 'list<int>', 0])]
    #[TestWith(['final', 'array<string, int>', 0])]
    #[TestWith(['final', 'list<int>|array<string, int>', 0])]
    #[TestWith(['final', "list<int>\n * |array<string, int>", 0])]
    #[TestWith(['final', 'list<int> @phpstan-return array<string, int>', 0])]
    #[TestWith(['final', 'list<int>', 0, '$other->collect($row)'])]
    #[TestWith(['final', 'list<int>', 0, '$this->collect(...)'])]
    #[TestWith(['final', 'list<int>', 0, '$this->missing($row)'])]
    public function testBatchContract(string $modifier, string $type, int $count, string $call = '$this->collect($row)'): void
    {
        $source = <<<'PHP'
            <?php
            %s class Collector {
                /** @return %s */
                public function collect(array $rows): array {
                    $items = [];
                    foreach ($rows as $row) {
                        $items = [...$items, ...%s];
                        continue;
                    }
                    return $items;
                }
            }
            PHP;
        $hits = FiveRuleFixture::findings(new NoListRebuildInLoop, sprintf($source, $modifier, $type, $call));
        self::assertCount($count, $hits);
    }

    #[TestWith(['final protected', 1])]
    #[TestWith(['private', 1])]
    #[TestWith(['protected', 0])]
    public function testBatchProducerMustHaveFixedDispatch(string $visibility, int $count): void
    {
        $source = <<<'PHP'
            <?php
            class Collector {
                /** @return list<int> */
                %s function ids(int $row): array {
                    return [$row, $row + 1];
                }

                public function collect(array $rows): array {
                    $ids = [];
                    foreach ($rows as $row) {
                        $ids = [...$ids, ...$this->ids($row)];
                    }
                    return $ids;
                }
            }
            PHP;

        $hits = FiveRuleFixture::findings(new NoListRebuildInLoop, sprintf($source, $visibility));

        self::assertCount($count, $hits);
    }

    public function testNestedBatches(): void
    {
        $source = <<<'PHP'
            <?php
            final class Collector {
                /**
                 * @return list<int>
                 */
                public function ids(array $rows): array {
                    $ids = [];
                    foreach ($rows as $row) {
                        $ids = [...$ids, ...$this->ids($row)];
                        foreach ($row as $child) {
                            $ids = [...$ids, ...$this->ids($child)];
                        }
                    }
                    return $ids;
                }
            }
            PHP;
        $hits = FiveRuleFixture::findings(new NoListRebuildInLoop, $source);
        self::assertSame([9, 11], array_column($hits, 'line'));
    }

    public function testOptional(): void
    {
        self::assertArrayNotHasKey('no_list_rebuild_in_loop', RuleCatalog::standardDefinitions());
    }
}
