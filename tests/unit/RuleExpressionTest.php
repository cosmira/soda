<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Support\ConfigException;
use Cosmira\Soda\Support\RuleExpression;
use Phplrt\Compiler\Compiler;
use Phplrt\Compiler\Generator\TargetPhpVersion;
use Phplrt\Contracts\Parser\Exception\RuntimeExceptionInterface;
use Phplrt\Source\FileSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class RuleExpressionTest extends TestCase
{
    #[TestWith(['method where args > "three"', "Rule at line 1, byte column 14: Field 'args' requires a finite number."])]
    #[TestWith(['class where name == 3', "Rule at line 1, byte column 13: Field 'name' requires a string."])]
    public function testOperandTypeErrorPreservesTheFieldAndLocation(string $expression, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($message);
        new RuleExpression($expression);
    }

    #[TestWith(['١٢'])]
    #[TestWith(['1２'])]
    #[TestWith(['0.５'])]
    public function testNonAsciiDigitsCannotChangeThresholds(string $literal): void
    {
        $this->expectException(ConfigException::class);
        new RuleExpression('method where args == '.$literal);
    }

    public function testIntegerThresholdsKeepAdjacentValuesDistinct(): void
    {
        $limit = PHP_INT_MAX;
        self::assertTrue((new RuleExpression('file where loc == '.$limit))->isMatch(['loc' => $limit]));
        self::assertFalse((new RuleExpression('file where loc == '.$limit))->isMatch(['loc' => $limit - 1]));
        self::assertTrue((new RuleExpression('file where loc < '.$limit))->isMatch(['loc' => $limit - 1]));
    }

    public function testDecimalThresholdsDoNotRoundIntegerFacts(): void
    {
        $upperBound = -(float) PHP_INT_MIN;
        $threshold = sprintf('%.1F', $upperBound);

        self::assertTrue((new RuleExpression('file where loc < '.$threshold))->isMatch(['loc' => PHP_INT_MAX]));
        self::assertFalse((new RuleExpression('file where loc == '.$threshold))->isMatch(['loc' => PHP_INT_MAX]));
        self::assertTrue((new RuleExpression('file where loc > '.PHP_INT_MAX))->isMatch(['loc' => $upperBound]));
        self::assertTrue((new RuleExpression('file where loc == '.PHP_INT_MIN))->isMatch(['loc' => (float) PHP_INT_MIN]));
        self::assertTrue((new RuleExpression('file where loc > -'.$threshold))->isMatch(['loc' => PHP_INT_MIN + 1]));
        self::assertTrue((new RuleExpression('file where loc > '.sprintf('%.1F', -2 * $upperBound)))->isMatch(['loc' => PHP_INT_MIN]));

        $large = 1 << (PHP_INT_SIZE * 8 - 2);
        self::assertTrue((new RuleExpression('file where loc > '.sprintf('%.1F', (float) $large)))->isMatch(['loc' => $large + 1]));
    }

    #[TestWith([-1, '<', '-0.5'])]
    #[TestWith([0, '>', '-0.5'])]
    #[TestWith([0, '<', '0.5'])]
    #[TestWith([1, '>', '0.5'])]
    public function testFractionalThresholdsRetainTheirOrdering(int $value, string $operator, string $threshold): void
    {
        self::assertTrue((new RuleExpression('file where loc '.$operator.' '.$threshold))->isMatch(['loc' => $value]));
    }

    public function testOverflowingIntegerCannotBecomeARoundedThreshold(): void
    {
        $this->expectException(ConfigException::class);
        new RuleExpression('file where loc == '.PHP_INT_MAX.'0');
    }

    #[TestWith([''])]
    #[TestWith(['-'])]
    public function testOverflowingDecimalIdentifiesTheLiteral(string $sign): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('line 1, byte column 19: Decimal outside the PHP floating-point range.');
        new RuleExpression('file where loc == '.$sign.str_repeat('9', 310).'.0');
    }

    #[TestWith([''])]
    #[TestWith(['-'])]
    public function testNonzeroThresholdCannotSilentlyBecomeZero(string $sign): void
    {
        $prefix = 'file where loc == '.$sign.'0.'.str_repeat('0', 340);
        self::assertTrue((new RuleExpression($prefix))->isMatch(['loc' => 0]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('line 1, byte column 19');
        new RuleExpression($prefix.'1');
    }

    public function testInvalidUnicodeEscapeIdentifiesTheStringLiteral(): void
    {
        try {
            new RuleExpression("file where path == \"valid\" or\r\n  path == \"\\ud800\"");
            self::fail('Expected an invalid string.');
        } catch (ConfigException $error) {
            self::assertStringContainsString('line 2, byte column 11', $error->getMessage());
            self::assertInstanceOf(\JsonException::class, $error->getPrevious());
        }
    }

    #[DataProvider('expressions')]
    public function testExpressions(string $source, array $row, bool $expected): void
    {
        $this->assertSame($expected, (new RuleExpression($source))->isMatch($row));
    }

    public static function expressions(): iterable
    {
        yield ['file where loc == -0002', ['loc' => -2], true];
        yield ['file where loc == -0', ['loc' => 0], true];
        yield ['file where loc == '.PHP_INT_MIN, ['loc' => PHP_INT_MIN], true];
        yield ['method where args == 002', ['args' => 2.0], true];
        yield ['method where args == 2.0', ['args' => 2], true];
        yield ['method where complexity > 10 and nesting > 2', ['complexity' => 11, 'nesting' => 3], true];
        yield ['method where complexity > 10 and nesting > 2', ['complexity' => 10, 'nesting' => 3], false];
        yield ['method where args == 1 or args == 2 and loc > 10', ['args' => 1, 'loc' => 0], true];
        yield ['method where (args == 1 or args == 2) and loc > 10', ['args' => 1, 'loc' => 0], false];
        yield ['method where not not args >= 2', ['args' => 2], true];
        yield ['file where loc <= 2.5 and loc > -1', ['loc' => 2.5], true];
        yield ['method where args != 2 and args < 4', ['args' => 3], true];
        yield ['class where name matches "App\\\\Domain\\\\*"', ['name' => 'App\\Domain\\Order'], true];
        yield ['class where depends_on matches "Illuminate\\\\*"', ['depends_on' => ['Vendor\\Client', 'Illuminate\\Database\\Model']], true];
        yield ['class where depends_on matches "Foo"', ['depends_on' => ['Foo', 'Bar']], true];
        yield ['class where not depends_on matches "Illuminate\\\\*"', ['depends_on' => []], true];
        yield ['file where path != "123"', ['path' => '0123'], true];
        yield ['file where path == "a\\nb"', ['path' => "a\nb"], true];
        // Boolean evaluation short-circuits; the second fact is deliberately absent.
        yield ['method where args == 0 or loc > 5', ['args' => 0], true];
        yield ['method where args > 0 and loc > 5', ['args' => 0], false];
    }

    #[TestWith(["method where\n  loc > @", 'line 2, byte column 9'])]
    #[TestWith(["method where\r  loc > @", 'line 2, byte column 9'])]
    #[TestWith(["method where\r\n  loc > @", 'line 2, byte column 9'])]
    #[TestWith(["method where\r\n\r  loc > @", 'line 3, byte column 9'])]
    #[TestWith(['method where loc >', 'line 1, byte column 19'])]
    public function testSyntaxErrorPreservesTheCauseAndLocation(string $source, string $location): void
    {
        try {
            new RuleExpression($source);
            self::fail('Expected a syntax error.');
        } catch (ConfigException $error) {
            self::assertStringContainsString($location, $error->getMessage());
            self::assertInstanceOf(RuntimeExceptionInterface::class, $error->getPrevious());
        }
    }

    #[DataProvider('invalidExpressions')]
    public function testInvalidExpressionsFailBeforeAnalysis(string $source): void
    {
        $this->expectException(ConfigException::class);
        new RuleExpression($source);
    }

    public static function invalidExpressions(): iterable
    {
        foreach (['', 'project where loc > 1', 'method where unknown > 1', 'file where args > 2',
            'method where args > "2"', 'file where path > "src"', 'method where loc matches "*"',
            'class where depends_on == "Foo"', 'class where depends_on matches 1', 'method where args > 1 trailing',
            'method where args > 1 §', 'method where args >', 'method where (args > 1',
            'method where args > 1); system("id")', 'file where path == "\\q"',
            'method where args > 1 andrew', 'method where args > 1 or',
            'file where cbs > 0', 'file where wcd > 0', 'file where lcf > 0',
            'file where irs > 0', 'file where vbi > 0', 'file where col > 0',
        ] as $source) {
            yield [$source];
        }
    }

    public function testGlobRejectsNullBytesAtCompilation(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('line 1, byte column 12');
        new RuleExpression('file where path matches "src\u0000*"');
    }

    public function testGlobRespectsTheNativeByteLimitAfterDecoding(): void
    {
        $prefix = str_repeat('a', PHP_MAXPATHLEN - 2);
        $valid = new RuleExpression('file where path matches "'.$prefix.'\u002a"');
        self::assertTrue($valid->isMatch(['path' => $prefix.'b']));

        $this->expectException(ConfigException::class);
        new RuleExpression('file where not path matches "'.$prefix.'ab"');
    }

    public function testLongCandidateCannotInvertAFailedGlob(): void
    {
        $rule = new RuleExpression('class where not depends_on matches "*"');
        $this->expectException(\LogicException::class);
        $rule->isMatch(['depends_on' => [str_repeat('X', PHP_MAXPATHLEN)]]);
    }

    #[TestWith(['file where loc != 0', ['loc' => NAN]])]
    #[TestWith(['file where loc > 0', ['loc' => INF]])]
    #[TestWith(['file where not loc >= 0', ['loc' => -INF]])]
    #[TestWith(['class where depends_on matches "*"', ['depends_on' => ['Foo', null]]])]
    #[TestWith(['class where not depends_on matches "*"', ['depends_on' => ['Foo', "Bar\0"]]])]
    #[TestWith(['file where loc == 0', ['loc' => null]])]
    #[TestWith(['file where loc > 0', ['loc' => '1']])]
    #[TestWith(['class where depends_on matches "*"', ['depends_on' => 'Foo']])]
    #[TestWith(['class where name matches "*"', ['name' => ['Foo']]])]
    #[TestWith(['class where depends_on matches "*"', ['depends_on' => [null]]])]
    public function testMalformedFactsCannotProduceAMatch(string $expression, array $row): void
    {
        $this->expectException(\LogicException::class);
        (new RuleExpression($expression))->isMatch($row);
    }

    public function testSemanticErrorContainsLocation(): void
    {
        $this->expectExceptionMessage("line 2, byte column 3: Unknown method field 'unknown'");
        new RuleExpression("method where\n  unknown > 1");
    }

    public function testRequiredAnalysesAreDeduplicated(): void
    {
        $rule = new RuleExpression('method where nesting < 5 or nesting > 10');
        $this->assertSame(['nesting'], $rule->requiredAnalyses());
        $this->assertSame([], (new RuleExpression('class where methods > 5'))->requiredAnalyses());
    }

    public function testMissingFactsNeverSilentlyPass(): void
    {
        $this->expectException(\LogicException::class);
        (new RuleExpression('method where args > 2'))->isMatch([]);
    }

    public function testCommittedGrammarMatchesTheSource(): void
    {
        $root = __DIR__.'/../..';
        $compiler = (new Compiler)->load(
            FileSource::createFromPathname($root.'/resources/rules.pp3'),
        );
        $generated = $compiler->generate()->withTargetPhpVersion(TargetPhpVersion::Php82);
        $committed = str_replace("\r\n", "\n", (string) file_get_contents($root.'/resources/rules.php'));
        $this->assertSame($committed, (string) $generated);
    }

    public function testExcessiveExpressionIsRejected(): void
    {
        $this->expectException(ConfigException::class);
        new RuleExpression(str_repeat(' ', 8193));
    }
}
