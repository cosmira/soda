<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use ArgumentCountError;
use Cosmira\Soda\Analysis\FactCollector;
use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Architecture\ModuleBoundaries;
use Cosmira\Soda\Rules\Architecture\NoEnvironmentReads;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use TypeError;

final class ModuleBoundariesTest extends TestCase
{
    private const EXPORTS = ['Events', 'Facades', 'Attributes'];

    public function testNamespaceIsRequired(): void
    {
        $this->expectException(ArgumentCountError::class);
        new ModuleBoundaries(exports: []);
    }

    public function testExportsAreRequired(): void
    {
        $this->expectException(ArgumentCountError::class);
        new ModuleBoundaries('App\\Modules');
    }

    public function testMultipleRootsKeepTheirOwnPolicy(): void
    {
        $config = Soda::configure()->with([
            new ModuleBoundaries('App\\ModulesAgent', self::EXPORTS, except: ['Access']),
            new ModuleBoundaries('App\\ModulesClient', self::EXPORTS),
        ]);
        $path = tempnam(sys_get_temp_dir(), 'soda-module-roots-');
        file_put_contents($path, <<<'PHP'
<?php
namespace App\ModulesAgent\Audit;
class AgentUser extends \App\ModulesAgent\Access\Models\User {}
class AgentPerson extends \App\ModulesAgent\Directory\Models\Person {}
namespace App\ModulesClient\Audit;
class ClientUser extends \App\ModulesClient\Access\Models\User {}
class ClientDirectory extends \App\ModulesClient\Directory\Facades\Directory {}
class CrossRoot extends \App\ModulesAgent\Directory\Models\Person {}
PHP);

        try {
            $result = (new Runner)->check([$path], $config->checks());
            self::assertSame([
                'App\\ModulesAgent\\Audit\\AgentPerson',
                'App\\ModulesClient\\Audit\\ClientUser',
            ], $result->violations->pluck('class')->all());
        } finally {
            unlink($path);
        }
    }

    public function testPropertySetterCanReferenceAnotherModulesInternalType(): void
    {
        $rule = new ModuleBoundaries('App\Modules', self::EXPORTS);
        $source = '<?php namespace App\Modules\Audit; class Log { public string $user { set(string|\App\Modules\Access\Models\User $value) => (string) $value; } }';

        self::assertCount(1, $this->findings($rule, $source));
    }

    public function testSodaChecksItsRuleCategoryBoundaries(): void
    {
        $config = require __DIR__.'/../../soda.php';
        $rules = array_values(array_filter($config->checks(), fn ($rule) => $rule instanceof ModuleBoundaries));
        self::assertCount(1, $rules);
        self::assertCount(1, $this->findings($rules[0], '<?php namespace Cosmira\\Soda\\Rules\\Architecture; class Consumer extends \\Cosmira\\Soda\\Rules\\Naming\\VariableNameLength {}'));
        self::assertSame([], $this->findings($rules[0], '<?php namespace Cosmira\\Soda\\Rules\\Architecture; class Consumer extends \\Cosmira\\Soda\\Contracts\\Check {}'));
    }

    #[DataProvider('dependencies')]
    public function testModuleAccess(string $source, string $target, int $expected): void
    {
        $rule = new ModuleBoundaries('App\\Modules', self::EXPORTS, except: ['Access']);
        $findings = $this->findings($rule, "<?php namespace $source; class Consumer { function run(\\$target \$input) {} }");
        self::assertCount($expected, $findings);
        if ($expected === 1) {
            self::assertSame('module_boundaries', $findings[0]->rule);
            self::assertSame($source.'\\Consumer', $findings[0]->class);
            self::assertSame(1, $findings[0]->line);
            self::assertStringContainsString($target, $findings[0]->message);
        }
    }

    public static function dependencies(): iterable
    {
        yield 'private model' => ['App\\Modules\\Audit', 'App\\Modules\\Directory\\Models\\Person', 1];
        yield 'module root type' => ['App\\Modules\\Audit', 'App\\Modules\\Directory\\Person', 1];
        yield 'same module' => ['App\\Modules\\Directory\\Actions', 'App\\Modules\\Directory\\Models\\Person', 0];
        yield 'event' => ['App\\Modules\\Audit', 'App\\Modules\\Directory\\Events\\Nested\\Changed', 0];
        yield 'facade' => ['App\\Modules\\Directory', 'App\\Modules\\Audit\\Facades\\Audit', 0];
        yield 'similar export' => ['App\\Modules\\Audit', 'App\\Modules\\Directory\\EventsExtra\\Changed', 1];
        yield 'nested export name is private' => ['App\\Modules\\Audit', 'App\\Modules\\Directory\\Internal\\Events\\Changed', 1];
        yield 'similar modules are distinct' => ['App\\Modules\\DirectoryExtra', 'App\\Modules\\Directory\\Models\\Person', 1];
        yield 'excluded target' => ['App\\Modules\\Audit', 'App\\Modules\\Access\\Models\\User', 0];
        yield 'excluded module still respects other boundaries' => ['App\\Modules\\Access', 'App\\Modules\\Directory\\Models\\Person', 1];
        yield 'similar exception is private' => ['App\\Modules\\Audit', 'App\\Modules\\AccessExtra\\Models\\User', 1];
        yield 'case insensitive' => ['APP\\MODULES\\AUDIT', 'app\\modules\\directory\\facades\\Directory', 0];
        yield 'external dependency' => ['App\\Modules\\Audit', 'Illuminate\\Support\\Collection', 0];
        yield 'external caller' => ['App\\Console', 'App\\Modules\\Directory\\Models\\Person', 0];
        yield 'caller at root' => ['App\\Modules', 'App\\Modules\\Directory\\Person', 0];
        yield 'target at root' => ['App\\Modules\\Audit', 'App\\Modules\\Directory', 0];
        yield 'similar root' => ['App\\ModulesExtra\\Audit', 'App\\Modules\\Directory\\Models\\Person', 0];
    }

    public function testResolvesAliasesAndReportsEachDependencyOnce(): void
    {
        $findings = $this->findings(new ModuleBoundaries('App\\Modules', self::EXPORTS), <<<'PHP'
<?php
namespace App\Modules\Audit;
use App\Modules\Directory\Models\Person as Employee;
use App\Modules\Directory\Models\UnusedImport;
trait Consumer {
    function run(Employee $person): \app\modules\directory\models\person { return new Employee; }
}
PHP);
        self::assertCount(1, $findings);
        self::assertStringContainsString('App\\Modules\\Directory\\Models\\Person', $findings[0]->message);
        self::assertSame(5, $findings[0]->line);
    }

    #[DataProvider('typeDeclarations')]
    public function testEveryNamedTypeRespectsModuleBoundaries(string $declaration): void
    {
        $source = '<?php namespace App\\Modules\\Audit; '.$declaration;
        $findings = $this->findings(new ModuleBoundaries('App\\Modules', self::EXPORTS), $source);
        self::assertCount(1, $findings);
        self::assertSame('App\\Modules\\Audit\\Consumer', $findings[0]->class);
    }

    public static function typeDeclarations(): iterable
    {
        yield 'interface parent' => ['interface Consumer extends \\App\\Modules\\Directory\\Contracts\\Person {}'];
        yield 'interface signature' => ['interface Consumer { function person(): \\App\\Modules\\Directory\\Models\\Person; }'];
        yield 'imported private trait' => ['use App\\Modules\\Directory\\Internal\\Behavior as LocalBehavior; class Consumer { use LocalBehavior; }'];
        yield 'enum implementation' => ['enum Consumer implements \\App\\Modules\\Directory\\Contracts\\Person {}'];
        yield 'enum case value' => ['enum Consumer: string { case Person = \\App\\Modules\\Directory\\Models\\Person::TYPE; }'];
        yield 'enum method' => ['enum Consumer { function person() { return new \\App\\Modules\\Directory\\Models\\Person; } }'];
    }

    public function testOnlyConfiguredNamespacesAreExported(): void
    {
        $source = <<<'PHP'
<?php
namespace App\Modules\Directory;
use App\Modules\Audit\Attributes\Audited as Audit;
#[Audit]
class Person {
    #[Audit] public string $name;
    #[Audit] public function save(#[Audit] string $name): void {}
}
PHP;
        self::assertSame([], $this->findings(new ModuleBoundaries('App\\Modules', self::EXPORTS), $source));
        self::assertCount(1, $this->findings(new ModuleBoundaries('App\\Modules', exports: ['Events', 'Facades']), $source));
    }

    public function testAttributeArgumentsStillRespectPrivateBoundaries(): void
    {
        $source = <<<'PHP'
<?php
namespace App\Modules\Directory;
#[\App\Modules\Audit\Attributes\Audited(\App\Modules\Audit\AuditOptions::class)]
class Person {}
PHP;
        $findings = $this->findings(new ModuleBoundaries('App\\Modules', self::EXPORTS), $source);
        self::assertCount(1, $findings);
        self::assertStringContainsString('-> App\\Modules\\Audit\\AuditOptions.', $findings[0]->message);
    }

    public function testExceptionsAreNotImplicit(): void
    {
        $source = '<?php namespace App\\Modules\\Audit; class Consumer extends \\App\\Modules\\Access\\Models\\User {}';
        self::assertCount(1, $this->findings(new ModuleBoundaries('App\\Modules', self::EXPORTS), $source));
    }

    public function testFactoryExclusionPreservesProductionBoundariesAndOtherChecks(): void
    {
        $root = sys_get_temp_dir().'/soda-factories-'.bin2hex(random_bytes(6));
        $directory = $root.'/app/Modules/Access/Database/Factories/Nested';
        mkdir($directory, 0700, true);
        $files = [
            $directory.'/UserFactory.php',
            $root.'/app/Modules/Access/Database/FactoriesExtra.php',
            $root.'/app/Modules/Access/Consumer.php',
        ];

        try {
            foreach ($files as $index => $file) {
                file_put_contents($file, '<?php namespace App\\Modules\\Access; class Consumer'.$index.' extends \\App\\Modules\\Directory\\Models\\Person {} env("TEST");');
            }
            $rule = (new ModuleBoundaries('App\\Modules', exports: []))->exclude([
                $root.'/app/Modules/*/Database/Factories/*',
            ]);
            $result = (new Runner)->check($files, [$rule, new NoEnvironmentReads]);
            self::assertSame([$files[1], $files[2]], $result->violations->where('rule', 'module_boundaries')->pluck('file')->values()->all());
            self::assertCount(3, $result->violations->where('rule', 'no_environment_reads'));
        } finally {
            foreach ($files as $file) {
                unlink($file);
            }
            foreach (['app/Modules/Access/Database/Factories/Nested', 'app/Modules/Access/Database/Factories', 'app/Modules/Access/Database', 'app/Modules/Access', 'app/Modules', 'app', ''] as $path) {
                rmdir($root.'/'.$path);
            }
        }
    }

    public function testCustomRootAndExports(): void
    {
        $rule = new ModuleBoundaries(namespace: '\\Domain\\', exports: ['\\Contracts\\']);
        self::assertSame([], $this->findings($rule, '<?php namespace Domain\\Sales; class Order extends \\Domain\\Billing\\Contracts\\Invoice {}'));
        self::assertCount(1, $this->findings($rule, '<?php namespace Domain\\Sales; class Order extends \\Domain\\Billing\\Events\\Invoice {}'));
    }

    public function testEmptyExportsKeepAllForeignTypesPrivate(): void
    {
        self::assertCount(1, $this->findings(new ModuleBoundaries('App\\Modules', exports: []), '<?php namespace App\\Modules\\Audit; class Consumer extends \\App\\Modules\\Directory\\Facades\\Directory {}'));
    }

    #[DataProvider('invalidPrefixes')]
    public function testRejectsEmptyPrefixes(array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ModuleBoundaries(...['namespace' => 'App\\Modules', 'exports' => self::EXPORTS, ...$arguments]);
    }

    public static function invalidPrefixes(): iterable
    {
        yield [['namespace' => '']];
        yield [['namespace' => '\\']];
        yield [['exports' => ['']]];
        yield [['except' => ['\\']]];
    }

    #[TestWith(['exports'])]
    #[TestWith(['except'])]
    public function testRejectsNonStringPrefixesWithoutCoercion(string $option): void
    {
        $this->expectException(TypeError::class);
        new ModuleBoundaries(...['namespace' => 'App\\Modules', 'exports' => self::EXPORTS, $option => [123]]);
    }

    public function testCatalogKeepsRuleOptIn(): void
    {
        $entry = CheckFixture::definitions()['module_boundaries'];
        $rule = new $entry['class'](...$entry['arguments']);
        self::assertSame('module_boundaries', $rule->id());
        self::assertArrayNotHasKey('module_boundaries', CheckFixture::standardDefinitions());
    }

    private function findings(ModuleBoundaries $rule, string $source): array
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-modules-');
        file_put_contents($path, $source);

        try {
            $facts = (new FactCollector)->collect($path, $rule->requiredAnalyses());

            return iterator_to_array($rule->checkFile($facts));
        } finally {
            unlink($path);
        }
    }
}
