<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use PHPUnit\Framework\TestCase;

final class LaravelAuditCorpusTest extends TestCase
{
    public function testEveryReviewedFindingBelongsToThePinnedSource(): void
    {
        $manifest = $this->read('packages.json');
        $sources = [];
        foreach ($manifest['packages'] as $package) {
            foreach ($package['files'] as $file) {
                $sources[$package['name']][$file['path']] = $file['sha256'];
            }
        }
        self::assertCount(6, $sources);
        $ids = [];
        foreach ($this->read('findings.json')['findings'] as $finding) {
            self::assertArrayNotHasKey($finding['id'], $ids);
            $ids[$finding['id']] = true;
            self::assertSame('confirmed_policy_violation', $finding['review']['status']);
            self::assertSame($sources[$finding['package']][$finding['diagnostic']['file']], $finding['review']['evidence']['source_sha256']);
        }
    }

    public function testCurrentDiagnosticsReferToPinnedFiles(): void
    {
        $count = 0;
        foreach ($this->read('packages.json')['packages'] as $package) {
            $files = array_column($package['files'], 'sha256', 'path');
            foreach (StandardDiagnostics::reviewed($package['name']) as $row) {
                self::assertArrayHasKey($row['file'], $files);
                $count++;
            }
        }

        self::assertSame(1818, $count);
    }

    public function testInstalledCorpusMatchesEveryReviewedDiagnostic(): void
    {
        $mapping = getenv('SODA_LARAVEL_CORPUS');
        if ($mapping === false || $mapping === '') {
            self::markTestSkipped('Set SODA_LARAVEL_CORPUS to a JSON file mapping package names to installed package roots.');
        }
        $roots = json_decode(file_get_contents($mapping), true, flags: JSON_THROW_ON_ERROR);
        foreach ($this->read('packages.json')['packages'] as $package) {
            self::assertArrayHasKey($package['name'], $roots);
            $root = realpath($roots[$package['name']]);
            self::assertNotFalse($root);
            $files = [];
            $hashes = [];
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $path = $file->getPathname();
                    $files[] = $path;
                    $hashes[substr($path, strlen($root) + 1)] = hash_file('sha256', $path);
                }
            }
            $expectedHashes = array_column($package['files'], 'sha256', 'path');
            ksort($hashes);
            ksort($expectedHashes);
            self::assertSame($expectedHashes, $hashes, $package['name'].' source snapshot changed; re-audit required');
            StandardDiagnostics::assertMatches($package['name'], $root, $files);
        }
    }

    private function read(string $name): array
    {
        return json_decode(file_get_contents(__DIR__.'/../../docs/research/laravel-audit/'.$name), true, flags: JSON_THROW_ON_ERROR);
    }
}
