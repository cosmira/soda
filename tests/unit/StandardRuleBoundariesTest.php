<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Architecture\NoReflection;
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

    public function testClosureRebindingRequiresAnInvocationAndAKnownCallReceiver(): void
    {
        $code = <<<'CODE'
            <?php
            namespace Demo;
            use Closure as Callback;
            $callback?->bindTo($owner);
            $callback->{'BINDTO'}($owner);
            Callback::{'bind'}($callback, $owner);
            (function () { return $this->id; })->call($owner);
            (fn () => $this->id)?->call($owner);
            Callback::fromCallable($factory)->call($owner);
            ($worker->run(...))->call($owner);
            $service->call($owner);
            $service?->call($owner);
            Vendor\Closure::fromCallable($factory)->call($owner);
            (fn () => $this->id)->call(...);
            Callback::bind(...);
            $callback->{$method}($owner);
            CODE;

        self::assertSame([4, 5, 6, 7, 8, 9, 10], $this->lines($code, 'no_closure_rebinding'));
    }

    public function testImportedAndQualifiedCallsReportOnlyTheNativeFunction(): void
    {
        $code = <<<'CODE'
            <?php
            use function sleep as pause;
            $later = pause(...);
            pause(1);
            \SLEEP(1);
            Vendor\sleep(1);
            CODE;

        self::assertSame([4, 5], $this->lines($code, 'no_blocking_sleep'));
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

    public function testLocaleQueriesUseTheLocaleArgumentRegardlessOfOrder(): void
    {
        $code = <<<'CODE'
            <?php
            setlocale(locales: '0', category: LC_TIME);
            setlocale(locales: 'C', category: 0);
            setlocale(LC_TIME, locales: '0');
            setlocale(LC_TIME, ['0']);
            setlocale(LC_TIME, ['C', '0']);
            setlocale(LC_TIME, [...$locales, '0']);
            setlocale(LC_TIME, ['0', 'C']);
            setlocale(LC_TIME, [0 => '0', 0 => 'C']);
            setlocale();
            setlocale(LC_TIME, []);
            CODE;

        self::assertSame([3, 6, 7, 9, 10, 11], $this->lines($code, 'no_process_configuration_mutation'));
    }

    public function testSingleExplicitKeyDoesNotChangeTheLocaleQuery(): void
    {
        $code = <<<'PHP'
            <?php
            setlocale(LC_TIME, [7 => '0']);
            setlocale(LC_TIME, ['current' => '0']);
            setlocale(LC_TIME, [7 => '0', 7 => 'C']);
            setlocale(LC_TIME, [7 => 'C']);
            PHP;

        self::assertSame([4, 5], $this->lines($code, 'no_process_configuration_mutation'));
    }

    public function testUnpackedLocaleListsCanSupplyAnEarlierCandidate(): void
    {
        $code = <<<'CODE'
            <?php
            setlocale(...[LC_TIME, 'C'], ...['0']);
            setlocale(LC_TIME, ...['0', 'C']);
            setlocale(LC_TIME, ['0', ...$fallbacks]);
            setlocale(LC_TIME, [...$locales, '0']);
            CODE;

        self::assertSame([2, 5], $this->lines($code, 'no_process_configuration_mutation'));
    }

    public function testNamedLocalesAfterAnUnpackedCategory(): void
    {
        $code = <<<'PHP'
            <?php
            setlocale(...[LC_TIME], locales: '0');
            setlocale(...$category, locales: '0');
            setlocale(...$category, locales: 'C');
            setlocale(...[], category: LC_TIME, locales: '0');
            PHP;

        self::assertSame([4], $this->lines($code, 'no_process_configuration_mutation'));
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

        self::assertSame([], $this->lines($code, 'no_reflection'));
        self::assertSame([7, 8], array_column(FiveRuleFixture::findings(new NoReflection, $code), 'line'));
    }

    public function testConstructionAndMetadataDiscoveryHaveDifferentConsequences(): void
    {
        $findings = FiveRuleFixture::findings(new NoReflection, <<<'PHP'
            <?php
            namespace App;
            use ReflectionClass as Metadata;
            (new Metadata($type))->newInstanceWithoutConstructor();
            (new Metadata($type))->getAttributes();
            (new \ReflectionFunction($callback))->getParameters();
            (new \ReflectionProperty($event, 'listeners'))->getValue($event);
            PHP);

        self::assertCount(4, $findings);
        self::assertStringContainsString('constructor', $findings[0]->message);
        self::assertStringContainsString('attributes', $findings[1]->message);
        self::assertStringContainsString('signature', $findings[2]->message);
        self::assertStringContainsString('property', $findings[3]->message);
        foreach (array_slice($findings, 1) as $finding) {
            self::assertStringNotContainsString('factory', $finding->message);
        }
    }

    public function testDirectNullsafeReflectionCallsDescribeTheirOperation(): void
    {
        $findings = FiveRuleFixture::findings(new NoReflection, <<<'PHP'
            <?php
            (new ReflectionClass($type))?->newInstanceWithoutConstructor();
            (new ReflectionClass($type))?->getFileName();
            PHP);

        self::assertCount(2, $findings);
        self::assertStringContainsString('skips the constructor', $findings[0]->message);
        self::assertStringContainsString('false', $findings[1]->message);
    }

    public function testAReflectorCanServeBothDiscoveryAndConstruction(): void
    {
        $findings = FiveRuleFixture::findings(new NoReflection, <<<'PHP'
            <?php
            $type = new ReflectionClass($name);
            if (!$type->isAbstract()) {
                return $type->newInstanceWithoutConstructor();
            }
            (new ReflectionClass($name))->getFileName();
            (new ReflectionClass($name))->newInstanceWithoutConstructor(...);
            inspect(new ReflectionClass($name))->newInstanceWithoutConstructor();
            PHP);

        self::assertCount(4, $findings);
        self::assertStringNotContainsString('Pass on', $findings[0]->message);
        self::assertStringContainsString('false', $findings[1]->message);
        self::assertStringNotContainsString('skips the constructor', $findings[2]->message);
        self::assertStringNotContainsString('skips the constructor', $findings[3]->message);
    }

    public function testLookingUpAMethodDoesNotAssumeItsParametersAreCounted(): void
    {
        $findings = FiveRuleFixture::findings(new NoReflection, <<<'PHP'
            <?php
            $parse = new ReflectionMethod($parser, 'parse');
            $parse->invoke($parser);
            (new ReflectionMethod($parser, 'parse'))->getParameters();
            (new ReflectionFunction($callback))->getFileName();
            $function = new ReflectionFunction($callback);
            PHP);

        self::assertCount(4, $findings);
        self::assertStringContainsString('method', $findings[0]->message);
        self::assertStringNotContainsString('parameter count', $findings[0]->message);
        self::assertStringContainsString('variadic', $findings[1]->message);
        self::assertStringContainsString('false', $findings[2]->message);
        self::assertStringContainsString('callables', $findings[3]->message);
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

    public function testNegationDoesNotHideTheOperandsOfACondition(): void
    {
        $code = <<<'PHP'
            <?php
            function run($a, $b, $c, $d, $e) {
                if (!($a && $b && ($c || $d) && $e)) { return; }
                if (!($a || $b) && !$c) { return; }
            }
            PHP;

        self::assertSame([3], $this->lines($code, 'max_boolean_conditions'));
    }

    public function testSeparateExitsDoNotRequireAnOversizedCondition(): void
    {
        $account = '$account->locked || $account->closed || $account->suspended';
        $subscription = '$subscription->expired || $subscription->paused || $subscription->cancelled';
        $policy = '<?php class Policy { function verify($account, $subscription) {%s grant();} }';

        $separate = sprintf($policy, "if ($account) { return; } if ($subscription) { return; }");
        self::assertSame([], $this->lines($separate, 'prefer_combined_guards'));
        self::assertSame([], $this->lines($separate, 'max_boolean_conditions'));

        $combined = sprintf($policy, "if (($account) || ($subscription)) { return; }");
        self::assertSame([1], $this->lines($combined, 'max_boolean_conditions'));
    }

    public function testAssignmentTakesPriorityOverCombiningNestedConditions(): void
    {
        $source = <<<'CODE'
            <?php
            function attach($parents, $request, $profiles) {
                if (null !== $parent = $parents[$request]) {
                    if (isset($profiles[$parent])) {
                        $profiles[$parent]->addChild($request);
                    }
                }
            }
            CODE;

        self::assertSame([3], $this->lines($source, 'no_assignment_in_condition'));
        self::assertSame([], $this->lines($source, 'prefer_combined_conditions'));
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
