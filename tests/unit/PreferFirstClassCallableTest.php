<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Usage\PreferFirstClassCallable;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class PreferFirstClassCallableTest extends TestCase
{
    #[TestWith(['fn (string $x): string => $this->clean($x)', 1])]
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

    public function testStandardRule(): void
    {
        self::assertSame(PreferFirstClassCallable::class, RuleCatalog::standardDefinitions()['prefer_first_class_callable']['class']);
    }
}
