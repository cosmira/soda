<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Support\FnmatchPathExclusion;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class FnmatchPathExclusionTest extends TestCase
{
    public function testRejectsOversizedPatternsBeforeMatching(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FnmatchPathExclusion([str_repeat('*', PHP_MAXPATHLEN)], []);
    }

    public function testRelativeMaskCanExceedTheLimitAfterResolution(): void
    {
        $mask = './'.str_repeat('*', PHP_MAXPATHLEN - 3);
        $this->expectException(\InvalidArgumentException::class);
        new FnmatchPathExclusion([$mask], []);
    }

    public function testRejectsInvalidPrefixesBeforeResolvingThem(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new FnmatchPathExclusion([], ["app\0"]);
    }

    public function testCandidateLengthIsMeasuredInBytes(): void
    {
        $matcher = new FnmatchPathExclusion(['*'], []);
        self::assertTrue($matcher->isExcludedPath(str_repeat('a', PHP_MAXPATHLEN - 1)));
        $this->expectException(\InvalidArgumentException::class);
        $matcher->isExcludedPath(str_repeat('é', intdiv(PHP_MAXPATHLEN, 2)));
    }

    public function testFilesystemRootIncludesAbsolutePathsButAnEmptyPrefixDoesNot(): void
    {
        self::assertTrue((new FnmatchPathExclusion([], ['/']))->isExcludedPath(__FILE__));
        self::assertFalse((new FnmatchPathExclusion([], ['']))->isExcludedPath(__FILE__));
    }

    public function testExcludesWhenPathIsUnderPrefix(): void
    {
        $dir = sys_get_temp_dir().'/soda-fnmatch-prefix-'.uniqid();
        mkdir($dir, 0700, true);
        $file = $dir.'/X.php';
        touch($file);

        $policy = new FnmatchPathExclusion([], [$dir]);

        $this->assertTrue($policy->isExcludedPath($file));

        unlink($file);
        rmdir($dir);
    }

    #[TestWith(['Foo.php', 'src\\Foo.php', true])]
    #[TestWith(['src\\*.php', 'src/Foo.php', true])]
    #[TestWith(['src\\*.php', 'src\\nested\\Foo.php', false])]
    #[TestWith(['src\\*.php', 'src*.php', false])]
    public function testPathSeparatorsInFileMasks(string $mask, string $file, bool $expected): void
    {
        self::assertSame($expected, (new FnmatchPathExclusion([$mask], []))->isExcludedPath($file));
    }

    #[TestWith(['tests/unit/Fnmatch*.php'])]
    #[TestWith(['tests\\unit\\Fnmatch*.php'])]
    public function testRelativeMasksMatchAbsoluteFilesOnlyInTheirDirectory(string $mask): void
    {
        $policy = new FnmatchPathExclusion([$mask], []);

        self::assertTrue($policy->isExcludedPath(__FILE__));
        self::assertFalse($policy->isExcludedPath(dirname(__DIR__).'/other/'.basename(__FILE__)));
    }

    public function testExcludesWhenBasenameMatchesPattern(): void
    {
        $dir = sys_get_temp_dir().'/soda-fnmatch-base-'.uniqid();
        mkdir($dir, 0700, true);
        $file = $dir.'/FooRequest.php';
        touch($file);

        $policy = new FnmatchPathExclusion(['*Request.php'], []);

        $this->assertTrue($policy->isExcludedPath($file));

        unlink($file);
        rmdir($dir);
    }
}
