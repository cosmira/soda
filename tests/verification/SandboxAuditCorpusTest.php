<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use PHPUnit\Framework\TestCase;

final class SandboxAuditCorpusTest extends TestCase
{
    public function testReviewCoversEveryIncomingFinding(): void
    {
        $sources = $this->read('sources.json');
        $findings = $this->read('findings.json')['findings'];
        $hashes = array_column($sources['files'], 'sha256', 'path');
        self::assertCount($sources['after'], $findings);
        self::assertSame($sources['before'], count($findings) + count($this->read('resolved.json')) + count($this->read('policy-changes.json')));
        $ids = [];
        foreach ($findings as $finding) {
            self::assertArrayNotHasKey($finding['id'], $ids);
            $ids[$finding['id']] = true;
            self::assertSame('confirmed_policy_violation', $finding['review']['status']);
            self::assertSame($hashes[$finding['diagnostic']['file']], $finding['review']['evidence']['source_sha256']);
            self::assertNotEmpty($finding['review']['evidence']['observation']);
        }
    }

    public function testCurrentDiagnosticsReferToPinnedFiles(): void
    {
        $files = array_column($this->read('sources.json')['files'], 'sha256', 'path');
        $rows = StandardDiagnostics::reviewed('sandbox');
        self::assertCount(156, $rows);
        foreach ($rows as $row) {
            self::assertArrayHasKey($row['file'], $files);
        }
    }

    public function testInstalledSandboxMatchesTheReviewedSnapshot(): void
    {
        $location = getenv('SODA_SANDBOX_ROOT');
        if ($location === false || $location === '') {
            self::markTestSkipped('Set SODA_SANDBOX_ROOT to the Sandbox checkout for the complete corpus check.');
        }
        $root = realpath($location);
        self::assertNotFalse($root);
        $sources = $this->read('sources.json');
        $hashes = [];
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
                $hashes[substr($file->getPathname(), strlen($root) + 1)] = hash_file('sha256', $file->getPathname());
            }
        }
        ksort($hashes);
        self::assertSame(array_column($sources['files'], 'sha256', 'path'), $hashes, 'Source changed: review required before accepting diagnostics.');
        $framework = $sources['framework'];
        self::assertSame($framework['sha256'], hash_file('sha256', $root.'/vendor/laravel/framework/'.$framework['file']));
        StandardDiagnostics::assertMatches('sandbox', $root, $files);
    }

    private function read(string $file): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../docs/research/sandbox-audit/'.$file), true, flags: JSON_THROW_ON_ERROR);
    }
}
