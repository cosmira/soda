<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Usage\NoDeprecatedClassConstants;
use Cosmira\Soda\Support\ConfigException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NoDeprecatedClassConstantsTest extends TestCase
{
    #[TestWith(['Legacy::OLD', 1])]
    #[TestWith(['Legacy::{"OLD"}', 1])]
    #[TestWith(['Legacy::{"old"}', 0])]
    #[TestWith(['Legacy::{$name}', 0])]
    #[TestWith(['\Demo\legacy::OLD', 1])]
    #[TestWith(['Legacy::OTHER', 1])]
    #[TestWith(['Legacy::old', 0])]
    #[TestWith(['Legacy::LIVE', 0])]
    #[TestWith(['Legacy::TEXT', 0])]
    #[TestWith(['Legacy::class', 0])]
    #[TestWith(['$class::OLD', 0])]
    #[TestWith(['Unknown::OLD', 0])]
    public function testNamedReference(string $expression, int $count): void
    {
        $source = <<<'PHP'
<?php
namespace Demo;
class Legacy {
    /** @deprecated Use LIVE. */
    public const OLD = 1, OTHER = 2;
    public const LIVE = 3;
    /** A note about @deprecated syntax. */
    public const TEXT = 4;
}
PHP;
        $issues = FiveRuleFixture::findings(new NoDeprecatedClassConstants, $source."\necho ".$expression.';');
        self::assertCount($count, $issues);
        foreach ($issues as $issue) {
            self::assertSame(10, $issue->line);
            self::assertSame('no_deprecated_class_constants', $issue->rule);
            self::assertStringContainsString('Use LIVE.', $issue->message);
        }
    }

    #[TestWith(['class A { /** @deprecated-note custom */ const OLD = 1; }'])]
    #[TestWith(['if ($flag) { class A { const OLD = 1; } } else { class A { /** @deprecated */ const OLD = 2; } }'])]
    public function testRequiresAnUnambiguousDeprecatedDeclaration(string $declaration): void
    {
        $issues = FiveRuleFixture::findings(new NoDeprecatedClassConstants, '<?php '.$declaration.' echo A::OLD;');
        self::assertCount(0, $issues);
    }

    #[TestWith(["\n"])]
    #[TestWith(["\r\n"])]
    #[TestWith(["\r"])]
    public function testDeprecationNoteEndsAtTheFirstLine(string $newline): void
    {
        $doc = implode($newline, ['/**', ' * Old name.', ' * @deprecated Use LIVE.', ' * More details.', ' */']);
        $issues = FiveRuleFixture::findings(new NoDeprecatedClassConstants, '<?php class A { '.$doc.' const OLD = 1; } echo A::OLD;');

        self::assertSame(['A::OLD is deprecated. Use LIVE.'], array_column($issues, 'message'));
    }

    #[TestWith(["/**\n  @deprecated Use LIVE.\n */", 'A::OLD is deprecated. Use LIVE.'])]
    #[TestWith(["/**\n@deprecated\n*/", 'A::OLD is deprecated.'])]
    public function testTagWithoutLeadingAsterisk(string $doc, string $message): void
    {
        $issues = FiveRuleFixture::findings(new NoDeprecatedClassConstants, '<?php class A { '.$doc.' const OLD = 1; } echo A::OLD;');

        self::assertSame([$message], array_column($issues, 'message'));
    }

    #[TestWith(["/**\n * ```php\n * @deprecated Example tag.\n * ```\n */", []])]
    #[TestWith(["/**\n * ~~~text\n * @deprecated Example tag.\n * ~~~~\n * @deprecated Use LIVE.\n */", ['A::OLD is deprecated. Use LIVE.']])]
    #[TestWith(["/**\n * ```text\n * @deprecated Example tag.\n */", []])]
    public function testOnlyTagsOutsideFencedExamplesMarkTheConstant(string $doc, array $messages): void
    {
        $issues = FiveRuleFixture::findings(new NoDeprecatedClassConstants, '<?php class A { '.$doc.' const OLD = 1; } echo A::OLD;');

        self::assertSame($messages, array_column($issues, 'message'));
    }

    public function testProjectResolutionDoesNotRequireAutoloading(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-decl');
        $use = tempnam(sys_get_temp_dir(), 'soda-use');

        try {
            file_put_contents($path, <<<'PHP'
<?php
namespace Domain;
interface Prices {
    /** @deprecated */
    public const OLD = 1;
}
throw new \LogicException('This file must never execute');
PHP);
            file_put_contents($use, '<?php use Domain\Prices as Rates; echo Rates::OLD;');
            $rule = new NoDeprecatedClassConstants;
            $result = (new Runner)->check([$use, $path], [$rule]);
            self::assertCount(1, $result->violations);
            self::assertSame($use, $result->violations->first()->file);
            self::assertStringContainsString('Domain\Prices::OLD', $result->violations->first()->message);
            file_put_contents($path, '<?php namespace Domain; interface Prices { public const OLD = 1; }');
            self::assertCount(0, (new Runner)->check([$use, $path], [$rule])->violations);
        } finally {
            unlink($path);
            unlink($use);
        }
    }

    #[TestWith(['class', 'self', 1])]
    #[TestWith(['class', 'static', 0])]
    #[TestWith(['final class', 'static', 1])]
    #[TestWith(['class', 'parent', 1])]
    public function testLexicalOwner(string $kind, string $owner, int $count): void
    {
        $source = sprintf(<<<'PHP'
<?php
class Base {
    /** @deprecated */
    public const OLD = 1;
}
%s Child extends Base {
    /**
     * @deprecated Use NEW_VALUE.
     */
    public const OLD = 2;
    public function read() { return %s::OLD; }
}
PHP, $kind, $owner);

        self::assertCount($count, FiveRuleFixture::findings(new NoDeprecatedClassConstants, $source));
    }

    public function testDependencyIsParsedWithoutExecutingIt(): void
    {
        $directory = sys_get_temp_dir().'/soda-constants-'.bin2hex(random_bytes(6));
        mkdir($directory);
        $source = $directory.'/read.php';
        $dependency = $directory.'/Price.php';
        $composer = $directory.'/composer.json';

        try {
            file_put_contents($composer, json_encode(['autoload' => ['psr-4' => ['Vendor\\' => './']]], JSON_THROW_ON_ERROR));
            file_put_contents($source, '<?php echo Vendor\Price::OLD;');
            file_put_contents($dependency, <<<'PHP'
<?php
namespace Vendor;
throw new \LogicException('The dependency must not run.');
class Price {
    /** @deprecated Use CURRENT. */
    public const OLD = 1;
}
PHP);
            $rule = new NoDeprecatedClassConstants;
            $result = (new Runner)->check([$source], [$rule]);
            self::assertCount(1, $result->violations);
            self::assertStringContainsString('Use CURRENT.', $result->violations->first()->message);
            file_put_contents($composer, json_encode([
                'autoload'     => ['psr-4' => ['Vendor\\' => './']],
                'autoload-dev' => ['psr-4' => ['Vendor\\' => '']],
            ], JSON_THROW_ON_ERROR));
            self::assertCount(1, (new Runner)->check([$source], [$rule])->violations);
            mkdir($directory.'/other');

            try {
                copy($dependency, $directory.'/other/Price.php');
                file_put_contents($composer, json_encode([
                    'autoload' => ['psr-4' => ['Vendor\\' => ['./', 'other/']]],
                ], JSON_THROW_ON_ERROR));
                self::assertCount(0, (new Runner)->check([$source], [$rule])->violations);
            } finally {
                unlink($directory.'/other/Price.php');
                rmdir($directory.'/other');
            }

            file_put_contents($dependency, "<?php namespace Vendor; class Price { /**\n@deprecated\n*/ const OLD = 1; }");
            self::assertCount(1, (new Runner)->check([$source], [$rule])->violations);

            self::assertFalse(RuleCatalog::definitions()[$rule->id()]['standard']);
            file_put_contents($dependency, '<?php class Invalid {');
            $this->expectException(ConfigException::class);
            $this->expectExceptionMessage('Price.php: Syntax error');
            (new Runner)->check([$source], [$rule]);
        } finally {
            unlink($source);
            unlink($dependency);
            unlink($composer);
            rmdir($directory);
        }
    }
}
