<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Usage\NoReassignedParameters;
use InvalidArgumentException;
use PhpParser\Node\ArgPlaceholder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NoReassignedParametersTest extends TestCase
{
    #[TestWith(['set', 1])]
    #[TestWith(['set(string $value)', 1])]
    #[TestWith(['set(string $input)', 0])]
    #[TestWith(['get', 0])]
    public function testPropertyHookInput(string $hook, int $expected): void
    {
        $body = $hook === 'get' ? 'return $value;' : '$this->title = $value;';
        $source = '<?php class Book { public string $title { '.$hook.' { $value = "fixed"; '.$body.' } } }';

        self::assertCount($expected, FiveRuleFixture::findings(new NoReassignedParameters, $source));
        self::assertSame([], FiveRuleFixture::findings(new NoReassignedParameters(['value']), $source));
    }

    #[TestWith(['string', 0])]
    #[TestWith(['int', 0])]
    #[TestWith(['float', 0])]
    #[TestWith(['bool', 0])]
    #[TestWith(['array', 1])]
    #[TestWith(['object', 1])]
    public function testOnlyScalarCastsNormalizeAnInput(string $cast, int $expected): void
    {
        $source = '<?php function run($input) { $input = ('.$cast.') $input; }';

        self::assertCount($expected, FiveRuleFixture::findings(new NoReassignedParameters, $source));
    }

    public function testCreatingACallableDoesNotNormalizeTheInput(): void
    {
        $calls = ['trim(...)'];
        if (class_exists(ArgPlaceholder::class)) {
            $calls[] = 'trim($input, ?)';
        }

        foreach ($calls as $call) {
            self::assertCount(1, FiveRuleFixture::findings(new NoReassignedParameters, '<?php function run($input) { $input = '.$call.'; }'));
        }
    }

    #[TestWith(['?string $column = null, int $id', 1])]
    #[TestWith(['?string $column = null, int $limit = 1, int $id', 1])]
    #[TestWith(['int $id, ?string $column = null, int ...$values', 0])]
    #[TestWith(['?string $column = null, int $limit = 1', 0])]
    public function testCoalescingRequiresAnOmittableParameter(string $parameters, int $expected): void
    {
        $source = '<?php function run('.$parameters.') { $column ??= column(); }';

        self::assertCount($expected, FiveRuleFixture::findings(new NoReassignedParameters, $source));
    }

    #[TestWith(['trim', 1])]
    #[TestWith(['\trim', 0])]
    #[TestWith(['clean', 0])]
    public function testLocalFunctionOnlyShadowsTheUnqualifiedCall(string $function, int $expected): void
    {
        $source = '<?php namespace App; use function trim as clean;
            function trim($text) { return $text; }
            function run($input) { $input = '.$function.'($input); }';

        self::assertCount($expected, FiveRuleFixture::findings(new NoReassignedParameters, $source));
    }

    #[TestWith(['/* heading */;', 0])]
    #[TestWith(['/* heading */; observe();', 2])]
    public function testOnlyExecutableStatementsEndTheEntryNormalizationPrefix(string $prefix, int $expected): void
    {
        $source = '<?php function run($input, $label) { '.$prefix.'
            $input = trim($input);
            /* next input */;
            $label = trim($label);
            return [$input, $label];
        }';

        self::assertCount($expected, FiveRuleFixture::findings(new NoReassignedParameters, $source));
    }

    public function testOptionalInputMayBeInitializedOnceAtEntry(): void
    {
        $source = '<?php function run(?string $column = null) { $column ??= column(); $column ??= other(); }';
        self::assertCount(1, FiveRuleFixture::findings(new NoReassignedParameters, $source));
        self::assertCount(2, FiveRuleFixture::findings(new NoReassignedParameters(allowInputNormalization: false), $source));
    }

    #[DataProvider('bodies')]
    public function testBindingWritesAndPermittedMutation(string $body, int $count): void
    {
        self::assertCount($count, FiveRuleFixture::findings(new NoReassignedParameters, '<?php function run($input) { '.$body.' }'));
    }

    public function testNativeOutputRequiresAResolvedInvocation(): void
    {
        $source = '<?php namespace App; use function parse_str as parse;
            function run($input) {
                parse_str("x=1", $input);
                parse("x=1",
                    result: $input);
            }';
        $findings = FiveRuleFixture::findings(new NoReassignedParameters, $source);
        self::assertSame([5], array_column($findings, 'line'));

        if (class_exists(ArgPlaceholder::class)) {
            self::assertSame([], FiveRuleFixture::findings(new NoReassignedParameters, '<?php function run($input) { return preg_match(?, "a", $input); }'));
        }
    }

    public function testRemovingABindingIsDifferentFromAssigningANewValue(): void
    {
        $findings = FiveRuleFixture::findings(new NoReassignedParameters, <<<'PHP'
            <?php
            function restore(array $data, string $label): void {
                unset($data['key']);
                unset($data);
                $label = 'restored';
            }
            PHP);

        self::assertCount(2, $findings);
        self::assertSame(4, $findings[0]->line);
        self::assertStringContainsString('Parameter $data is unset.', $findings[0]->message);
        self::assertStringContainsString('reference cycle', $findings[0]->message);
        self::assertStringNotContainsString('Keep the input available', $findings[0]->message);
        self::assertStringContainsString('Parameter $label is rebound.', $findings[1]->message);
    }

    #[TestWith(['$input =& $other; $input = 1;', 0])]
    #[TestWith(['global $input; $input = 1;', 0])]
    #[TestWith(['$input =& $items[$input++]; $input = 1;', 1])]
    #[TestWith(['try { run(); unset($input); $input++; } catch (Exception) { $input++; } finally { $input++; }', 2])]
    #[TestWith(['switch ($kind) { case 0: unset($input); $input++; break; default: $input++; }', 1])]
    #[TestWith(['if ($swap) { unset($input); $input++; }', 0])]
    #[TestWith(['if ($swap) { $input =& $other; $input++; } else { $input++; }', 1])]
    #[TestWith(['if ($swap) { global $input; $input++; } elseif ($keep) { $input++; } $input++;', 2])]
    #[TestWith(['if ($swap) { unset($input); $f = function () use (&$input) { $input++; }; } $input++;', 1])]
    #[TestWith(['foreach ($items as $item) { unset($input); $input++; } $input++;', 1])]
    #[TestWith(['if ($swap) { $input =& $other; } $input = 1;', 1])]
    #[TestWith(['$input =& $other; $f = function () use (&$input) { $input++; };', 0])]
    #[TestWith(['foreach ($items[$input++] as &$input) { $input++; }', 1])]
    #[TestWith(['foreach ($items as $input => &$other) { $input++; }', 2])]
    #[TestWith(['foreach ($items as &$input) { $input++; }', 0])]
    #[TestWith(['foreach ($items as &$input) {} $input++;', 1])]
    #[TestWith(['foreach ($items as $input) { $input++; }', 2])]
    #[TestWith(['foreach ($items as [&$input]) { $input++; }', 0])]
    #[TestWith(['foreach ($items as [&$input]) {} $input++;', 1])]
    #[TestWith(['foreach ($items as [$input]) { $input++; }', 2])]
    #[TestWith(['[&$input] = $items; $input++;', 0])]
    #[TestWith(['list(, list(&$input)) = $items; $input++;', 0])]
    #[TestWith(['[&$input] = $items[$input++]; $input++;', 1])]
    #[TestWith(['[$input, &$input] = $items; $input++;', 1])]
    #[TestWith(['[&$input, $input] = $items; $input++;', 0])]
    #[TestWith(['foreach ($items as $input => &$input) { $input++; }', 0])]
    #[TestWith(['foreach ($items as $input => [&$input]) { $input++; }', 0])]
    #[TestWith(['[[&$input]] = $items; $input++;', 0])]
    #[TestWith(['foreach ($items as $keys[$input++] => &$input) {}', 0])]
    #[TestWith(['foreach ($items as $keys[$input++] => [&$input]) {}', 0])]
    #[TestWith(['foreach ($items as $keys[$input++] => &$other) {}', 1])]
    public function testCapturedWritesFollowTheReferenceBinding(string $body, int $count): void
    {
        $source = '<?php function run($input) { $f = function () use (&$input) { '.$body.' }; }';

        self::assertCount($count, FiveRuleFixture::findings(new NoReassignedParameters, $source));
    }

    public function testSelfReferenceKeepsTheOriginalCapture(): void
    {
        $findings = FiveRuleFixture::findings(new NoReassignedParameters, <<<'PHP'
            <?php
            function run($input) {
                $f = function () use (&$input) {
                    $input =& $input;
                    $input++;
                };
            }
            PHP);

        self::assertSame([5], array_column($findings, 'line'));
    }

    public function testRemovingACapturedReferenceOnlyDetachesTheLocalName(): void
    {
        $findings = FiveRuleFixture::findings(new NoReassignedParameters, <<<'PHP'
            <?php
            function restore($input) {
                (function () use (&$input) {
                    $input = read();
                    unset($input);
                    $input = localValue();
                })();
                unset($input);
            }
            PHP);

        self::assertSame([4, 8], array_column($findings, 'line'));
    }

    public function testUnsetEvaluatesOffsetsBeforeDetachingALaterReference(): void
    {
        $findings = FiveRuleFixture::findings(new NoReassignedParameters, <<<'PHP'
            <?php
            function restore($position) {
                (function () use (&$position) {
                    $items = ['a', 'b'];
                    unset($items[$position++], $position);
                    $position = 100;
                })();
                (function () use (&$position) {
                    unset($position, $items[$position++]);
                })();
            }
            PHP);

        self::assertSame([5], array_column($findings, 'line'));
        self::assertStringContainsString('Parameter $position is rebound.', $findings[0]->message);
    }

    public static function bodies(): array
    {
        return [
            ['str_replace("a", "b", "a", $input);', 1],
            ['str_ireplace("a", "b", "A", $input);', 1],
            ['preg_replace("/a/", "b", "a", -1, $input);', 1],
            ['preg_filter("/a/", "b", "a", -1, $input);', 1],
            ['preg_replace_callback("/a/", fn () => "b", "a", -1, $input);', 1],
            ['preg_replace_callback_array(["/a/" => fn () => "b"], "a", -1, $input);', 1],
            ['str_replace("a", "b", $input);', 0],
            ['preg_replace("/a/", "b", "a", $input);', 0],
            ['parse_str(...$args, result: $input);', 1],
            ['parse_str(...$input);', 0],
            ['parse_str(string: $input, result: $output);', 0],
            ['\PREG_MATCH("/a/", "a", $input);', 1],
            ['preg_match(matches: $input, subject: $input, pattern: "/a/");', 1],
            ['preg_match("/a/", "a", $input->matches);', 0],
            ['$fill = function () use (&$input) { parse_str("x=1", $input); };', 1],
            ['preg_match("/a/", "a", $input);', 1],
            ['preg_match_all(matches: $input, subject: "a", pattern: "/a/");', 1],
            ['similar_text("a", "b", percent: $input);', 1],
            ['parse_str("x=1", $input);', 1],
            ['preg_match("/a/", $input, $matches);', 0],
            ['preg_match("/a/", "a", $input[0]);', 0],
            ['preg_match("/a/", "a", ...$input);', 0],
            ['preg_match(...);', 0],
            ['Other\preg_match("/a/", "a", $input);', 0],
            ['$input = $input;', 1],
            ['$input = (string) trim(string: (string) strtolower($input));', 0],
            ['$input = (string) trim(string: (string) strtolower($other));', 1],
            ['$input = trim((array) $input);', 1],
            ['$input = str_replace(["a"], "b", $input);', 0],
            ['$input = str_replace("a", ["b"], $input);', 1],
            ['$input = str_replace(subject: $input, replace: ["b"], search: "a");', 1],
            ['$input = str_replace("a", search: "b", subject: $input);', 1],
            ['$input = str_replace(["a"], subject: $input, replace: ["b"]);', 0],
            ['$input = trim($input, string: $input);', 1],
            ['$input = trim(string: $input, "a");', 1],
            ['$input = trim(characters: "a", string: $input);', 0],
            ['$input = trim("a", string: $input);', 1],
            ['$input = trim(str_replace("a", ["b"], $input));', 1],
            ['$input = str_replace(["a", 1, 2.5], ["b", 3, 4.5], $input);', 0],
            ['$input = str_replace(["key" => "a"], [1 => "b"], $input);', 0],
            ['$input = str_replace([], [], $input);', 0],
            ['$input = str_replace(subject: $input, replace: ["b"], search: ["a"]);', 0],
            ['$input = trim(str_replace(["a"], "b", $input));', 0],
            ['$input = str_replace(["a"], "b", $input); $input = str_replace(["b"], "c", $input);', 1],
            ['work(); $input = str_replace(["a"], "b", $input);', 1],
            ['$input = str_replace([$other], "b", $input);', 1],
            ['$input = str_replace([search()], "b", $input);', 1],
            ['$input = str_replace([search() => "a"], "b", $input);', 1],
            ['$input = str_replace([&$other], "b", $input);', 1],
            ['$input = str_replace([... ["a"]], "b", $input);', 1],
            ['$input = str_replace([["a"]], "b", $input);', 1],
            ['$input = str_replace([null], "b", $input);', 1],
            ['$input = str_replace([true], "b", $input);', 1],
            ['$later = function () use (&$input) { $input = str_replace(["a"], "b", $input); };', 1],
            ['$input = trim($input, ["a"]);', 1],
            ['$input = str_replace(search: ["a"], unknown: "b", subject: $input);', 1],
            ['$input = str_replace(unknown: ["a"], replace: "b", subject: $input);', 1],
            ['$input = normalize($input);', 1],
            ['$input += 1;', 1],
            ['$input ??= fallback();', 1],
            ['$input =& $other;', 1],
            ['++$input; $input++; --$input; $input--;', 4],
            ['unset($input);', 1],
            ['foreach ($items as $input) {}', 1],
            ['foreach ($items as $input => $other) {}', 1],
            ['foreach ($items as &$input) {}', 1],
            ['foreach ($items as [$input, $other]) {}', 1],
            ['try { work(); } catch (Exception $input) {}', 1],
            ['try { work(); } catch (Exception) {}', 0],
            ['[$input, $other] = pair();', 1],
            ['[&$input] = $items;', 1],
            ['foreach ($items as [&$input]) {}', 1],
            ['list(, $input) = pair();', 1],
            ['[[$input], $other] = nested();', 1],
            ['static $input = 1;', 1],
            ['global $input;', 1],
            ['$result = normalize($input);', 0],
            ['$input->value = 1; $input->execute();', 0],
            ['$input[0] = 1; $input[] = 2; unset($input[0]);', 0],
            ['$other =& $input; $other = 1;', 0],
            ['${"input"} = 1;', 1],
            ['[${"input"}] = pair();', 1],
            ['$later = function () use (&$input) { $input =& ${"input"}; $input = 1; };', 1],
            ['${"input"} = trim($input);', 0],
            ['$input = trim(${"input"});', 0],
            ['${"input"} = trim(${"input"});', 0],
            ['mutateByReference($input);', 0],
            ['${$name} = 1;', 0],
            ['$later = function () use ($input) { $input = 1; };', 0],
            ['$later = function () use (&$input) { $input = 1; };', 1],
            ['$later = function () use (&$input) { $nested = function () use (&$input) { $input = 1; }; };', 1],
            ['$later = function () use ($input) { $nested = function () use (&$input) { $input = 1; }; };', 0],
            ['$later = fn () => $input = 1;', 0],
            ['$later = fn ($input) => $input = 1;', 1],
            ['$later = function ($input) { $input = 1; };', 1],
            ['function nested($input) { $input = 1; }', 1],
            ['function nested() { $input = 1; } $input = 2;', 1],
            ['$object = new class { function run($input) { $input = 1; } }; $input = 2;', 2],
            ['$object = new class { function run() { $input = 1; } };', 0],
        ];
    }

    public function testStandardRunnerAcceptsLiteralReplacementOptionsAtEntry(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-input-literals-');
        self::assertIsString($path);
        file_put_contents($path, <<<'PHP'
<?php
function normalize(string $content): string
{
    $content = str_replace(["\r\n", "\r"], "\n", $content);
    return $content;
}
function transform(string $input): string
{
    $input = unknown($input);
    return $input;
}
PHP);

        try {
            $result = (new Runner)->check([$path], RuleCatalog::standard());
            $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_reassigned_parameters')->values();
            self::assertCount(1, $findings);
            self::assertSame($path, $findings[0]->file);
            self::assertSame(9, $findings[0]->line);
            self::assertStringContainsString('$input', $findings[0]->message);
        } finally {
            unlink($path);
        }
    }

    public function testLiteralOptionsDoNotHideShadowedFunctionsOrDisableThePolicy(): void
    {
        $source = '<?php namespace App; function str_replace($search, $replace, $subject) { return $subject; } function run($input) { $input = str_replace(["a"], "b", $input); }';
        self::assertCount(1, FiveRuleFixture::findings(new NoReassignedParameters, $source));
        self::assertSame([], FiveRuleFixture::findings(new NoReassignedParameters, '<?php namespace App; use function str_replace as replace; function run($input) { $input = replace(["a"], "b", $input); }'));
        self::assertCount(1, FiveRuleFixture::findings(new NoReassignedParameters, '<?php function run($input) { $input = \Other\str_replace(["a"], "b", $input); }'));
        self::assertCount(1, FiveRuleFixture::findings(new NoReassignedParameters(allowInputNormalization: false), '<?php function run($input) { $input = str_replace(["a"], "b", $input); }'));
    }

    public function testOutputParametersAndExactExceptions(): void
    {
        self::assertSame([], FiveRuleFixture::findings(new NoReassignedParameters, '<?php function run(&$input) { $input = 1; $later = function () use (&$input) { $input = 2; }; }'));
        self::assertSame([], FiveRuleFixture::findings(new NoReassignedParameters(['input']), '<?php function run($input) { $input = 1; $later = function () use (&$input) { $input = 2; }; }'));
        self::assertCount(1, FiveRuleFixture::findings(new NoReassignedParameters(['Input']), '<?php function run($input) { $input = 1; }'));
        self::assertCount(1, FiveRuleFixture::findings(new NoReassignedParameters, '<?php function run(...$input) { $input = []; }'));
        self::assertSame([], FiveRuleFixture::findings(new NoReassignedParameters, '<?php $input = 1; $later = function () use (&$input) { $input = 2; };'));
        self::assertCount(2, FiveRuleFixture::findings(new NoReassignedParameters, '<?php function run($input, $other) { [$input, $other] = pair(); }'), 'Both inputs should be reported');
    }

    public function testLocationsPromotedInputsAndDuplicateTargets(): void
    {
        $source = "<?php\nclass Worker {\nfunction __construct(public \$input) {\n    \$input = 1;\n}\n}";
        $finding = FiveRuleFixture::findings(new NoReassignedParameters, $source)[0];
        self::assertSame('no_reassigned_parameters', $finding->rule);
        self::assertSame(4, $finding->line);
        self::assertSame(1, $finding->value);
        self::assertSame(0, $finding->threshold);
        self::assertStringContainsString('$input', $finding->message);
        self::assertStringContainsString('give a transformed value its own name', $finding->message);
        self::assertCount(1, FiveRuleFixture::findings(new NoReassignedParameters, '<?php function run($input) { [$input, $input] = pair(); }'));
    }

    public function testMultipleReferenceCapturesRetainBothBindingsAndLocations(): void
    {
        $source = <<<'PHP'
<?php
function run($first, $second) {
    $later = function () use (&$first, &$second) {
        $first = 1;
        $second = 2;
    };
}
PHP;
        $findings = FiveRuleFixture::findings(new NoReassignedParameters, $source);
        self::assertCount(2, $findings);
        self::assertSame([4, 5], array_column($findings, 'line'));
        self::assertStringContainsString('$first', $findings[0]->message);
        self::assertStringContainsString('$second', $findings[1]->message);
    }

    #[DataProvider('invalidNames')]
    public function testRejectsInvalidExceptions(array $names): void
    {
        $this->expectException(InvalidArgumentException::class);
        new NoReassignedParameters($names);
    }

    public static function invalidNames(): array
    {
        return [[['']], [['$input']], [[12]]];
    }
}
