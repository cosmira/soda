<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\Naming\CompoundVariableNameVisitor;
use Cosmira\Soda\Rules\Naming\MaxVariableNameWords;
use Cosmira\Soda\Tests\FiveRuleFixture;
use Cosmira\Soda\Tests\ParsesPhpSnippets;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PHPUnit\Framework\TestCase;

final class CompoundVariableNameVisitorTest extends TestCase
{
    use ParsesPhpSnippets;

    public function testNumberedAcronymCountsTowardsTheLimit(): void
    {
        $source = '<?php function run($HTTP2Client) { $rawUTF8File = $HTTP2Client; }';
        $issues = FiveRuleFixture::findings(new MaxVariableNameWords(maxWords: 2), $source);

        self::assertSame([3], array_column($issues, 'value'));
        self::assertStringContainsString('$rawUTF8File', $issues[0]->message);
    }

    public function testUnicodeCaseBoundariesAndLegacyBytes(): void
    {
        $source = '<?php function run($суммаЗаПериод, $HTTPКодОтвета, $legacy_'."\xff".'_value) {}';
        $issues = FiveRuleFixture::findings(new MaxVariableNameWords(maxWords: 2), $source);

        self::assertSame([3, 3, 3], array_column($issues, 'value'));
        self::assertStringContainsString('сумма, за, период', $issues[0]->message);
        self::assertStringContainsString('http, код, ответа', $issues[1]->message);
    }

    public function testFailedWordScanCannotDiscardACompoundName(): void
    {
        $source = '<?php function run() { $file'.str_repeat('A', 2000).'1Name = 1; }';
        $rule = new MaxVariableNameWords;
        self::assertSame([$rule->id()], array_column(FiveRuleFixture::findings($rule, $source), 'rule'));
        $previous = ini_set('pcre.backtrack_limit', '500');

        try {
            self::assertSame([3], array_column(FiveRuleFixture::findings($rule, $source), 'value'));
            ini_set('pcre.backtrack_limit', '5');
            $issues = FiveRuleFixture::findings($rule, $source);
        } finally {
            ini_set('pcre.backtrack_limit', $previous);
        }

        self::assertSame(['parse_error'], array_column($issues, 'rule'));
        self::assertStringContainsString('Cannot split identifier', $issues[0]->message);
    }

    public function testCollectsEachCompoundLocalAndParameterOnce(): void
    {
        $visitor = new CompoundVariableNameVisitor;
        (new NodeTraverser(new ParentConnectingVisitor(), $visitor))->traverse($this->parsePhpFile(<<<'PHP'
<?php
final class Thermometer
{
    public function __construct(public float $valueInCelsius, float $minimumTemperature { set => abs($value); }, int $retryLimit) {}

    public function display(float $temperatureInFahrenheit): void
    {
        $fileName = 'temperature.txt';
        echo $fileName;
        echo $fileName;
        $source_file_name = $fileName;
        $HTTP = 'ok';
        echo $this->valueInCelsius, $_SERVER['APP_ENV'];
    }
}
PHP));

        $occurrences = $visitor->occurrences();

        $this->assertSame(
            ['retryLimit', 'temperatureInFahrenheit', 'fileName', 'source_file_name'],
            array_map(static fn ($item): string => $item->name, $occurrences),
        );
        $this->assertSame([2, 3, 2, 3], array_map(static fn ($item): int => $item->wordCount(), $occurrences));
        $this->assertSame('Thermometer', $occurrences[0]->class);
        $this->assertSame('__construct', $occurrences[0]->method);
        $this->assertSame('display', $occurrences[1]->method);
    }

    public function testUsesSeparateLexicalScopesForSameVariableName(): void
    {
        $visitor = new CompoundVariableNameVisitor;
        (new NodeTraverser(new ParentConnectingVisitor(), $visitor))->traverse($this->parsePhpFile(<<<'PHP'
<?php
function first(): void { $fileName = 'first'; }
function second(): void { $fileName = 'second'; }
PHP));

        $this->assertCount(2, $visitor->occurrences());
        $this->assertSame(['first', 'second'], array_map(
            static fn ($item): ?string => $item->method,
            $visitor->occurrences(),
        ));
    }

    public function testRestoresMethodAndFileContextsAfterNestedDeclarations(): void
    {
        $visitor = new CompoundVariableNameVisitor;
        (new NodeTraverser(new ParentConnectingVisitor, $visitor))->traverse($this->parsePhpFile(<<<'PHP'
<?php
$fileName = 'file';

class Report
{
    function render(): void
    {
        $fileName = 'outer';
        new class {
            function render(): void { $fileName = 'anonymous'; }
        };
        $outputName = 'outer';
    }

    function export(): void { $fileName = 'next method'; }
}

$outputName = 'file';
PHP));

        $occurrences = $visitor->occurrences();
        self::assertSame(['fileName', 'fileName', 'fileName', 'outputName', 'fileName', 'outputName'], array_column($occurrences, 'name'));
        self::assertSame([null, 'Report', null, 'Report', 'Report', null], array_column($occurrences, 'class'));
        self::assertSame([null, 'render', 'render', 'render', 'export', null], array_column($occurrences, 'method'));
    }
}
