<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\Complexity\ElseBranchVisitor;
use Cosmira\Soda\Rules\Complexity\NoElseBranches;
use Cosmira\Soda\Tests\CheckFixture;
use Cosmira\Soda\Tests\ParsesPhpSnippets;
use PhpParser\NodeTraverser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NoElseBranchesTest extends TestCase
{
    use ParsesPhpSnippets;

    public function testNestedChainsKeepSourceOrderWithoutParentAttributes(): void
    {
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse(<<<'PHP'
<?php
if ($a) {
    if ($b) { return; }
    else { throw new Failure; }
} elseif ($c) {
    save();
} elseif ($d) {
    return;
} else {
    if ($e) { return; }
    else { logFailure(); }
}
PHP);

        $visitor = new ElseBranchVisitor;
        (new NodeTraverser($visitor))->traverse($nodes);

        self::assertSame([
            ['line' => 4, 'kind' => 'else'],
            ['line' => 5, 'kind' => 'elseif'],
            ['line' => 11, 'kind' => 'else'],
        ], $visitor->occurrences());
    }

    public function testReportsElseifAndElseAtTheirExactLines(): void
    {
        $result = $this->analyze(<<<'PHP'
<?php
if ($first) {
    return 1;
} elseif ($second) {
    return 2;
} else {
    return 3;
}
PHP);

        $this->assertSame(
            [['line' => 4, 'kind' => 'elseif'], ['line' => 6, 'kind' => 'else']],
            $result['metrics']['elseBranches'],
        );
        $this->assertSame([4, 6], array_map(static fn ($violation): ?int => $violation->line, $result['violations']));
        $this->assertStringContainsString('Avoid elseif', (string) $result['violations'][0]->message);
        $this->assertStringContainsString('Avoid else', (string) $result['violations'][1]->message);
    }

    public function testUnreachableStatementsDoNotReopenNestedBranches(): void
    {
        $result = $this->analyze(<<<'PHP'
            <?php
            if ($invalid) {
                if ($missing) { return false; trace(); } else { throw new Failure; }
            } else {
                save();
            }
            PHP);

        self::assertEqualsCanonicalizing([['line' => 3, 'kind' => 'else'], ['line' => 4, 'kind' => 'else']], $result['metrics']['elseBranches']);

        $jump = $this->analyze('<?php if ($x) { if ($y) { goto retry; } return false; if ($z) { retry: trace(); } } else { save(); }');
        self::assertSame([], $jump['metrics']['elseBranches']);
    }

    public function testFinallyCanExitEvenWhenTheTryAndCatchFallThrough(): void
    {
        $result = $this->analyze(<<<'PHP'
            <?php
            if ($invalid) {
                try { logFailure(); }
                catch (Exception $error) { report($error); }
                finally { throw new Failure; /* done */ }
            } else {
                save();
            }
            PHP);

        self::assertSame([['line' => 6, 'kind' => 'else']], $result['metrics']['elseBranches']);
    }

    public function testEveryCatchMustExitBeforeAnAlternativeCanMove(): void
    {
        $result = $this->analyze(<<<'PHP'
            <?php
            if ($redirect) {
                try { return route(); }
                catch (Exception $e) { throw $e; }
                finally { restoreScheme(); }
            } elseif ($retry) {
                try { return route(); }
                catch (RuntimeException $e) { throw $e; }
                catch (Exception $e) { report($e); }
            } else {
                return fallback();
            }
            PHP);

        self::assertSame([['line' => 6, 'kind' => 'elseif']], $result['metrics']['elseBranches']);
    }

    public function testReportsEveryNestedElseFromAccessCheckExample(): void
    {
        $result = $this->analyze(<<<'PHP'
<?php
function hasAccess(User $user): bool {
    if (!$user->isBanned()) {
        if ($user->isAdmin()) {
            return true;
        } else {
            if ($user->isGranted(GRANT::EDIT)) {
                return true;
            } else {
                return false;
            }
        }
    } else {
        return false;
    }
}
PHP);

        $this->assertSame([6, 9, 13], array_column($result['metrics']['elseBranches'], 'line'));
        $this->assertCount(3, $result['violations']);
    }

    public function testAllowsGuardClausesAndDoesNotConfuseOtherAlternativesWithElse(): void
    {
        $result = $this->analyze(<<<'PHP'
<?php
function hasAccess(User $user): bool {
    if ($user->isBanned()) {
        return false;
    }

    if ($user->isAdmin()) {
        return true;
    }

    try {
        $role = match ($user->role()) {
            'editor' => true,
            default => false,
        };
    } catch (RuntimeException) {
        return false;
    }

    return $role ? $user->isGranted(GRANT::EDIT) : false;
}
PHP);

        $this->assertSame([], $result['metrics']['elseBranches']);
        $this->assertSame([], $result['violations']);
    }

    /** @return array{metrics: array, violations: array} */
    private function analyze(string $source): array
    {
        $path = tempnam(sys_get_temp_dir(), 'soda_no_else_');
        $this->assertNotFalse($path);
        file_put_contents($path, $source);

        try {
            $result = CheckFixture::collect($path, [new NoElseBranches]);
        } finally {
            unlink($path);
        }

        return ['metrics' => $result['metrics'], 'violations' => $result['violations']];
    }

    #[DataProvider('pipelineRegressions')]
    public function testPipelinePreservesValidCodeAndDetectsControl(string $valid, string $invalid): void
    {
        $this->assertRulePipeline('no_else_branches', $valid, $invalid);
    }

    public static function pipelineRegressions(): iterable
    {
        yield 'all match arms exit' => [
            'if ($x) { match ($x) { 1 => exit, default => work() }; } else { skip(); }',
            'if ($x) { match ($x) { 1 => exit, default => throw new Failure }; } else { skip(); }',
        ];
        yield 'match subject runs before any arm' => [
            'if ($x) { match ($x) { default => work() }; } else { skip(); }',
            'if ($x) { match (throw new Failure) { default => work() }; } else { skip(); }',
        ];
        yield 'ternary condition runs before either branch' => [
            'if ($x) { $x ? work() : skip(); } else { report(); }',
            'if ($x) { (throw new Failure) ? work() : skip(); } else { report(); }',
        ];
        yield 'short ternary still evaluates its condition' => [
            'if ($x) { $x ?: throw new Failure; } else { skip(); }',
            'if ($x) { (throw new Failure) ?: work(); } else { skip(); }',
        ];
        yield 'compound assignment requires its right operand except for coalescing' => [
            'function total(int $total, bool $enabled) { if ($enabled) { $total ??= throw new Failure; } else { skip(); } }',
            'function total(int $total, bool $enabled) { if ($enabled) { $total += throw new Failure; } else { skip(); } }',
        ];
        yield 'comments do not change whether a branch exits' => [
            'function label($x) { if ($x) { mark(); /* recorded */ } else { skip(); } }',
            'function label($x) { if ($x) { return true; /* found */ } else { return false; } }',
        ];
        yield 'Strict policy: exhaustive branches still forbid else' => [
            'function label(bool $enabled): string { if ($enabled) { return "on"; } return "off"; }',
            'function label(bool $enabled): string { if ($enabled) { return "on"; } else { return "off"; } }',
        ];
        yield 'Strict policy: mutually exclusive cases still forbid elseif' => [
            'function label(int $status): string { if ($status === 1) { return "on"; } if ($status === 2) { return "off"; } return "unknown"; }',
            'function label(int $status): string { if ($status === 1) { return "on"; } elseif ($status === 2) { return "off"; } return "unknown"; }',
        ];
    }
}
