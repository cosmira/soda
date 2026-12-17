<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Complexity\NoNonIteratingLoops;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NoNonIteratingLoopsTest extends TestCase
{
    #[TestWith(['while (ready()) { \die(1); }', 1], 'qualified exit')]
    #[TestWith(['while (ready()) { \die(...); }', 0], 'die callable')]
    #[TestWith(['while (ready()) { fatal() ? exit : throw new Failure; }', 1])]
    #[TestWith(['while (ready()) { fatal() ? exit : work(); }', 0])]
    #[TestWith(['while (ready()) { match (code()) {}; }', 1])]
    #[TestWith(['while (ready()) { try { send(); } finally { throw new Failure; } }', 1])]
    #[TestWith(['while (ready()) { try { send(); } finally { if (failed()) { throw new Failure; } } }', 0])]
    #[TestWith(['while (ready()) { try { send(); } finally { $later = function () { return; }; } }', 0])]
    #[TestWith(['while (true) { try { return send(); } catch (Throwable $e) { if (retry()) { continue; } throw $e; } }', 0])]
    #[TestWith(['while (true) { try { break; } catch (Throwable $e) { continue; } }', 0])]
    #[TestWith(['while (ready()) { try { return send(); } catch (Throwable $e) { report($e); } }', 0])]
    #[TestWith(['while (ready()) { try { return send(); } finally { continue; } }', 0])]
    #[TestWith(['while (ready()) { try { return send(); } finally { cleanup(); } }', 1])]
    #[TestWith(['foreach ($items as $item) { return $item; }', 1])]
    #[TestWith(['while (ready()) { work(); break; }', 1])]
    #[TestWith(['for (;;) { if (ok()) { return; } else { throw new Exception; } }', 1])]
    #[TestWith(['do { exit; } while (ready());', 1])]
    #[TestWith(['foreach ($items as $item) { if ($item) { return $item; } }', 0])]
    #[TestWith(['while (ready()) { if (skip()) { continue; } break; }', 0])]
    #[TestWith(['while (ready()) { continue; }', 0])]
    #[TestWith(['while (ready()) { $f = function () { return; }; }', 0])]
    #[TestWith(['do { work(); break; } while (0);', 0])]
    #[TestWith(['do { work(); break; } while (0.0);', 0])]
    #[TestWith(['do { work(); break; } while ("0");', 0])]
    #[TestWith(['do { work(); break; } while ("");', 0])]
    #[TestWith(['do { work(); break; } while ([]);', 0])]
    #[TestWith(['do { work(); break; } while (null);', 0])]
    #[TestWith(['do { work(); break; } while ("false");', 1])]
    #[TestWith(['do { work(); break; } while ([0]);', 1])]
    #[TestWith(['do { work(); break; } while (false);', 0])]
    #[TestWith(['foreach ($this->getIterator() as $item) { return true; } return false;', 0])]
    #[TestWith(['foreach ($items as $item) { return false; } return true;', 0])]
    #[TestWith(['foreach (items() as $item) { break 1; }', 0])]
    #[TestWith(['foreach (items() as $item) { process($item); break 1; }', 1])]
    #[TestWith(['while (ready()) { foreach (items() as $item) { break 2; } }', 1])]
    #[TestWith(['foreach (globPaths($path, $resource) as $_) { break; }', 0])]
    #[TestWith(['foreach ($items as $item) { process($item); break; }', 1])]
    #[TestWith(['foreach ($items as $item) { return check($item); }', 1])]
    #[TestWith(['while (ready()) { work(); break; /* complete */ }', 1])]
    #[TestWith(['foreach ($items as $item) { return true; /* found */ }', 0])]
    #[TestWith(['foreach ($items as $item) { break; /* probe */ }', 0])]
    #[TestWith(['foreach ($items as $item) { /* nothing */ }', 0])]
    #[TestWith(['while (ready()) { $f = function () { while (more()) { continue; } }; break; }', 1])]
    #[TestWith(['while (ready()) { $f = function () { goto done; done: trace(); }; break; }', 1])]
    #[TestWith(['while (ready()) { foreach (items() as $item) { continue 2; } break; }', 0])]
    #[TestWith(['while (ready()) { foreach (items() as $item) { if ($item) { continue; } } break; }', 1])]
    #[TestWith(['while (ready()) { switch (state()) { case 1: continue 2; } break; }', 0])]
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

    #[TestWith(['return $item;', 1])]
    #[TestWith(['return true;', 0])]
    public function testFilteredLoopBodyRetainsStatementKeys(string $statement, int $count): void
    {
        $source = '<?php foreach ($items as $item) { trace(); '.$statement.' }';
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse($source);
        $nodes[0]->stmts = array_slice($nodes[0]->stmts, 1, preserve_keys: true);
        $file = new FileFacts('filtered.php', $source, $nodes, []);

        self::assertCount($count, iterator_to_array((new NoNonIteratingLoops)->checkFile($file)));
    }

    #[TestWith(['for ($i = 1; $i <= $attempts; ++$i) { try { return run(); } catch (Throwable $e) { throw $e; } }', 'update expression'])]
    #[TestWith(['for (;;) { run(); break; }', 'first pass'])]
    #[TestWith(['foreach ($items as $item) { return $item; }', 'lazy iterable'])]
    #[TestWith(['foreach ($items as $item) { return $other; }', 'first pass'])]
    #[TestWith(['foreach ($items as $item) { process($item); return $item; }', 'first pass'])]
    public function testAdviceDistinguishesUnreachableUpdatesFromFirstItemReads(string $body, string $message): void
    {
        $findings = FiveRuleFixture::findings(new NoNonIteratingLoops, '<?php function runOnce() { '.$body.' }');
        self::assertCount(1, $findings);
        self::assertStringContainsString($message, $findings[0]->message);
    }

    public function testStandardRule(): void
    {
        self::assertSame(NoNonIteratingLoops::class, RuleCatalog::standardDefinitions()['no_non_iterating_loops']['class']);
    }
}
