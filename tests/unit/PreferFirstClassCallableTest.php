<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Usage\PreferFirstClassCallable;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PreferFirstClassCallableTest extends TestCase
{
    #[TestWith(['fn (string $x): string => $this->clean($x)', 1])]
    #[TestWith(['fn ($items) => array_map(fn (string $x): string => $this->clean($x), $items)', 0])]
    #[TestWith(['function ($items) { return array_map(fn (string $x): string => $this->clean($x), $items); }', 0])]
    #[TestWith(['fn (string $x): string => $this->clean(trim($x))', 0])]
    #[TestWith(['fn (string $x): string => $this->clean($other)', 0])]
    #[TestWith(['fn (int $x): string => $this->clean($x)', 0])]
    #[TestWith(['fn (string $x): bool => $this->clean($x)', 0])]
    #[TestWith(['fn (string &$x): string => $this->clean($x)', 0])]
    #[TestWith(['fn (string $x): string => $this->clean(value: $x)', 0])]
    #[TestWith(['fn (string $x): string => $this->missing($x)', 0])]
    #[TestWith(['fn (string $x): string => $other->clean($x)', 0])]
    #[TestWith(['fn (string $x): string => $this->clean($x, true)', 0])]
    #[TestWith(['fn (string $x = "a"): string => $this->clean($x)', 0])]
    #[TestWith(['fn (string ...$x): string => $this->clean(...$x)', 0])]
    #[TestWith(['fn (string $x): string => $this->clean(...)', 0])]
    #[TestWith(['$this->clean(...)', 0])]
    public function testFindings(string $code, int $count): void
    {
        $source = <<<'PHP'
<?php
class Names
{
    private function clean(string $value): string
    {
        return trim($value);
    }

    public function all(array $names): array
    {
        return array_map(%s, $names);
    }
}
PHP;
        $findings = FiveRuleFixture::findings(new PreferFirstClassCallable, sprintf($source, $code));
        self::assertCount($count, $findings);
        foreach ($findings as $finding) {
            self::assertSame('prefer_first_class_callable', $finding->rule);
            self::assertSame(11, $finding->line);
            self::assertSame(1, $finding->value);
            self::assertSame(0, $finding->threshold);
        }
    }

    #[TestWith(['public function clean(string $value): string'])]
    #[TestWith(['private static function clean(string $value): string'])]
    #[TestWith(['private function clean(string &$value): string'])]
    #[TestWith(['private function clean(string $value, bool $trim = true): string'])]
    public function testSkipsIncompatibleTargets(string $declaration): void
    {
        $source = '<?php class Names { '.$declaration.' { return $value; }
            public function all($names) { return array_map(fn (string $x): string => $this->clean($x), $names); } }';
        self::assertSame([], FiveRuleFixture::findings(new PreferFirstClassCallable, $source));
    }

    #[TestWith(['public static function accept(Item $value): bool', 1])]
    #[TestWith(['public static function accept(\Domain\Item $value): bool', 1])]
    #[TestWith(['public static function accept(\Other\Item $value): bool', 0])]
    #[TestWith(['public static function accept(Row $value): bool', 0])]
    #[TestWith(['public static function accept(Item ...$value): bool', 0])]
    #[TestWith(['public static function accept(#[SensitiveParameter] Item $value): bool', 0])]
    #[TestWith(['private static function accept(Item $value): bool', 0])]
    #[TestWith(['protected static function accept(Item $value): bool', 0])]
    #[TestWith(['public function accept(Item $value): bool', 0])]
    #[TestWith(['public static function accept(Item &$value): bool', 0])]
    #[TestWith(['public static function &accept(Item $value): bool', 0])]
    #[TestWith(['public static function accept(Item $value): int', 0])]
    #[TestWith(['public static function accept(Item $value, $flag = false): bool', 0])]
    public function testStaticTargetInAnotherFile(string $signature, int $count): void
    {
        $target = tempnam(sys_get_temp_dir(), 'soda-target-');
        $caller = tempnam(sys_get_temp_dir(), 'soda-caller-');

        try {
            file_put_contents($target, '<?php namespace Lib; use Domain\Item; use Other\Item as Row; final class Filter { '.$signature.' { return true; } }');
            file_put_contents($caller, <<<'PHP'
<?php
namespace App;
use Lib\Filter as Test;
use Domain\Item as Row;
class Table {
    public static function select(array $rows) {
        return array_filter($rows, static fn (Row $row): bool => Test::accept($row));
    }
}
PHP);
            $rule = new PreferFirstClassCallable;
            foreach ([[$caller, $target], [$target, $caller]] as $files) {
                $findings = (new Runner)->check($files, [$rule])->violations->all();
                self::assertCount($count, $findings);
                foreach ($findings as $finding) {
                    self::assertSame($caller, $finding->file);
                    self::assertSame(7, $finding->line);
                    self::assertStringContainsString('Test::accept(...)', $finding->message);
                }
            }

            self::assertCount(0, (new Runner)->check([$caller], [$rule])->violations);
            self::assertCount(0, (new Runner)->check([$caller, $target], [$rule->exclude([$target])])->violations);
        } finally {
            unlink($caller);
            unlink($target);
        }
    }

    #[TestWith(['self::clean($x)', 1])]
    #[TestWith(['static::clean($x)', 0])]
    #[TestWith(['self::clean(trim($x))', 0])]
    #[TestWith(['self::clean(value: $x)', 0])]
    #[TestWith(['self::clean(...)', 0])]
    #[TestWith(['self::clean(...$x)', 0])]
    #[TestWith(['$type::clean($x)', 0])]
    public function testStaticForwarder(string $call, int $expected): void
    {
        $source = '<?php class Names {
            private static function clean(string $value): string { return trim($value); }
            public static function all($names) { return array_map(static fn (string $x): string => '.$call.', $names); } }';
        self::assertCount($expected, FiveRuleFixture::findings(new PreferFirstClassCallable, $source));
    }

    #[TestWith(['if ($enabled) { %s }', 0])]
    #[TestWith(['%s', 1])]
    #[TestWith(['%1$s %1$s', 0])]
    public function testNamedTargetMustBeUniqueAndUnconditional(string $template, int $count): void
    {
        $declaration = 'class Filter { public static function clean(string $value): string { return trim($value); } }';
        $source = '<?php '.sprintf($template, $declaration).' array_map(static fn (string $x): string => Filter::clean($x), $rows);';
        self::assertCount($count, FiveRuleFixture::findings(new PreferFirstClassCallable, $source));
    }

    public function testStandardRule(): void
    {
        self::assertSame(PreferFirstClassCallable::class, RuleCatalog::standardDefinitions()['prefer_first_class_callable']['class']);
    }
}
