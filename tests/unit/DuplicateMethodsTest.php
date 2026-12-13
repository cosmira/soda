<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Rules\Design\DuplicateMethods;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DuplicateMethodsTest extends TestCase
{
    private const METHOD = <<<'PHP'
        public function total(array $items, int $min): int {
            $sum = 0;
            foreach ($items as $item) {
                if ($item >= $min) { $sum += $item; }
            }
            return $sum;
        }
        PHP;

    public function testReportsOneGroupAcrossFilesAndHonorsExclusions(): void
    {
        $renamed = str_replace(['total', '$items', '$sum'], ['amount', '$rows', '/* local */ $value'], self::METHOD);
        $files = $this->files(['First' => self::METHOD, 'Second' => $renamed, 'Third' => self::METHOD]);

        $runner = new Runner;
        $rule = new DuplicateMethods;
        $results = $runner->check($files, [$rule])->violations;
        self::assertCount(1, $results);
        $finding = $results->first();
        self::assertSame('duplicate_methods', $finding->rule);
        self::assertSame(2, $finding->value);
        self::assertSame(0, $finding->threshold);
        self::assertSame($files[1], $finding->file);
        self::assertSame('Second', $finding->class);
        self::assertSame('amount', $finding->method);
        self::assertSame(3, $finding->line);
        self::assertStringContainsString('First::total at '.$files[0].':3', $finding->message);
        self::assertStringContainsString('Third::total', $finding->message);
        self::assertTrue($runner->check($files, [$rule->exclude([$files[0], $files[2]])])->isPassing());
    }

    public function testRecognizesRepeatedPredicatesWithinOneClass(): void
    {
        $method = 'function detect($x) { return match (true) { is_int($x) => 1, $x === null => 2, default => 3 }; }';
        $files = $this->files(['Format' => $method.str_replace('detect', 'guess', $method)]);

        $results = (new Runner)->check($files, [new DuplicateMethods])->violations;
        self::assertCount(1, $results);
        self::assertSame(1, $results->first()->value);
    }

    #[DataProvider('boundaries')]
    public function testRejectsUnrelatedOrAmbiguousMethods(string $first, string $second): void
    {
        $files = $this->files(['First' => $first, 'Second' => $second]);
        self::assertTrue((new Runner)->check($files, [new DuplicateMethods])->isPassing());
    }

    public static function boundaries(): iterable
    {
        foreach (['>=' => '>', '0' => '1', '+= $item' => '+= $min', 'int $min' => 'float $min', 'public' => 'private'] as $from => $to) {
            yield $to => [self::METHOD, str_replace((string) $from, $to, self::METHOD)];
        }

        foreach (['__LINE__', 'compact("item")', '$$item', '(fn () => 1)()', '$_GET["value"]'] as $expression) {
            $method = str_replace('0', $expression, self::METHOD);
            yield $expression => [$method, $method];
        }

        foreach (['static $count = 0;', 'global $count;', 'include "local.php";', '$callable();'] as $statement) {
            $method = str_replace('$sum = 0;', $statement.' $sum = 0;', self::METHOD);
            yield $statement => [$method, $method];
        }

        $default = str_replace('int $min', 'int $min = __LINE__', self::METHOD);
        yield 'location in default' => [$default, $default];

        $lookup = 'function label($x) { return match ($x) { 1 => "a", 2 => "b", default => "" }; }';
        yield 'lookup table' => [$lookup, $lookup];
        yield 'call targets' => [str_replace('0', 'start()', self::METHOD), str_replace('0', 'end()', self::METHOD)];
        $guard = 'function skip($x) { if (!$x) { return; } send($x); }';
        yield 'single guard' => [$guard, $guard];
    }

    private function files(array $methods): array
    {
        foreach ($methods as $class => $method) {
            $file = tempnam(sys_get_temp_dir(), 'soda-copy-');
            self::assertIsString($file);
            file_put_contents($file, "<?php\nclass $class {\n$method\n}");
            $this->paths[] = $file;
        }

        return $this->paths;
    }

    private array $paths = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->paths);
    }
}
