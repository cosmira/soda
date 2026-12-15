<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Complexity\NoUselessConcat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NoUselessConcatTest extends TestCase
{
    #[TestWith(['sprintf("Field %s requires a ", $field) . ($numeric ? "number" : "string")', 1])]
    #[TestWith(['\sprintf("Used %d%%", $value) . "!"', 1])]
    #[TestWith(['sprintf("%s", $name) . "100%"', 1])]
    #[TestWith(['sprintf("%s", $name) . $tail', 0])]
    #[TestWith(['sprintf("%s", $name) . (choose() ? "a" : "b")', 0])]
    #[TestWith(['sprintf("%s", $name) . ($flag ? "a" : suffix())', 0])]
    #[TestWith(['sprintf("%s", $name) . ($flag ?: "b")', 0])]
    #[TestWith(['sprintf("%s", $name, $unused) . "a"', 0])]
    #[TestWith(['sprintf("%s %s", $name) . "a"', 0])]
    #[TestWith(['sprintf("%1\$s", $name) . "a"', 0])]
    #[TestWith(['sprintf(format: "%s", value: $name) . "a"', 0])]
    #[TestWith(['sprintf("%s: %d", $name, $value) . "a"', 1])]
    #[TestWith(['sprintf("%03d", $value) . "a"', 0])]
    #[TestWith(['sprintf($format, $name) . "a"', 0])]
    #[TestWith(['sprintf("%s", ...$args) . "a"', 0])]
    #[TestWith(['sprintf(...) . "a"', 0])]
    #[TestWith(['Vendor\sprintf("%s", $name) . "a"', 0])]
    #[TestWith(['$formatter->sprintf("%s", $name) . "a"', 0])]
    #[TestWith(["sprintf('%s', 1) .\n'end'", 0])]
    public function testFormatSuffix(string $expression, int $count): void
    {
        $findings = FiveRuleFixture::findings(new NoUselessConcat, '<?php namespace App; echo '.$expression.';');
        self::assertCount($count, $findings);
        foreach ($findings as $finding) {
            self::assertStringContainsString('sprintf', $finding->message);
        }
    }

    public function testLocalFunctionCannotSupplyANativeFormatContract(): void
    {
        $source = <<<'PHP'
<?php
namespace App;
function sprintf($format, $value) { return $value; }
echo sprintf("%s", $name) . "!";
echo \sprintf("%s", $name) . "!";
PHP;
        $findings = FiveRuleFixture::findings(new NoUselessConcat, $source);
        self::assertCount(1, $findings);
        self::assertSame(5, $findings[0]->line);
    }

    #[DataProvider('expressions')]
    public function testLiteralBoundaries(string $expression, int $count): void
    {
        self::assertCount($count, FiveRuleFixture::findings(new NoUselessConcat, '<?php $value = '.$expression.';'));
    }

    public static function expressions(): array
    {
        return [
            ["'hello' . ' world'", 1],
            ["'hello' . \" world\"", 1],
            ["'' . ''", 1],
            ["'a' . 'b' . 'c'", 1],
            ["('a' . 'b') . ('c' . 'd')", 2],
            ["'a' .\n'b'", 0],
            ["'a' . \$value", 0],
            ["\$value . ''", 0],
            ["'a' . value()", 0],
            ["'a' . 1", 0],
            ["\"hello \$name\" . ' world'", 0],
            ["'a' . SUFFIX", 0],
            ["'a'", 0],
        ];
    }

    public function testDiagnosticAndCatalog(): void
    {
        $rule = new NoUselessConcat;
        $findings = FiveRuleFixture::findings($rule, "<?php\nfunction run() {\n    return 'hello' . ' world';\n}");
        self::assertCount(1, $findings);
        self::assertSame('no_useless_concat', $findings[0]->rule);
        self::assertSame(3, $findings[0]->line);
        self::assertSame(1, $findings[0]->value);
        self::assertSame(0, $findings[0]->threshold);
        self::assertStringContainsString('literal', $findings[0]->message);
        self::assertSame([], $rule->requiredAnalyses());
        self::assertSame(NoUselessConcat::class, RuleCatalog::standardDefinitions()[$rule->id()]['class']);
    }
}
