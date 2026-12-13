<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StandardRuleBoundariesTest extends TestCase
{
    #[DataProvider('calls')]
    public function testTakingACallableDoesNotInvokeIt(string $rule, string $target, string $arguments): void
    {
        $code = "<?php\n\$callback = {$target}(...);\n{$target}({$arguments});";
        self::assertSame([3], $this->lines($code, $rule));
    }

    public static function calls(): iterable
    {
        yield ['no_blocking_sleep', 'sleep', '1'];
        yield ['no_direct_filesystem_mutation', 'unlink', '$path'];
        yield ['no_direct_response_globals', 'header', '$header'];
        yield ['no_environment_reads', 'getenv', '"APP_ENV"'];
        yield ['no_implicit_arguments', 'func_get_args', ''];
        yield ['no_native_deserialization', 'unserialize', '$input'];
        yield ['no_process_configuration_mutation', 'chdir', '$path'];
        yield ['no_runtime_type_aliases', 'class_alias', '$type, $alias'];
        yield ['no_subprocess_execution', 'exec', '$command'];
        yield ['no_symbol_table_mutation', 'extract', '$fields'];
        yield ['no_closure_rebinding', '$callback->bindTo', '$owner'];
    }

    public function testLocaleQueriesLeaveTheCurrentLocaleIntact(): void
    {
        $code = <<<'CODE'
            <?php
            $current = setlocale(LC_TIME, '0');
            $numeric = setlocale(LC_TIME, 0);
            setlocale(LC_TIME, '');
            setlocale(LC_TIME, $requested);
            setlocale(LC_TIME, 'fr_FR', '0');
            CODE;

        self::assertSame([4, 5, 6], $this->lines($code, 'no_process_configuration_mutation'));
    }

    public function testReflectionRequiresAnActualReflector(): void
    {
        $code = <<<'CODE'
            <?php
            namespace App;
            use ReflectionClass as Metadata;
            new ReflectionMapper();
            new ReflectionClass();
            new \ReflectionException();
            new Metadata($type);
            new \ReflectionMethod($type, $name);
            CODE;

        self::assertSame([7, 8], $this->lines($code, 'no_reflection'));
    }

    public function testFallbackAdviceKeepsOriginalInputsIntact(): void
    {
        $code = <<<'CODE'
            <?php
            function render(?string $title) {
                if (ready()) {
                    $title = $title ?? 'Draft';
                }
                $label = $label ?? 'Fallback';
                return function (&$title) {
                    $title = $title ?? 'Draft';
                };
            }
            CODE;

        self::assertSame([4], $this->lines($code, 'no_reassigned_parameters'));
        self::assertSame([6, 8], $this->lines($code, 'prefer_null_coalesce_assignment'));
    }

    private function lines(string $source, string $rule): array
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-boundary-');
        file_put_contents($path, $source);

        try {
            $result = (new Runner)->check([$path], RuleCatalog::standard());

            return $result->violations->where('rule', $rule)->pluck('line')->all();
        } finally {
            unlink($path);
        }
    }
}
