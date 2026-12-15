<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Support\FnmatchPathExclusion;
use PHPUnit\Framework\TestCase;

final class FnmatchPathExclusionTest extends TestCase
{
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

    public function testRelativeMasksMatchAbsoluteFilesOnlyInTheirDirectory(): void
    {
        $policy = new FnmatchPathExclusion(['tests/unit/Fnmatch*.php'], []);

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
