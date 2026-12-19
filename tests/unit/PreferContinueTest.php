<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Complexity\PreferContinue;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PreferContinueTest extends TestCase
{
    #[DataProvider('loops')]
    public function testTrailingWrappedRemainders(string $source, int $count): void
    {
        self::assertCount($count, $this->findings($source));
    }

    public static function loops(): iterable
    {
        yield 'nested work before terminal alternatives' => ['while (ready()) { if (failed()) { if (debug()) { logFailure(); } fatal() ? exit : throw new Failure; } }', 0];
        yield 'try returns and catch already continues' => ['foreach ($steps as $step) { if ($children = $step->getSteps()) { try { return resolve($children); } catch (LogicException) { continue; } } }', 0];
        yield 'switch with terminal alternatives' => ['foreach ($items as $item) { if ($item) { switch ($item) { case 1: return 1; default: throw new Failure; } } }', 0];
        yield 'switch falls through from default to terminal case' => ['foreach ($items as $item) { if ($item) { switch ($item) { default: logFailure(); case 1: return 1; } } }', 0];
        yield 'empty switch has no default' => ['foreach ($items as $item) { if ($item) { switch ($item) {} } }', 1];
        yield 'switch may not select a case' => ['foreach ($items as $item) { if ($item) { switch ($item) { case 1: return 1; } } }', 1];
        yield 'nested break can leave the switch' => ['foreach ($items as $item) { if ($item) { switch ($item) { case 1: if (fresh()) { break; } default: return 1; } } }', 1];
        yield 'break only leaves an inner loop' => ['foreach ($items as $item) { if ($item) { switch ($item) { default: foreach ($children as $child) { break; } return 1; } } }', 0];
        yield 'break two leaves the inner loop and the switch' => ['foreach ($items as $item) { if ($item) { switch ($item) { default: foreach ($children as $child) { break 2; } return 1; } } }', 1];
        yield 'switch break two exits the outer loop' => ['foreach ($items as $item) { if ($item) { switch ($item) { default: break 2; } } }', 0];
        yield 'goto inside a closure cannot affect the switch' => ['foreach ($items as $item) { if ($item) { switch ($item) { default: $f = function () { goto done; done: return; }; return 1; } } }', 0];
        yield 'continue two restarts the outer loop' => ['foreach ($items as $item) { if ($item) { switch ($item) { default: continue 2; } } }', 0];
        yield 'continue one can leave the switch' => ['foreach ($items as $item) { if ($item) { switch ($item) { default: continue; } } }', 1];
        yield 'final switch case can fall through' => ['foreach ($items as $item) { if ($item) { switch ($item) { default: return 1; case 2: store(); } } }', 1];
        yield 'foreach wrapping the remainder' => ['function save(array $items): void { foreach ($items as $item) { mark($item); if ($item->active) { store($item); index($item); } } }', 0];
        yield 'for wrapping the remainder' => ['function save(array $items): void { for ($i = 0; $i < count($items); $i++) { mark($items[$i]); if ($items[$i]->active) { store($items[$i]); } } }', 0];
        yield 'while wrapping the remainder' => ['function drain(): void { while ($item = nextItem()) { mark($item); if ($item->active) { store($item); } } }', 0];
        yield 'do-while wrapping the remainder' => ['function drain(): void { do { mark($item); if ($item->active) { store($item); } } while ($item = nextItem()); }', 0];
        yield 'nested loop reported independently' => ['function save(array $groups): void { foreach ($groups as $group) { foreach ($group as $item) { mark($item); if ($item->active) { store($item); } } } }', 0];
        yield 'guarded branch already exits the iteration' => ['function save(array $items): void { foreach ($items as $item) { if ($item->active) { store($item); continue; } mark($item); } }', 0];
        yield 'guarded branch returns' => ['function save(array $items): bool { foreach ($items as $item) { if ($item->broken) { return false; } mark($item); } return true; }', 0];
        yield 'guarded branch breaks' => ['function save(array $items): void { foreach ($items as $item) { if ($item->last) { break; } mark($item); } }', 0];
        yield 'if with else keeps both paths' => ['function save(array $items): void { foreach ($items as $item) { if ($item->active) { store($item); } else { mark($item); } } }', 0];
        yield 'if is not the last statement' => ['function save(array $items): void { foreach ($items as $item) { if ($item->active) { store($item); } mark($item); } }', 0];
        yield 'nested if inside the guarded branch' => ['function save(array $items): void { foreach ($items as $item) { mark($item); if ($item->active) { if ($item->fresh) { store($item); } } } }', 1];
        yield 'trailing comment' => ['foreach ($items as $item) { if ($item) { if (fresh()) { store(); } } /* done */ }', 1];
        yield 'empty statement after guard' => ['for (;;) { if (ready()) { while (more()) { drain(); } } ; }', 1];
        yield 'comment after exit' => ['while (more()) { if (ready()) { if (fresh()) { store(); } break; /* done */ } }', 0];
        yield 'comment after both exits' => ['do { if (ready()) { if (fresh()) { return; /* stop */ } else { break; /* done */ } } } while (more());', 0];
        yield 'nested closure' => ['while (more()) { if (ready()) { $f = function () { if (fresh()) { store(); } }; } /* done */ }', 0];
        yield 'trailing executable work' => ['while (more()) { if (ready()) { if (fresh()) { store(); } } trace(); /* done */ }', 0];
        yield 'append an unvisited child' => ['function visit($children, $visited, $stack) { foreach ($children as $child) { if (! isset($visited[$child->group_id])) { $stack[] = $child->group_id; } } }', 0];
        yield 'remove a selected lost session' => ['function disconnect($keys) { foreach ($keys as $key) { if ($this->matchesSelection($key, $service, $node, $scope)) { unset($this->lostSessions[$key]); } } }', 0];
        yield 'collect and remove a selected driver' => ['function disconnect($drivers) { foreach ($drivers as $key => $driver) { if ($this->matchesSelection($key, $service, $node, $scope)) { $selected[] = $driver; unset($this->drivers[$key]); } } }', 0];
        yield 'return the first matching failure reason' => ['function reason($message, $reasons) { foreach ($reasons as $fragment => $reason) { if (str_contains($message, $fragment)) { return $reason; } } return "invalid response"; }', 0];
    }

    public function testFilteredLoopRetainsOriginalKeys(): void
    {
        $source = '<?php while (ready()) { trace(); if (fresh()) { if (valid()) { store(); } } }';
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse($source);
        $nodes[0]->stmts = array_slice($nodes[0]->stmts, 1, preserve_keys: true);
        $file = new FileFacts('filtered.php', $source, $nodes, []);

        self::assertCount(1, iterator_to_array((new PreferContinue)->checkFile($file)));
    }

    public function testReportsTheTrailingConditionWithAdvice(): void
    {
        $findings = $this->findings(<<<'PHP'
<?php

function save(array $items): void
{
    foreach ($items as $item) {
        mark($item);
        if ($item->active) {
            if ($item->fresh) {
                store($item);
            }
        }
    }
}
PHP);
        self::assertCount(1, $findings);
        self::assertSame('prefer_continue', $findings[0]->rule);
        self::assertSame(7, $findings[0]->line);
        self::assertSame(1, $findings[0]->value);
        self::assertSame(0, $findings[0]->threshold);
        self::assertStringContainsString('line 7', $findings[0]->message);
        self::assertStringContainsString('continue', $findings[0]->message);
    }

    public function testStandardRunnerEnablesTheRule(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-continue-');
        self::assertIsString($path);
        file_put_contents($path, '<?php function save(array $items): void { foreach ($items as $item) { mark($item); if ($item->active) { if ($item->fresh) { store($item); } } } }');

        try {
            $result = (new Runner)->check([$path], Soda::configure()->with(RuleCatalog::standard())->checks());
            $findings = $result->violations->filter(fn ($item): bool => $item->rule === 'prefer_continue')->values()->all();
            self::assertCount(1, $findings);
            self::assertSame($path, $findings[0]->file);
        } finally {
            unlink($path);
        }
    }

    private function findings(string $source): array
    {
        $source = str_starts_with($source, '<?php') ? $source : '<?php '.$source;
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse($source);

        return iterator_to_array((new PreferContinue)->checkFile(new FileFacts('/continue.php', $source, $nodes, [])));
    }
}
