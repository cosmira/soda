<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Rules\Architecture\NoBooleanParameters;
use Cosmira\Soda\Tests\CheckFixture;
use Cosmira\Soda\Tests\ParsesPhpSnippets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NoBooleanParametersTest extends TestCase
{
    use ParsesPhpSnippets;

    public function testAllowsPromotedBooleanStateInReadonlyValueObject(): void
    {
        self::assertSame([], $this->violations(<<<'PHP'
<?php
final readonly class Preference
{
    public function __construct(private bool $enabled) {}
}
PHP));
    }

    public function testAllowsNullablePromotedStateInReadonlyValueObject(): void
    {
        self::assertSame([], $this->violations(<<<'PHP'
<?php
final readonly class InheritedPreference
{
    public function __construct(public ?bool $enabled) {}
}
PHP));
    }

    public function testAllowsExplicitReadonlyPromotedProperty(): void
    {
        self::assertSame([], $this->violations(<<<'PHP'
<?php
final class Preference
{
    public function __construct(public readonly bool $enabled) {}
}
PHP));
    }

    #[TestWith(['$this->{"visible"} = $value;', 0])]
    #[TestWith(['$this->{"options"}["visible"] = $value;', 0])]
    #[TestWith(['$this->{"visible".$value} = $value;', 1])]
    #[TestWith(['$this->visible = $value;', 0])]
    #[TestWith(['$this->options["visible"] = $value;', 0])]
    #[TestWith(['$this->options[$value] = true;', 1])]
    #[TestWith(['$this->options[$this->key()] = $value;', 1])]
    #[TestWith(['$this->visible = ! $value;', 1])]
    #[TestWith(['$this->visible = $value; if ($value) { show(); }', 1])]
    #[TestWith(['$this->apply($value);', 1])]
    #[TestWith(['$this->panel->visible = $value;', 1])]
    #[TestWith(['$this->{$value} = $value;', 1])]
    public function testFluentStateWrites(string $body, int $expected): void
    {
        $source = '<?php class Panel { public function visible(bool $value = true): self { '.$body.' return $this; } }';
        self::assertCount($expected, $this->violations($source));
    }

    public function testTrailingCommentDoesNotChangeFluentState(): void
    {
        $source = '<?php class Panel { public function visible(bool $value): self { $this->visible = $value; return $this; /* fluent */ } }';
        self::assertSame([], $this->violations($source));
    }

    #[TestWith(['consume(compact("enabled"));', 1])]
    #[TestWith(['consume(compact("other"));', 0])]
    #[TestWith(['consume(func_get_arg(0));', 1])]
    #[TestWith(['consume(func_get_arg(1));', 0])]
    #[TestWith(['consume(func_get_args());', 1])]
    #[TestWith(['consume(get_defined_vars());', 1])]
    #[TestWith(['$f = compact(...);', 0])]
    #[TestWith(['$f = function () { return get_defined_vars(); };', 0])]
    #[TestWith(['$f = fn () => fn () => $enabled;', 1])]
    #[TestWith(['$f = function ($enabled) { return $enabled; };', 0])]
    #[TestWith(['$f = fn ($enabled) => $enabled;', 0])]
    #[TestWith(['$f = fn () => $enabled;', 1])]
    #[TestWith(['$f = function () use ($enabled) {};', 1])]
    #[TestWith(['$f = function () { $enabled = false; };', 0])]
    #[TestWith(['$f = new class { public function run($enabled) { return $enabled; } };', 0])]
    #[TestWith(['$f = fn () => fn ($enabled) => $enabled;', 0])]
    public function testOnlyReferencesToTheConstructorInputCount(string $body, int $expected): void
    {
        $source = '<?php readonly class Panel { public function __construct(public bool $enabled, string $other) { '.$body.' } }';
        self::assertCount($expected, $this->violations($source));
    }

    public function testStillReportsBehavioralBooleanParameter(): void
    {
        self::assertCount(1, $this->violations(<<<'PHP'
<?php
final readonly class Sender
{
    public function send(bool $audit): void {}
}
PHP));
    }

    public function testStillReportsPromotedStateOnMutableObject(): void
    {
        self::assertCount(1, $this->violations(<<<'PHP'
<?php
final class Preference
{
    public function __construct(public bool $enabled) {}
}
PHP));
    }

    public function testStillReportsOrdinaryConstructorArgument(): void
    {
        self::assertCount(1, $this->violations(<<<'PHP'
<?php
final readonly class Preference
{
    public function __construct(bool $enabled) {}
}
PHP));
    }

    #[DataProvider('explicitStateCases')]
    public function testRecognizesExplicitStateWithoutExemptingBehavior(string $declaration, int $expected): void
    {
        self::assertCount($expected, $this->violations('<?php '.$declaration));
    }

    public static function explicitStateCases(): iterable
    {
        yield 'promoted state also controls behavior' => ['final readonly class Preference { public function __construct(public bool $enabled) { if ($enabled) send(); } }', 1];
        yield 'promoted flag forwarded' => ['final readonly class Preference { public function __construct(public bool $enabled) { setup($enabled); } }', 1];
        yield 'readonly class' => ['final readonly class Preference { public bool $enabled; public function __construct(bool $enabled) { $this->enabled = $enabled; } }', 0];
        yield 'literal property' => ['final readonly class Preference { public bool $enabled; public function __construct(bool $enabled) { $this->{"enabled"} = $enabled; } }', 0];
        yield 'literal property case matters' => ['final readonly class Preference { public bool $enabled; public function __construct(bool $enabled) { $this->{"Enabled"} = $enabled; } }', 1];
        yield 'readonly property' => ['final class Preference { private readonly bool $enabled; public function __construct(bool $enabled) { $this->enabled = $enabled; } }', 0];
        yield 'nullable state' => ['final readonly class Preference { public ?bool $enabled; public function __construct(?bool $enabled) { $this->enabled = $enabled; } }', 0];
        yield 'union state' => ['final readonly class Preference { public bool|string $enabled; public function __construct(bool|string $enabled) { $this->enabled = $enabled; } }', 0];
        yield 'different property name' => ['final readonly class Preference { public bool $active; public function __construct(bool $enabled) { $this->active = $enabled; } }', 0];
        yield 'unrelated constructor work' => ['final readonly class Preference { public bool $enabled; public function __construct(bool $enabled) { setup(); $this->enabled = $enabled; } }', 0];
        yield 'behavior after assignment' => ['final readonly class Preference { public bool $enabled; public function __construct(bool $enabled) { $this->enabled = $enabled; if ($enabled) send(); } }', 1];
        yield 'transformed value' => ['final readonly class Preference { public bool $enabled; public function __construct(bool $enabled) { $this->enabled = !$enabled; } }', 1];
        yield 'forwarded flag' => ['final readonly class Preference { public bool $enabled; public function __construct(bool $enabled) { $this->enabled = $enabled; setup($enabled); } }', 1];
        yield 'mutable field' => ['final class Preference { public bool $enabled; public function __construct(bool $enabled) { $this->enabled = $enabled; } }', 1];
        yield 'undeclared field' => ['final readonly class Preference { public function __construct(bool $enabled) { $this->enabled = $enabled; } }', 1];
        yield 'other object field' => ['final readonly class Preference { public bool $enabled; public function __construct(bool $enabled) { $other->enabled = $enabled; } }', 1];
        yield 'dynamic field' => ['final readonly class Preference { public bool $enabled; public function __construct(bool $enabled) { $this->{$property} = $enabled; } }', 1];
        yield 'assignment by reference' => ['final readonly class Preference { public bool $enabled; public function __construct(bool &$enabled) { $this->enabled = $enabled; } }', 1];
        yield 'variadic argument' => ['final readonly class Preference { public array $enabled; public function __construct(bool ...$enabled) { $this->enabled = $enabled; } }', 1];
        yield 'parameter overwritten' => ['final readonly class Preference { public bool $enabled; public function __construct(bool $enabled) { $enabled = false; $this->enabled = $enabled; } }', 1];
        yield 'closure capture' => ['final readonly class Preference { public bool $enabled; public function __construct(bool $enabled) { $this->enabled = $enabled; $later = function () use ($enabled) {}; } }', 1];
        yield 'nested assignment' => ['final readonly class Preference { public bool $enabled; public function __construct(bool $enabled) { $later = function () use ($enabled) { $this->enabled = $enabled; }; } }', 1];
        yield 'ordinary method' => ['final readonly class Preference { public bool $enabled; public function initialize(bool $enabled) { $this->enabled = $enabled; } }', 1];
    }

    public function testBooleanLiteralsAndUntypedDefaultsCannotHideFlags(): void
    {
        self::assertCount(4, $this->violations('<?php function dispatch(true $first, false $second, $third = false, mixed $fourth = true) {}'));
        self::assertSame([], $this->violations('<?php function data(string $value = "false") { return $value; }'));
    }

    public function testTruthTestsAndAliasesDoNotProveBooleanParameters(): void
    {
        foreach ([
            'if ($input) { send(); }',
            '$alias = $input; $other = $alias; if ($other) { send(); }',
            'return $input === true;',
            'return (bool) $input;',
            'return !$input;',
            'return ready() && $input;',
            'for (; $input;) { break; }',
            'if (ready()) { $alias = $input; } else { $alias = false; } if ($alias) { send(); }',
        ] as $body) {
            self::assertSame([], $this->violations('<?php function sendInput(mixed $input) { '.$body.' }'), $body);
        }
    }

    public function testOverwritesAndNestedScopesDoNotInventFlagUsage(): void
    {
        foreach ([
            '$alias = $input; $alias = 0; if ($alias) { send(); }',
            '$input = 0; if ($input) { send(); }',
            '$later = function () { if ($input) { send(); } };',
            'return $input === "true";',
            'return $input;',
        ] as $body) {
            self::assertSame([], $this->violations('<?php function sendInput(mixed $input) { '.$body.' }'), $body);
        }
    }

    public function testLaravelDataGuardsDoNotTurnDataIntoFlags(): void
    {
        foreach ([
            'function erase(int $count) { if ($count) { write($count); } }',
            'function paginate($perPage = null, $page = null) { $page = $page ?: 1; $perPage = $perPage ?: 15; return [$page, $perPage]; }',
            'function validate(mixed $value): bool { return $value === "" || $value === [] || $value === false || $value === null; }',
            'function format(string $info) { return $info ? trim($info) : ""; }',
            'function render(?callable $callback = null) { if ($callback) { $callback(); } }',
        ] as $declaration) {
            self::assertSame([], $this->violations('<?php '.$declaration), $declaration);
        }
    }

    /** @return list<Violation> */
    private function violations(string $code): array
    {
        $file = tempnam(sys_get_temp_dir(), 'soda-boolean-parameter-');
        self::assertIsString($file);
        file_put_contents($file, $code);

        try {
            return CheckFixture::collect($file, [new NoBooleanParameters])['violations'];
        } finally {
            unlink($file);
        }
    }

    #[DataProvider('pipelineRegressions')]
    public function testPipelinePreservesValidCodeAndDetectsControl(string $valid, string $invalid): void
    {
        $this->assertRulePipeline('no_boolean_parameters', $valid, $invalid);
    }

    public static function pipelineRegressions(): iterable
    {
        yield 'Prompts: numeric data guard is not a boolean parameter' => [
            'function eraseLines(int $count): void { if ($count) { writeLines($count); } }',
            'function eraseLines(bool $enabled): void { if ($enabled) { writeLines(1); } }',
        ];
        yield 'Scout: pagination defaults are data, not flags' => [
            'function paginate($page = null) { return $page ?: 1; }',
            'function paginate($simple = false) { return $simple ? simplePage() : fullPage(); }',
        ];
        yield 'Prompts: validating mixed data does not declare a flag' => [
            'function invalid(mixed $value): bool { return $value === "" || $value === [] || $value === false || $value === null; }',
            'function invalid(bool|string $required): bool { return $required === false; }',
        ];
        yield 'Sanctum: nullable model guard is not a flag' => [
            'function supportsTokens($tokenable = null) { return $tokenable && hasTokens($tokenable); }',
            'function supportsTokens($enabled = false) { return $enabled && hasTokens(currentToken()); }',
        ];
        yield 'Scout: formatting a boolean value does not declare a flag' => [
            'function formatValue($value) { if (is_bool($value)) { return $value ? "true" : "false"; } return (string) $value; }',
            'function formatValue($quoted = false) { return $quoted ? quoteValue() : rawValue(); }',
        ];
        yield 'Serializable Closure: optional secret is data' => [
            'function signer($secret) { return $secret ? new Hmac($secret) : null; }',
            'function signer(bool $signed) { return $signed ? new Hmac(secret()) : null; }',
        ];
    }
}
