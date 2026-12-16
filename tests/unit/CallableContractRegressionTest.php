<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\FactCollector;
use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Rules\Architecture\NoBlockingSleep;
use Cosmira\Soda\Rules\Architecture\NoDirectFilesystemMutation;
use Cosmira\Soda\Rules\Architecture\NoDirectResponseGlobals;
use Cosmira\Soda\Rules\Architecture\NoDynamicInvocation;
use Cosmira\Soda\Rules\Architecture\NoEnvironmentReads;
use Cosmira\Soda\Rules\Architecture\NoImplicitArguments;
use Cosmira\Soda\Rules\Architecture\NoNativeDeserialization;
use Cosmira\Soda\Rules\Architecture\NoProcessConfigurationMutation;
use Cosmira\Soda\Rules\Architecture\NoRuntimeContractProbes;
use Cosmira\Soda\Rules\Architecture\NoRuntimeHooks;
use Cosmira\Soda\Rules\Architecture\NoRuntimeTypeAliases;
use Cosmira\Soda\Rules\Architecture\NoServiceLocatorCalls;
use Cosmira\Soda\Rules\Architecture\NoSubprocessExecution;
use Cosmira\Soda\Rules\Architecture\NoSymbolTableMutation;
use Cosmira\Soda\Rules\Complexity\NoUselessConcat;
use Cosmira\Soda\Rules\Structure\MaxArguments;
use Cosmira\Soda\Rules\Structure\NoAskThenTellPatterns;
use Cosmira\Soda\Rules\Usage\NoUnusedParameters;
use Cosmira\Soda\Rules\Usage\PreferIncludes;
use Cosmira\Soda\Rules\Usage\PreferStringStartsEndsWith;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class CallableContractRegressionTest extends TestCase
{
    #[TestWith([NoBlockingSleep::class, 'sleep'])]
    #[TestWith([NoDirectFilesystemMutation::class, 'unlink'])]
    #[TestWith([NoDirectResponseGlobals::class, 'header'])]
    #[TestWith([NoImplicitArguments::class, 'func_get_args'])]
    #[TestWith([NoNativeDeserialization::class, 'unserialize'])]
    #[TestWith([NoRuntimeTypeAliases::class, 'class_alias'])]
    #[TestWith([NoServiceLocatorCalls::class, 'app'])]
    #[TestWith([NoSubprocessExecution::class, 'exec'])]
    #[TestWith([NoSymbolTableMutation::class, 'extract'])]
    #[TestWith([NoEnvironmentReads::class, 'getenv'])]
    #[TestWith([NoProcessConfigurationMutation::class, 'ini_set'])]
    #[TestWith([NoRuntimeHooks::class, 'set_error_handler'])]
    #[TestWith([NoRuntimeContractProbes::class, 'method_exists'])]
    #[TestWith([NoDynamicInvocation::class, 'call_user_func'])]
    public function testLocalFunctionShadowsOnlyTheNamespaceFallback(string $rule, string $name): void
    {
        $source = '<?php namespace App {
            '.strtoupper($name).'(); ($callbacks[0])();
            \\'.$name.'();
            use function '.$name.' as original;
            original();
        }
        namespace App { function '.$name.'() {} }
        namespace Other {
            if ($enabled) { function '.$name.'() {} }
            '.$name.'();
        }';

        self::assertSame([3, 5, 10], array_column($this->findings([$source], new $rule), 'line'));
    }

    #[TestWith([PreferIncludes::class, 'strpos', '($text, "a") !== false'])]
    #[TestWith([PreferIncludes::class, 'mb_strpos', '($text, "a") == false'])]
    #[TestWith([PreferStringStartsEndsWith::class, 'substr', '($text, 0, 1) === "a"'])]
    #[TestWith([NoUselessConcat::class, 'sprintf', '("%s", $text) . "!"'])]
    public function testStringRewritesRequireNativeSemantics(string $rule, string $name, string $suffix): void
    {
        $source = '<?php namespace App;
            use function '.$name.' as original;
            if ($custom) { function '.strtoupper($name).'(...$args) { return true; } }
            echo '.$name.$suffix.';
            echo \\'.$name.$suffix.';
            echo original'.$suffix.';';

        self::assertSame([5, 6], array_column($this->findings([$source], new $rule), 'line'));
    }

    public function testLocalCallKeepsItsSourceSpanAndParent(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-local-function-');
        $source = '<?php namespace App; Sleep(); function sleep() {}';
        file_put_contents($path, $source);

        try {
            $file = (new FactCollector)->collect($path, []);
            $call = $file->nodes[0]->stmts[0]->expr;
            self::assertSame('App\Sleep', $call->name->toString());
            self::assertSame($call, $call->name->getAttribute('parent'));
            self::assertSame('Sleep', substr($source, $call->name->getStartFilePos(), $call->name->getEndFilePos() - $call->name->getStartFilePos() + 1));
        } finally {
            unlink($path);
        }
    }

    #[TestWith(['compact("unused")', 1])]
    #[TestWith(['\\compact("unused")', 0])]
    #[TestWith(['get_defined_vars()', 1])]
    #[TestWith(['func_get_args()', 1])]
    public function testNamespaceSnapshot(string $expression, int $count): void
    {
        $source = '<?php namespace App;
            function run($unused) { return '.$expression.'; }
            function compact(...$names) { return $names; }
            function get_defined_vars() { return []; }
            function func_get_args() { return []; }';

        self::assertCount($count, $this->findings([$source], new NoUnusedParameters));
    }

    #[TestWith(['extract([])', 1])]
    #[TestWith(['\\Other\\extract([])', 1])]
    #[TestWith(['\\extract($data)', 0])]
    #[TestWith(['replace($data)', 0])]
    #[TestWith(['\\extract(...)', 1])]
    #[TestWith(['replace(...)', 1])]
    public function testExtractBinding(string $expression, int $count): void
    {
        $source = '<?php namespace App; use function extract as replace;
            function extract($values) { return $values; }
            class Owner { function run($service, $data) {
                $ready = $service->isReady();
                '.$expression.';
                if ($ready) { $service->notify(); }
            } }';

        self::assertCount($count, $this->findings([$source], new NoAskThenTellPatterns));
    }

    #[DataProvider('callbacks')]
    public function testNativeCallbackContracts(string $body, int $expected): void
    {
        self::assertCount($expected, $this->findings(['<?php '.$body], new NoDynamicInvocation));
    }

    public static function callbacks(): iterable
    {
        yield 'native callback' => ['function run(Closure $callback) { $callback(); }', 0];
        yield 'documented callback' => ['/** @param callable $callback */ function run($callback) { $callback(); }', 0];
        yield 'unresolved callback is not evidence' => ['function run($callback) { $callback(); }', 0];
        yield 'external invokable type is not evidence' => ['function run(ExternalHandler $callback) { $callback(); }', 0];
        yield 'unknown property is not evidence' => ['function run($object) { ($object->callback)(); }', 0];
        yield 'unknown method result is not evidence' => ['function run($object) { ($object->callback())(); }', 0];
        yield 'unknown collection is not evidence' => ['function run($items) { foreach ($items as $callback) { $callback(); } }', 0];
        yield 'reassignment is not evidence' => ['function run(Closure $callback, $value) { $callback = $value; $callback(); }', 0];
        yield 'framework name does not change policy' => ['function run(\\App\\Pipeline $pipeline, $next) { $next(); }', 0];
        yield 'computed method is evidence' => ['function run($object, $method) { $object->$method(); }', 1];
        yield 'class selection does not require a factory' => ['function run($class) { new $class(); }', 0];
        yield 'indirect helper is evidence' => ['function run($callback) { call_user_func($callback); }', 1];
    }

    public function testTraitOverrideRetainsAncestorArityButExtraInputsRemainViolations(): void
    {
        $sources = [
            '<?php namespace Vendor; trait Relations { protected function relation($a, $b, $c, $d) {} } class Model { use Relations; }',
            '<?php namespace App; trait CustomRelations { protected function relation($a, $b, $c, $d) {} }',
            '<?php namespace App; class Model extends \Vendor\Model { use CustomRelations; }',
        ];
        $findings = $this->findings($sources, new MaxArguments(3));
        self::assertSame(['Vendor\Relations::relation'], array_column($findings, 'method'));
        self::assertSame(['Vendor\Relations::relation'], array_column($this->findings(array_reverse($sources), new MaxArguments(3)), 'method'));
        $sources[1] = '<?php namespace App; trait CustomRelations { protected function relation($a, $b, $c, $d, $extra) {} }';
        self::assertCount(2, $this->findings($sources, new MaxArguments(3)));
        $sources[2] = '<?php namespace App; class Model { use CustomRelations; }';
        self::assertCount(2, $this->findings($sources, new MaxArguments(3)));
    }

    private function findings(array $sources, Check $rule): array
    {
        $files = [];

        try {
            foreach ($sources as $source) {
                $file = tempnam(sys_get_temp_dir(), 'soda-callback-');
                file_put_contents($file, $source);
                $files[] = $file;
            }

            return (new Runner)->check($files, Soda::configure()->with([$rule])->checks())->violations->filter(static fn ($finding): bool => $finding->rule === $rule->id())->values()->all();
        } finally {
            foreach ($files as $file) {
                unlink($file);
            }
        }
    }
}
