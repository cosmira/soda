<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Usage\NoRenamedParameters;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NoRenamedParametersTest extends TestCase
{
    #[TestWith(['interface Base { function run($file); } enum Task implements Base { case Start; function run($facts) {} }', 1])]
    #[TestWith(['interface Base { function run($file); } class Child implements Base { function run($facts) {} }', 1])]
    #[TestWith(['class Base { protected function run($file) {} } class Child extends Base { protected function run($File) {} }', 1])]
    #[TestWith(['class Base { private function run($file) {} } class Child extends Base { function run($facts) {} }', 0])]
    #[TestWith(['interface Base { function run($file); } interface Child extends Base { function run($file, $extra = null); }', 0])]
    #[TestWith(['interface Base { function run($file); } interface Child extends Base { function RUN($facts); }', 1])]
    #[TestWith(['class Base { function __construct($file) {} } class Child extends Base { function __construct($facts) {} }', 0])]
    #[TestWith(['interface Base { function __construct($file); } class Child implements Base { function __construct($facts) {} }', 1])]
    #[TestWith(['interface Base { function run(...$files); } class Child implements Base { function run(...$args) {} }', 0])]
    #[TestWith(['interface Base { function run($file); } class Child implements Base { function run(...$args) {} }', 0])]
    #[TestWith(['class Child extends Missing { function run($file) {} }', 0])]
    #[TestWith(['interface A { function run($x); } interface B { function run($y); } class C implements A, B { function run($x) {} }', 0])]
    #[TestWith(['class A extends B {} class B extends A { function run($x) {} }', 0])]
    #[TestWith(['abstract class Base { abstract function __construct($id); } class Child extends Base { function __construct($key) {} }', 1])]
    #[TestWith(['interface A { function run($x); } interface B extends A {} class C implements A, B { function run($y) {} }', 1])]
    #[TestWith(['interface A { function run($x); } class C implements A { function run($x, $extra = null) {} }', 0])]
    #[TestWith(['interface A { function run($x); } class C implements A { function run($y) {} } class C implements A { function run($z) {} }', 0])]
    #[TestWith(['abstract class Bag implements ArrayAccess { function offsetGet($index): mixed {} }', 1])]
    #[TestWith(['class Bag extends ArrayObject { function offsetGet($index): mixed {} }', 1])]
    #[TestWith(['class Bag extends ArrayObject { function offsetGet($key): mixed {} }', 0])]
    #[TestWith(['class Bag extends ArrayObject { function __construct($items) {} }', 0])]
    #[TestWith(['interface Lookup { function offsetGet($key); } abstract class Bag implements ArrayAccess, Lookup { function offsetGet($index): mixed {} }', 0])]
    #[TestWith(['interface A { function run($x); } trait T { function run($y) {} } class C implements A { use T; function run($x) {} }', 0])]
    #[TestWith(['interface A { function run($x); } trait T { function run($y) {} } trait U { use T; } class C implements A { use U; }', 1])]
    #[TestWith(['interface A { function run($x); } trait T { function work($y) {} } class C implements A { use T { work as run; } }', 1])]
    #[TestWith(['interface A { function run($x); } trait T { function run($y) {} } trait U { function run($x) {} } class C implements A { use T, U { U::run insteadof T; } }', 0])]
    #[TestWith(['interface A { function run($x); } interface B { function run($z); } trait T { function run($y) {} } class C implements A { use T; } class D implements B { use T; }', 0])]
    #[TestWith(['interface A { function run($x); } trait T { function run(...$args) {} } class C implements A { use T; }', 0])]
    #[TestWith(['interface A { function run($x); } trait T { private function work($y) {} } class C implements A { use T { work as public run; } }', 1])]
    #[TestWith(['interface A { function run($x); } trait T { function run($y) {} } trait T { function run($z) {} } class C implements A { use T; }', 0])]
    #[TestWith(['interface A { function run($x); } trait T { function run($y) {} } class C implements A { use T; function run($z) {} }', 1])]
    public function testOverrideBoundaries(string $code, int $count): void
    {
        self::assertCount($count, FiveRuleFixture::findings(new NoRenamedParameters, '<?php '.$code));
    }

    public function testSharedImplementationIsReportedOnceAtTheTraitParameter(): void
    {
        $contract = tempnam(sys_get_temp_dir(), 'soda-contract');
        $trait = tempnam(sys_get_temp_dir(), 'soda-trait');

        try {
            file_put_contents($contract, <<<'PHP'
                <?php
                interface Enumerable { function pipeThrough($pipes); }
                class Collection implements Enumerable { use Shared\Values; }
                class LazyCollection implements Enumerable { use Shared\Values; }
                PHP);
            file_put_contents($trait, <<<'PHP'
                <?php
                namespace Shared;
                trait Values {
                    public function pipeThrough(
                        $callbacks
                    ) {}
                }
                PHP);
            foreach ([[$trait, $contract], [$contract, $trait]] as $files) {
                $result = (new Runner)->check($files, [new NoRenamedParameters]);
                self::assertCount(1, $result->violations);
                $issue = $result->violations->first();
                self::assertSame($trait, $issue->file);
                self::assertSame(5, $issue->line);
                self::assertSame('Shared\\Values', $issue->class);
                self::assertSame('pipeThrough', $issue->method);
                self::assertStringContainsString('$pipes', $issue->message);
                self::assertStringContainsString('$callbacks', $issue->message);
            }
        } finally {
            unlink($trait);
            unlink($contract);
        }
    }

    public function testComposerInterfaceIsReadWithoutExecutingDependencyCode(): void
    {
        $directory = sys_get_temp_dir().'/soda-names-'.bin2hex(random_bytes(6));
        mkdir($directory);
        $source = $directory.'/Local.php';
        $dependency = $directory.'/Writer.php';
        $composer = $directory.'/composer.json';

        try {
            file_put_contents($composer, json_encode(['autoload' => ['psr-4' => ['Vendor\\' => './']]], JSON_THROW_ON_ERROR));
            file_put_contents($source, '<?php class Local implements Vendor\Writer { public function save($path) {} }');
            file_put_contents($dependency, <<<'PHP'
<?php
namespace Vendor;
throw new \LogicException('The dependency must not run.');
interface Writer { public function save($file); }
PHP);
            $result = (new Runner)->check([$source], [new NoRenamedParameters]);
            self::assertCount(1, $result->violations);
            self::assertSame($source, $result->violations->first()->file);
            self::assertStringContainsString('$file', $result->violations->first()->message);
        } finally {
            unlink($source);
            unlink($dependency);
            unlink($composer);
            rmdir($directory);
        }
    }

    public function testNamesAreComparedByPositionAcrossFiles(): void
    {
        $base = tempnam(sys_get_temp_dir(), 'soda-base');
        $child = tempnam(sys_get_temp_dir(), 'soda-child');

        try {
            file_put_contents($base, '<?php namespace Domain; interface Writer { function save($id, $file); } interface Store extends Writer {}');
            file_put_contents($child, <<<'PHP'
<?php
namespace App;
use Domain\Store as Storage;
final class Local implements Storage {
    public function save($id,
        $path) {}
}
PHP);
            $rule = new NoRenamedParameters;
            $result = (new Runner)->check([$child, $base], [$rule]);
            self::assertCount(1, $result->violations);
            $issue = $result->violations->first();
            self::assertSame('no_renamed_parameters', $issue->rule);
            self::assertSame($child, $issue->file);
            self::assertSame(6, $issue->line);
            self::assertSame('App\Local', $issue->class);
            self::assertSame('save', $issue->method);
            self::assertStringContainsString('$file', $issue->message);
            self::assertStringContainsString('$path', $issue->message);
            self::assertFalse(RuleCatalog::definitions()[$rule->id()]['standard']);
        } finally {
            unlink($base);
            unlink($child);
        }
    }
}
