<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Rules\Documentation\MultilineConstantPhpDoc;
use Cosmira\Soda\Rules\Documentation\MultilineMethodPhpDoc;
use Cosmira\Soda\Rules\Documentation\MultilinePropertyPhpDoc;
use Cosmira\Soda\Rules\Documentation\NoConsecutiveBlockComments;
use Cosmira\Soda\Rules\Documentation\NoVacuousDocblocks;
use Cosmira\Soda\Rules\Usage\ListOnlyArrayStrictness;
use Cosmira\Soda\Rules\Usage\NoDeprecatedClassConstants;
use Cosmira\Soda\Rules\Usage\NoNumericArrayIndex;
use Cosmira\Soda\Rules\Usage\NoTemporaryReturnVariable;
use Cosmira\Soda\Rules\Usage\OnlyListArraysAllowed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class MultilinePhpDocTest extends TestCase
{
    #[TestWith([MultilineConstantPhpDoc::class, 'public const MODE = 1;'])]
    #[TestWith([MultilinePropertyPhpDoc::class, 'public int $limit;'])]
    #[TestWith([MultilineMethodPhpDoc::class, 'public function render() {}'])]
    public function testAnonymousOwnerAndMemberHaveDistinctLines(string $rule, string $member): void
    {
        $file = $this->writeFixture("<?php\nnew class {\n    $member\n};");

        try {
            $hits = (new Runner)->check([$file], [new $rule])->violations;
            self::assertSame(['anonymous@2' => 3], $hits->pluck('line', 'class')->all());
        } finally {
            unlink($file);
        }
    }

    #[TestWith([MultilineMethodPhpDoc::class])]
    #[TestWith([NoVacuousDocblocks::class])]
    public function testInvalidUtf8IsReportedAsAParseError(string $rule): void
    {
        $file = $this->writeFixture("<?php class Task {\n/**\n * Save \xff record.\n */\npublic function run() {} }");

        try {
            $result = (new Runner)->check([$file], [new $rule]);
            self::assertSame(['parse_error'], $result->violations->pluck('rule')->all());
            self::assertSame($file, $result->violations->first()->file);
            self::assertStringContainsString('UTF-8', $result->violations->first()->message);
        } finally {
            unlink($file);
        }
    }

    #[TestWith([NoTemporaryReturnVariable::class, 'function run() { /** @var %s $item */ $item = load(); return $item; }'])]
    #[TestWith([MultilinePropertyPhpDoc::class, "class A { /**\n * Configuration.\n * @param %s \$item\n */ function __construct(public \$item) {} }"])]
    public function testLongQuotedShapeKeysDoNotExhaustTheRegexStack(string $rule, string $body): void
    {
        $type = "array{'".str_repeat('x', 50000)."': int}";
        $source = '<?php '.sprintf($body, $type);

        self::assertSame([], FiveRuleFixture::findings(new $rule, $source));
    }

    #[TestWith([NoNumericArrayIndex::class, '/** @param array{int,%s} $row */ function render(array $row) { return $row[0].$row[1]; }'])]
    #[TestWith([NoDeprecatedClassConstants::class, 'class A { /** @deprecated %s */ const OLD = 1; } echo A::OLD;'])]
    #[TestWith([NoTemporaryReturnVariable::class, 'function run() { /** @var %s $item */ $item = load(); return $item; }'])]
    #[TestWith([MultilinePropertyPhpDoc::class, "class A { /**\n * Configuration.\n * @param %s \$item\n */ function __construct(public \$item) {} }"])]
    public function testRegexExhaustionReportsAParseError(string $rule, string $body): void
    {
        $source = '<?php '.sprintf($body, str_repeat('x', 2000));
        $previous = ini_set('pcre.backtrack_limit', '500');

        try {
            $issues = FiveRuleFixture::findings(new $rule, $source);
        } finally {
            ini_set('pcre.backtrack_limit', $previous);
        }

        self::assertSame(['parse_error'], array_column($issues, 'rule'));
        self::assertStringContainsString('Cannot parse PHPDoc', $issues[0]->message);
    }

    #[TestWith([new NoConsecutiveBlockComments, '/* @formatter */ /** Description. */'])]
    #[TestWith([new OnlyListArraysAllowed(strictness: ListOnlyArrayStrictness::Strict), '/** @return array{id:int} */ function row() {}'])]
    public function testFailedCommentMatchCannotDecidePolicy(Check $rule, string $body): void
    {
        $runner = new Runner;
        $file = $this->writeFixture('<?php '.$body);
        $previous = ini_set('pcre.backtrack_limit', '0');

        try {
            $issues = $runner->check([$file], [$rule])->violations->all();
        } finally {
            ini_set('pcre.backtrack_limit', $previous);
            unlink($file);
        }

        self::assertSame(['parse_error'], array_column($issues, 'rule'));
        self::assertStringContainsString('Backtrack limit exhausted', $issues[0]->message);
    }

    public function testUnselectedMembersAreNotParsed(): void
    {
        $doc = "/**\n * Invalid \xff byte.\n */\n";
        $file = $this->writeFixture('<?php class Task {
            '.$doc.' private const KEY = 1;
            '.$doc.' private int $id;
            '.$doc.' private function run() {}
            private function __construct('.$doc.' private int $value) {}
        }');

        try {
            $result = (new Runner)->check([$file], [new MultilineMethodPhpDoc, new MultilinePropertyPhpDoc, new MultilineConstantPhpDoc]);
            self::assertCount(0, $result->violations);
        } finally {
            unlink($file);
        }
    }

    public function testBrokenDocblocksDoNotHideFindingsInOtherFiles(): void
    {
        $broken = $this->writeFixture("<?php class Task { /** Invalid \xff */ public function run() {} }");
        $valid = $this->writeFixture('<?php class Worker { public function work() {} }');

        try {
            $result = (new Runner)->check([$broken, $valid], [new MultilineMethodPhpDoc, new NoVacuousDocblocks]);
            self::assertSame(['parse_error', 'multiline_method_phpdoc'], $result->violations->pluck('rule')->all());
            self::assertSame([$broken, $valid], $result->violations->pluck('file')->all());
        } finally {
            unlink($broken);
            unlink($valid);
        }
    }

    public function testUnicodeBytesAreNotLineBreaks(): void
    {
        $file = $this->writeFixture("<?php class Task {\n/**\n * Защита хранилища.\n */\npublic function run() {} }");

        try {
            $result = (new Runner)->check([$file], [new NoVacuousDocblocks, new MultilineMethodPhpDoc]);
            self::assertCount(0, $result->violations);
        } finally {
            unlink($file);
        }
    }

    #[TestWith(["```php\n * \$this->render();\n * ```", true])]
    #[TestWith(["```php\n * @return string\n * ```\n * Render the current record.", false])]
    #[TestWith(["~~~php\n * @return string\n * ~~~~\n * Render the current record.", false])]
    #[TestWith(["```php\n * ```~\n * Render the current record.", true])]
    public function testAProseDescriptionMustBeOutsideTheCodeExample(string $body, bool $reported): void
    {
        $source = "<?php class Task {\n/**\n * {$body}\n */\npublic function run() {} }";
        $issues = FiveRuleFixture::findings(new MultilineMethodPhpDoc, $source);

        self::assertSame($reported ? ['multiline_method_phpdoc'] : [], array_column($issues, 'rule'));
    }

    #[TestWith(["```php\n * @param int \$item\n * ```", true])]
    #[TestWith(["~~~php\n * @param int \$other\n * ~~~~\n * @param int \$item Item identifier.", false])]
    #[TestWith(["@param int\n * ```php\n * \$item = load();\n * ```", true])]
    public function testPromotedPropertiesRequireParamTagsOutsideExamples(string $body, bool $reported): void
    {
        $source = "<?php class Task {\n/**\n * Initialize the task.\n * {$body}\n */\npublic function __construct(public int \$item) {} }";
        $issues = FiveRuleFixture::findings(new MultilinePropertyPhpDoc, $source);

        self::assertSame($reported ? ['multiline_property_phpdoc'] : [], array_column($issues, 'rule'));
    }

    public function testPublicMethodRequiresMultilinePhpDocByDefault(): void
    {
        $file = $this->writeFixture(<<<'PHP'
<?php
final class SomeClass
{
    public function missing(): void {}

    /** This is one line. */
    public function oneLine(): void {}

    // This is not PHPDoc.
    public function ordinaryComment(): void {}

    /**
     * Explain the method contract.
     */
    public function documented(): void {}
}
PHP);

        try {
            $violations = CheckFixture::forRule(new MultilineMethodPhpDoc(), $this->context($file));

            $this->assertCount(3, $violations);
            $this->assertSame('multiline_method_phpdoc', $violations->first()->rule);
            $this->assertSame('missing', $violations->first()->method);
        } finally {
            unlink($file);
        }
    }

    public function testMethodVisibilityCanBeConfigured(): void
    {
        $file = $this->writeFixture(<<<'PHP'
<?php
final class SomeClass
{
    public function publicMethod(): void {}

    protected function protectedMethod(): void {}

    private function privateMethod(): void {}
}
PHP);

        try {
            $violations = CheckFixture::forRule(new MultilineMethodPhpDoc(['protected', 'private']), $this->context($file));

            $this->assertCount(2, $violations);
            $this->assertSame(['protectedMethod', 'privateMethod'], $violations->map->method->all());
        } finally {
            unlink($file);
        }
    }

    public function testInterfaceMethodsAreChecked(): void
    {
        $file = $this->writeFixture(<<<'PHP'
<?php
interface Contract
{
    public function run(): void;
}
PHP);

        try {
            $violations = CheckFixture::forRule(new MultilineMethodPhpDoc(), $this->context($file));

            $this->assertCount(1, $violations);
            $this->assertSame('Contract', $violations->first()->class);
            $this->assertSame('run', $violations->first()->method);
        } finally {
            unlink($file);
        }
    }

    public function testPublicPropertyRequiresMultilinePhpDocByDefault(): void
    {
        $file = $this->writeFixture(<<<'PHP'
<?php
final class SomeClass
{
    public string $missing;

    /** This is one line. */
    public string $oneLine;

    // This is not PHPDoc.
    public string $ordinaryComment;

    /**
     * The configured API endpoint.
     */
    public string $documented;
}
PHP);

        try {
            $violations = CheckFixture::forRule(new MultilinePropertyPhpDoc(), $this->context($file));

            $this->assertCount(3, $violations);
            $this->assertSame('multiline_property_phpdoc', $violations->first()->rule);
            $this->assertNull($violations->first()->method);
        } finally {
            unlink($file);
        }
    }

    public function testPropertyVisibilityCanBeConfigured(): void
    {
        $file = $this->writeFixture(<<<'PHP'
<?php
final class SomeClass
{
    public string $publicProperty;

    protected string $protectedProperty;

    private string $privateProperty;
}
PHP);

        try {
            $violations = CheckFixture::forRule(new MultilinePropertyPhpDoc(['private']), $this->context($file));

            $this->assertCount(1, $violations);
            $this->assertStringContainsString('privateProperty', $violations->first()->message);
        } finally {
            unlink($file);
        }
    }

    public function testAllDocumentationRulesReportEveryUndocumentedMember(): void
    {
        $file = $this->writeFixture(<<<'PHP'
<?php
final class SomeClass
{
    public const MISSING = 1;
    public string $missing;
    public function missing(): void {}
}
PHP);

        try {
            $context = $this->context($file);
            $violations = CheckFixture::run([new MultilineMethodPhpDoc(), new MultilinePropertyPhpDoc(), new MultilineConstantPhpDoc()], $context[1]);

            $this->assertCount(3, $violations);
            $this->assertSame([
                'multiline_method_phpdoc',
                'multiline_property_phpdoc',
                'multiline_constant_phpdoc',
            ], $violations->pluck('rule')->all());
        } finally {
            unlink($file);
        }
    }

    public function testPublicConstantRequiresMultilinePhpDocByDefault(): void
    {
        $file = $this->writeFixture(<<<'PHP'
<?php
final class SomeClass
{
    public const MISSING = 1;

    /** This is one line. */
    public const ONE_LINE = 2;

    // This is not PHPDoc.
    public const ORDINARY_COMMENT = 3;

    /**
     * A documented public constant.
     */
    public const DOCUMENTED = 4;

    private const PRIVATE_CONSTANT = 5;
}
PHP);

        try {
            $violations = CheckFixture::forRule(new MultilineConstantPhpDoc(), $this->context($file));

            $this->assertCount(3, $violations);
            $this->assertSame('multiline_constant_phpdoc', $violations->first()->rule);
            $this->assertSame('SomeClass', $violations->first()->class);
            $this->assertNull($violations->first()->method);
            $this->assertStringContainsString('constant::MISSING', $violations->first()->message);
        } finally {
            unlink($file);
        }
    }

    public function testConstantVisibilityReportsEverySelectedDeclaration(): void
    {
        $file = $this->writeFixture(<<<'PHP'
<?php
final class SomeClass
{
    public const PUBLIC_CONSTANT = 1;
    protected const PROTECTED_CONSTANT = 2;
    private const PRIVATE_CONSTANT = 3;
}
PHP);

        try {
            $violations = CheckFixture::forRule(new MultilineConstantPhpDoc(
                ['protected', 'private'],
            ), $this->context($file));

            $this->assertCount(2, $violations);
            $this->assertStringContainsString('PROTECTED_CONSTANT', $violations->first()->message);
            $this->assertStringContainsString('PRIVATE_CONSTANT', $violations->last()->message);
        } finally {
            unlink($file);
        }
    }

    public function testConstantsInInterfacesTraitsAndEnumsAreCheckedButEnumCasesAreIgnored(): void
    {
        $file = $this->writeFixture(<<<'PHP'
<?php
interface Contract
{
    public const INTERFACE_CONSTANT = 1;
}

trait SharedValues
{
    protected const TRAIT_CONSTANT = 2;
}

enum Status
{
    case Ready;

    private const ENUM_CONSTANT = 3;
}
PHP);

        try {
            $violations = CheckFixture::forRule(new MultilineConstantPhpDoc(
                ['public', 'protected', 'private'],
            ), $this->context($file));

            $this->assertCount(3, $violations);
            $this->assertSame(
                ['INTERFACE_CONSTANT', 'TRAIT_CONSTANT', 'ENUM_CONSTANT'],
                $violations->map(static function ($violation): string {
                    $message = (string) $violation->message;
                    preg_match('/::([A-Z_]+)/', $message, $matches);

                    return $matches[1];
                })->all(),
            );
        } finally {
            unlink($file);
        }
    }

    public function testOneDocumentedDeclarationCoversEveryConstantInIt(): void
    {
        $file = $this->writeFixture(<<<'PHP'
<?php
final class SomeClass
{
    /**
     * Related bounds for one domain concept.
     */
    public const MIN = 1, MAX = 10;
}
PHP);

        try {
            $violations = CheckFixture::forRule(new MultilineConstantPhpDoc(), $this->context($file));

            $this->assertCount(0, $violations);
        } finally {
            unlink($file);
        }
    }

    #[DataProvider('descriptionBlocks')]
    public function testAllRulesRequireDescriptionBeforeTags(string $body, bool $valid): void
    {
        $comment = "/**\n".$body."\n */";
        $file = $this->writeFixture("<?php\nfinal class Example {\n"
            .$comment."\npublic const LIMIT = 3;\n"
            .$comment."\npublic int $"."limit;\n"
            .$comment."\npublic function execute(): void {}\n}");

        try {
            foreach ([new MultilineMethodPhpDoc(), new MultilinePropertyPhpDoc(), new MultilineConstantPhpDoc()] as $rule) {
                $violations = CheckFixture::collect($file, [$rule])['violations'];
                self::assertCount($valid ? 0 : 1, $violations, $rule->id());
                if (! $valid) {
                    self::assertStringContainsString('description before any tags', $violations[0]->message);
                }
            }
        } finally {
            unlink($file);
        }
    }

    public static function descriptionBlocks(): iterable
    {
        yield 'test tag only' => [' * @test', false];
        yield 'unknown tag only' => [' * @тест', false];
        yield 'type tags only' => [' * @param int $'."limit\n * @return void\n * @var int", false];
        yield 'tag description only' => [' * @return int Number of attempts.', false];
        yield 'tag continuation' => [" * @return int\n * Number of attempts.", false];
        yield 'blank block' => [" *\n * ", false];
        yield 'punctuation only' => [' * ... --- !!!', false];
        yield 'numbers only' => [' * 123', false];
        yield 'empty summary before tag' => [" * ...\n * @test\n * Verify delivery.", false];
        yield 'summary' => [' * Limit the number of retry attempts.', true];
        yield 'summary and tags' => [" * Limit the number of retry attempts.\n *\n * @var int", true];
        yield 'Russian summary' => [" * Ограничивает число повторных попыток.\n * @var int", true];
        yield 'Cyrillic character ending in byte 0x85' => [' * х', true];
        yield 'Chinese summary' => [' * 限制重试次数。', true];
        yield 'unstarred summary' => ['Limit the number of retry attempts.', true];
        yield 'blank lines before summary' => [" *\n * Limit the number of retry attempts.\n * @var int", true];
    }

    private function writeFixture(string $contents): string
    {
        $file = tempnam(sys_get_temp_dir(), 'soda-phpdoc-');
        $this->assertIsString($file);
        file_put_contents($file, $contents);

        return $file;
    }

    private function context(string $file): array
    {
        return [CheckFixture::checks(), [
            $file => [
                'file_loc'      => 1,
                'classes_count' => 0,
                'classes'       => [],
                'methods'       => [],
                'namespaces'    => [],
            ],
        ]];
    }
}
