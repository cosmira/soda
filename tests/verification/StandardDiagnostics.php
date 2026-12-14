<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Reporting\QualityJsonReportFormatter;
use Cosmira\Soda\Reporting\RuleMetadata;
use PHPUnit\Framework\Assert;

final class StandardDiagnostics
{
    public static function reviewed(string $package): array
    {
        $path = __DIR__.'/../../docs/research/standard-2.3/'.str_replace('/', '-', $package).'.jsonl';
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        Assert::assertNotEmpty($lines, $package);

        return array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);
    }

    public static function assertMatches(string $package, string $root, array $files): void
    {
        sort($files);
        $result = (new Runner)->check($files, Soda::configure()->with(RuleCatalog::standard())->checks());
        $report = (new QualityJsonReportFormatter(new RuleMetadata(RuleCatalog::definitions())))->format($result);
        $actual = [];
        foreach ($report['violations'] as $diagnostic) {
            Assert::assertStringStartsWith($root.'/', $diagnostic['file']);
            $diagnostic['file'] = substr($diagnostic['file'], strlen($root) + 1);
            if ($diagnostic['rule'] === 'no_dependency_cycles') {
                $diagnostic['message'] = str_replace($root.'/', '', $diagnostic['message']);
            }

            $actual[] = $diagnostic;
        }

        Assert::assertSame(
            self::canonical(self::reviewed($package)),
            self::canonical($actual),
            $package.' diagnostic multiset changed. Review each difference.',
        );
    }

    private static function canonical(array $diagnostics): array
    {
        $rows = [];
        foreach ($diagnostics as $diagnostic) {
            ksort($diagnostic);
            $rows[] = json_encode($diagnostic, JSON_THROW_ON_ERROR);
        }

        sort($rows);

        return $rows;
    }
}
