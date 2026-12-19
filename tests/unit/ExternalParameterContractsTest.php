<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Architecture\NoEmptyLocalInterfaces;
use Cosmira\Soda\Rules\Architecture\NoModeParameters;
use Cosmira\Soda\Rules\Structure\MaxArguments;
use Cosmira\Soda\Rules\Usage\NoDeprecatedClassConstants;
use Cosmira\Soda\Rules\Usage\NoUnusedParameters;
use Cosmira\Soda\Rules\Usage\NoUnusedPrivateState;
use Cosmira\Soda\Support\ConfigException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ExternalParameterContractsTest extends TestCase
{
    public function testComposerDependencyContractIsParsedWithoutExecution(): void
    {
        $this->withProject(function (string $root): void {
            $this->write($root, 'vendor/vendor/api/src/Scope.php', '<?php namespace Vendor\Api; file_put_contents(__DIR__."/executed", "bad"); interface Scope { public function apply($builder, $model); }');
            $this->write($root, 'vendor/autoload.php', '<?php throw new RuntimeException("Autoloader must not execute");');
            $path = $this->write($root, 'src/OwnScope.php', '<?php namespace App; class OwnScope implements \Vendor\Api\Scope { public function apply($builder, $model) {} }');
            self::assertSame([], $this->findings([$path]));
            self::assertFileDoesNotExist($root.'/vendor/vendor/api/src/executed');
        });
    }

    public function testFactoryDocFailureIdentifiesTheDependency(): void
    {
        $this->withProject(function (string $root): void {
            $source = '<?php namespace Vendor\Api; class Base {
                public function run($class, $node) { $handler = $this->make($class); return $handler->resolve($node); }
                /** @return '.str_repeat('A', 2000).'[] */ private function make($class) { return new $class; }
            }';
            $this->write($root, 'vendor/vendor/api/src/Base.php', $source);
            $path = $this->write($root, 'src/Job.php', '<?php class Job extends Vendor\Api\Base {}');
            $this->expectException(ConfigException::class);
            $this->expectExceptionMessage('Base.php: Cannot parse PHPDoc');
            $previous = ini_set('pcre.backtrack_limit', '500');

            try {
                $this->findings([$path]);
            } finally {
                ini_set('pcre.backtrack_limit', $previous);
            }
        });
    }

    #[TestWith(['composer.json', '{', 'Syntax error'])]
    #[TestWith(['composer.json', '[]', 'expected Composer metadata'])]
    #[TestWith(['composer.json', '{"autoload":{"psr-4":{"App":"src"}}}', 'autoload.psr-4 prefix'])]
    #[TestWith(['composer.json', '{"autoload":{"psr-4":"broken"}}', 'autoload.psr-4'])]
    #[TestWith(['composer.json', '{"autoload-dev":{"psr-4":{"App\\\\":[false]}}}', 'autoload-dev.psr-4'])]
    #[TestWith(['composer.json', '{"config":{"vendor-dir":null}}', 'config.vendor-dir'])]
    #[TestWith(['vendor/composer/installed.json', '{"packages":[{"install-path":""}]}', 'packages[0].install-path'])]
    #[TestWith(['composer.json', '{"config":{"vendor-dir":42}}', 'config.vendor-dir'])]
    #[TestWith(['vendor/composer/installed.json', '{"packages":"incomplete"}', 'packages'])]
    #[TestWith(['vendor/composer/installed.json', '{"packages":[{"install-path":false}]}', 'packages[0].install-path'])]
    #[TestWith(['vendor/composer/installed.json', '{"packages":[{"install-path":"../api","autoload":{"psr-4":false}}]}', 'packages[0].autoload.psr-4'])]
    #[TestWith(['composer.json', '{"autoload":[]}', 'autoload must be an object'])]
    #[TestWith(['composer.json', '{"config":[]}', 'config must be an object'])]
    #[TestWith(['composer.json', '{"replace":[]}', 'replace must be an object'])]
    #[TestWith(['composer.json', '{"autoload":{"psr-4":[]}}', 'autoload.psr-4 must be an object'])]
    #[TestWith(['composer.json', '{"autoload":{"psr-4":{"App\\\\":{"0":"src/"}}}}', 'autoload.psr-4[App\\]'])]
    #[TestWith(['vendor/composer/installed.json', '{}', 'packages must be a list'])]
    #[TestWith(['vendor/composer/installed.json', '{"packages":{}}', 'packages must be a list'])]
    #[TestWith(['vendor/composer/installed.json', '{"packages":{"0":{}}}', 'packages must be a list'])]
    #[TestWith(['vendor/composer/installed.json', '{"packages":[[]]}', 'packages[0] must be an object'])]
    public function testMalformedMetadataStopsAnalysisAtTheSource(string $file, string $json, string $reason): void
    {
        $this->withProject(function (string $root) use ($file, $json, $reason): void {
            $this->write($root, $file, $json);
            $path = $this->write($root, 'src/Job.php', '<?php class Job implements Local\Scope { function apply($item) {} }');
            $this->expectException(ConfigException::class);
            $this->expectExceptionMessage($file.': '.$reason);
            $this->findings([$path]);
        });
    }

    #[TestWith(['composer.json'])]
    #[TestWith(['vendor/composer/installed.json'])]
    public function testUnreadableMetadataRaisesAConfigurationError(string $file): void
    {
        $this->withProject(function (string $root) use ($file): void {
            $metadata = $this->write($root, $file, '{}');
            $path = $this->write($root, 'src/Job.php', '<?php class Job implements Local\Scope { function apply($item) {} }');
            self::assertTrue(chmod($metadata, 0000));

            try {
                if (is_readable($metadata)) {
                    self::markTestSkipped('Current account can read files regardless of their mode.');
                }

                $this->expectException(ConfigException::class);
                $this->expectExceptionMessage($file.': cannot read Composer metadata.');
                set_error_handler(static fn (int $severity, string $message) => throw new \ErrorException($message, 0, $severity));

                try {
                    $this->findings([$path]);
                } finally {
                    restore_error_handler();
                }
            } finally {
                chmod($metadata, 0600);
            }
        });
    }

    #[TestWith(['[]'])]
    #[TestWith(['{"packages":[]}'])]
    #[TestWith(['{"packages":[{"install-path":"../vendor/api","autoload":{"psr-4":[]}}]}'])]
    public function testEmptyComposerMappingsPreserveLocalContracts(string $installed): void
    {
        $this->withProject(function (string $root) use ($installed): void {
            $this->write($root, 'vendor/composer/installed.json', $installed);
            $this->write($root, 'composer.json', '{"config":{},"autoload":{"psr-4":{"Local\\\\":"lib/","Empty\\\\":[]}}}');
            $this->write($root, 'lib/Scope.php', '<?php namespace Local; interface Scope { function apply($item); }');
            $path = $this->write($root, 'src/Job.php', '<?php class Job implements Local\Scope { function apply($item, $extra = null) {} }');
            $findings = $this->findings([$path]);
            self::assertCount(1, $findings);
            self::assertStringContainsString('$extra', $findings[0]->message);
        });
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testCustomVendorDirectorySuppliesInstalledContracts(bool $absolute): void
    {
        $this->withProject(function (string $root) use ($absolute): void {
            rename($root.'/vendor', $root.'/dependencies');
            $this->write($root, 'composer.json', json_encode([
                'config' => ['vendor-dir' => $absolute ? $root.'/dependencies' : 'dependencies'],
            ], JSON_THROW_ON_ERROR));
            $this->write($root, 'dependencies/vendor/api/src/Scope.php', '<?php namespace Vendor\Api; interface Scope { function apply($item); }');
            $path = $this->write($root, 'src/Job.php', '<?php class Job implements Vendor\Api\Scope { function apply($item, $extra = null) {} }');
            $findings = $this->findings([$path]);
            self::assertCount(1, $findings);
            self::assertStringContainsString('$extra', $findings[0]->message);
        });
    }

    public function testAbsoluteInstallPathSuppliesTheInterfaceContract(): void
    {
        $this->withProject(function (string $root): void {
            $this->write($root, 'vendor/composer/installed.json', json_encode(['packages' => [[
                'install-path' => $root.'/packages/api',
                'autoload'     => ['psr-4' => ['Vendor\\Api\\' => 'src/']],
            ]]], JSON_THROW_ON_ERROR));
            $this->write($root, 'packages/api/src/Scope.php', '<?php namespace Vendor\Api; interface Scope { function apply($item); }');
            $path = $this->write($root, 'src/Job.php', '<?php class Job implements Vendor\Api\Scope { function apply($item, $extra = null) {} }');

            $findings = $this->findings([$path]);

            self::assertCount(1, $findings);
            self::assertStringContainsString('$extra', $findings[0]->message);
        });
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAbsolutePsr4DirectorySuppliesTheInterfaceContract(bool $installed): void
    {
        $this->withProject(function (string $root) use ($installed): void {
            $autoload = ['psr-4' => ['Library\\' => ['missing/', $root.'/shared']]];
            if ($installed) {
                $this->write($root, 'vendor/composer/installed.json', json_encode(['packages' => [[
                    'install-path' => '../vendor/library',
                    'autoload'     => $autoload,
                ]]], JSON_THROW_ON_ERROR));
            } else {
                $this->write($root, 'composer.json', json_encode(['autoload' => $autoload], JSON_THROW_ON_ERROR));
            }

            $this->write($root, 'shared/Scope.php', '<?php namespace Library; interface Scope { function apply($item); }');
            $path = $this->write($root, 'src/Job.php', '<?php class Job implements Library\Scope { function apply($item, $extra = null) {} }');

            $findings = $this->findings([$path]);

            self::assertCount(1, $findings);
            self::assertStringContainsString('$extra', $findings[0]->message);
        });
    }

    public function testExternalParameterPositionsAreFixedButAdditionalModesAreNot(): void
    {
        $this->withProject(function (string $root): void {
            $this->write($root, 'vendor/vendor/api/src/Stream.php', <<<'PHP'
                <?php namespace Vendor\Api;
                throw new \RuntimeException("The dependency must not run");
                interface Stream { public function seek(int $origin); }
                PHP);
            $path = $this->write($root, 'src/Buffer.php', <<<'PHP'
                <?php namespace App;
                class Buffer implements \Vendor\Api\Stream {
                    public function seek(int $whence, bool $flush = false) {
                        match ($whence) { SEEK_SET => absolute(), SEEK_CUR => relative() };
                        $flush ? flushBuffer() : discardBuffer();
                    }
                }
                PHP);
            $modes = (new Runner)->check([$path], [new NoModeParameters])->violations;
            self::assertCount(1, $modes);
            self::assertStringContainsString('$flush', $modes[0]->message);
        });
    }

    #[TestWith(['zip'])]
    #[TestWith(['tar'])]
    #[TestWith(['phar'])]
    public function testBrokenArchiveStopsOnlyWhenSourceLookupNeedsIt(string $extension): void
    {
        $this->withProject(function (string $root) use ($extension): void {
            $name = 'contracts.'.$extension;
            $this->write($root, 'vendor/vendor/api/'.$name, 'truncated');
            $this->write($root, 'vendor/vendor/api/src/Scope.php', '<?php namespace Vendor\Api; interface Scope { function apply($item); }');
            $path = $this->write($root, 'src/Job.php', '<?php class Job implements \Vendor\Api\Scope { function apply($item) {} }');
            self::assertSame([], $this->findings([$path]));

            $this->write($root, 'src/Job.php', '<?php class Job implements \Vendor\Api\Missing { function apply($item) {} }');
            $this->expectException(ConfigException::class);
            $this->expectExceptionMessage($name);
            $this->findings([$path]);
        });
    }

    public function testConstantLookupKeepsAmbiguousArchiveEntriesSeparate(): void
    {
        $this->withProject(function (string $root): void {
            $this->write($root, 'vendor/vendor/api/bootstrap.php', '<?php');
            $first = new \PharData($root.'/vendor/vendor/api/first.zip');
            $first['Price.php'] = '<?php namespace Vendor\Api; class Price { /** @deprecated */ const OLD = 1; }';
            $first['Status.php'] = '<?php namespace Vendor\Api; class Status { /** @deprecated */ const OLD = 1; }';
            $second = new \PharData($root.'/vendor/vendor/api/second.tar');
            $second['Price.php'] = '<?php namespace Vendor\Api; class Price { const OLD = 1; }';
            $path = $this->write($root, 'src/Job.php', '<?php echo Vendor\Api\Price::OLD, Vendor\Api\Status::OLD;');

            $result = (new Runner)->check([$path], [new NoDeprecatedClassConstants]);
            self::assertCount(1, $result->violations);
            self::assertStringContainsString('Status::OLD', $result->violations->first()->message);
        });
    }

    #[TestWith(['api', 'zip'])]
    #[TestWith(['api[1]', 'tar'])]
    public function testArchivedDependencyContractsAreParsedWithoutExecution(string $package, string $extension): void
    {
        $this->withProject(function (string $root) use ($package, $extension): void {
            $this->write($root, 'vendor/composer/installed.json', json_encode(['packages' => [[
                'name'     => 'vendor/api', 'install-path' => '../vendor/'.$package,
                'autoload' => ['files' => ['bootstrap.php']],
            ]]], JSON_THROW_ON_ERROR));
            $this->write($root, 'vendor/vendor/'.$package.'/bootstrap.php', '<?php throw new \\RuntimeException("Do not execute");');
            $archive = new \PharData($root.'/vendor/vendor/'.$package.'/contracts.'.$extension);
            $archive['unrelated/Scope.php'] = '<?php namespace Unrelated; interface Scope { public function apply($input); }';
            $archive['definitions/BaseScope.php'] = '<?php namespace Vendor\\Api; interface BaseScope { public function apply($input, $context); }';
            $archive['definitions/Scope.php'] = '<?php namespace Vendor\\Api; throw new \\RuntimeException("Do not execute"); interface Scope extends BaseScope {}';
            unset($archive);
            $path = $this->write($root, 'src/OwnScope.php', '<?php namespace App; class OwnScope implements \\Vendor\\Api\\Scope { public function apply($input, $context, $extra = null) {} public function ownMethod($input) {} }');
            $findings = $this->findings([$path]);
            self::assertCount(2, $findings);
            self::assertStringContainsString('$extra', $findings[0]->message);
            self::assertStringContainsString('$input', $findings[1]->message);
        });
    }

    public function testUnrelatedArchivedDeclarationDoesNotResolvePublicInputsOrExemptPrivateInputs(): void
    {
        $this->withProject(function (string $root): void {
            $this->write($root, 'vendor/vendor/api/bootstrap.php', '<?php throw new \\RuntimeException("Do not execute");');
            $archive = new \PharData($root.'/vendor/vendor/api/contracts.zip');
            $archive['definitions/Scope.php'] = '<?php namespace Unrelated; interface Scope { public function apply($input); }';
            unset($archive);
            $path = $this->write($root, 'src/OwnScope.php', '<?php namespace App; class OwnScope implements \\Vendor\\Api\\Scope { public function apply($input, $extra = null) {} }');
            self::assertSame([], $this->findings([$path]));
            $this->write($root, 'src/OwnScope.php', '<?php namespace App; class OwnScope implements \\Vendor\\Api\\Scope { public function apply($input, $extra = null) {} private function own($unused) {} }');
            $findings = $this->findings([$path]);
            self::assertCount(1, $findings);
            self::assertSame('own', $findings[0]->method);
            self::assertStringContainsString('$unused', $findings[0]->message);
            $archive = new \PharData($root.'/vendor/vendor/api/contracts.zip');
            $archive['definitions/Scope.php'] = '<?php namespace Vendor\\Api; interface Scope { public function apply($input); }';
            unset($archive);
            $findings = $this->findings([$path]);
            self::assertCount(2, $findings);
            self::assertSame(['apply', 'own'], array_column($findings, 'method'));
            self::assertStringContainsString('$extra', $findings[0]->message);
            self::assertStringContainsString('$unused', $findings[1]->message);
        });
    }

    #[TestWith(['interface Scope {}', 'interface Scope { function apply($item); }'])]
    #[TestWith(['interface Scope { function apply($item); }', 'interface Scope {}'])]
    #[TestWith(['if ($flag) { interface Scope { function apply($item); } } else { interface Scope {} }', null])]
    public function testAmbiguousDependencyCannotProveAnEmptyContract(string $first, ?string $second): void
    {
        $this->withProject(function (string $root) use ($first, $second): void {
            $this->write($root, 'vendor/vendor/api/missing/Scope.php', '<?php namespace Vendor\Api; '.$first);
            if ($second !== null) {
                $this->write($root, 'vendor/vendor/api/src/Scope.php', '<?php namespace Vendor\Api; '.$second);
            }

            $path = $this->write($root, 'src/Job.php', '<?php
                interface Local extends Vendor\Api\Scope {}
                class Job implements Vendor\Api\Scope { function apply($item) {} }');
            $result = (new Runner)->check([$path], [new NoEmptyLocalInterfaces, new NoUnusedParameters]);

            self::assertSame([], array_column($result->violations->all(), 'message'));
        });
    }

    public function testTraitImportConflictIdentifiesTheDependency(): void
    {
        $this->withProject(function (string $root): void {
            $this->write($root, 'vendor/vendor/api/src/Reads.php', '<?php namespace Vendor\Api; use A\One; use B\One; trait Reads {}');
            $path = $this->write($root, 'src/Job.php', '<?php class Job { use Vendor\Api\Reads; private $id; }');

            $this->expectException(ConfigException::class);
            $this->expectExceptionMessage('Reads.php:');
            (new Runner)->check([$path], [new NoUnusedPrivateState]);
        });
    }

    #[TestWith([NoEmptyLocalInterfaces::class, 'interface Scope {}', 'interface Local extends Vendor\Api\Scope {}', ['Local']])]
    #[TestWith([NoDeprecatedClassConstants::class, 'class Scope { /** @deprecated */ const OLD = 1; }', 'echo Vendor\Api\Scope::OLD;', [null]])]
    #[TestWith([NoUnusedPrivateState::class, 'trait Scope { function read() { return $this->id; } }', 'class Job { use Vendor\Api\Scope; private $id; }', []])]
    public function testEveryCandidateIsParsedAndOnlyMatchingDeclarationsCount(string $rule, string $declaration, string $source, array $expected): void
    {
        $this->withProject(function (string $root) use ($rule, $declaration, $source, $expected): void {
            $this->write($root, 'vendor/vendor/api/missing/Scope.php', '<?php namespace Vendor\Api; '.$declaration);
            $this->write($root, 'vendor/vendor/api/src/Scope.php', '<?php namespace Other; '.$declaration);
            $path = $this->write($root, 'src/Job.php', '<?php '.$source);
            $result = (new Runner)->check([$path], [new $rule]);

            self::assertSame($expected, array_column($result->violations->all(), 'class'));

            $broken = $this->write($root, 'vendor/vendor/api/src/Scope.php', '<?php interface Broken {');
            $this->expectException(ConfigException::class);
            $this->expectExceptionMessage(realpath($broken).': Syntax error');
            (new Runner)->check([$path], [new $rule]);
        });
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAmbiguousSiblingCannotSupplyAnInheritedContract(bool $separateFile): void
    {
        $this->withProject(function (string $root) use ($separateFile): void {
            $base = 'interface Base { function apply($item); }';
            $source = 'interface Base {}';
            if ($separateFile) {
                $this->write($root, 'vendor/vendor/api/src/Base.php', '<?php namespace Vendor\Api; '.$base);
            } else {
                $source = 'if ($flag) { '.$base.' } else { '.$source.' }';
            }

            $this->write($root, 'vendor/vendor/api/src/Scope.php', '<?php namespace Vendor\Api; '.$source.' interface Scope extends Base {}');
            $path = $this->write($root, 'src/Job.php', '<?php interface Local extends Vendor\Api\Scope {}');

            self::assertCount(0, (new Runner)->check([$path], [new NoEmptyLocalInterfaces])->violations);
        });
    }

    public function testOneFileCanSupplyTwoDifferentAncestors(): void
    {
        $this->withProject(function (string $root): void {
            $this->write($root, 'composer.json', json_encode([
                'autoload' => ['psr-4' => ['First\\' => 'api/', 'Second\\' => 'api/']],
            ], JSON_THROW_ON_ERROR));
            $this->write($root, 'api/Scope.php', '<?php namespace First; interface Scope {} namespace Second; interface Scope {}');
            $path = $this->write($root, 'src/Job.php', '<?php interface Local extends First\Scope, Second\Scope {}');
            $result = (new Runner)->check([$path], [new NoEmptyLocalInterfaces]);

            self::assertSame(['Local'], array_column($result->violations->all(), 'class'));
        });
    }

    public function testLocalInterfacesInheritExternalContractsWithoutExecutingThem(): void
    {
        $this->withProject(function (string $root): void {
            $this->write($root, 'vendor/vendor/api/src/Scope.php', '<?php namespace Vendor\Api; throw new \LogicException; interface Scope { function apply($item); }');
            $this->write($root, 'vendor/vendor/api/src/Marker.php', '<?php namespace Vendor\Api; interface Marker {}');
            $path = $this->write($root, 'src/Local.php', '<?php interface Local extends \Vendor\Api\Scope {} interface EmptyMarker extends \Vendor\Api\Marker {}');

            $result = (new Runner)->check([$path], [new NoEmptyLocalInterfaces]);
            self::assertSame(['EmptyMarker'], array_column($result->violations->all(), 'class'));
        });
    }

    public function testExternalAncestorsResolveTransitivelyAndExtraInputsRemainChecked(): void
    {
        $this->withProject(function (string $root): void {
            $this->write($root, 'vendor/vendor/api/src/BaseScope.php', '<?php namespace Vendor\Api; interface BaseScope { public function apply($builder, $model); }');
            $this->write($root, 'vendor/vendor/api/src/Scope.php', '<?php namespace Vendor\Api; interface Scope extends BaseScope {}');
            $path = $this->write($root, 'src/OwnScope.php', '<?php namespace App; class OwnScope implements \Vendor\Api\Scope { public function apply($builder, $model, $extra = null) {} }');
            $findings = $this->findings([$path]);
            self::assertCount(1, $findings);
            self::assertSame($path, $findings[0]->file);
            self::assertStringContainsString('$extra', $findings[0]->message);
        });
    }

    #[TestWith(['<?php broken syntax !!!', 'Syntax error'])]
    #[TestWith(['<?php namespace Vendor\Api; use A\One; use B\One;', 'already in use'])]
    public function testInvalidDependencyStopsAnalysisWithItsPath(string $source, string $reason): void
    {
        $this->withProject(function (string $root) use ($source, $reason): void {
            $this->write($root, 'vendor/vendor/api/src/Scope.php', $source);
            $path = $this->write($root, 'src/Job.php', '<?php class Job implements \Vendor\Api\Scope { function apply($item) {} }');
            $this->expectException(ConfigException::class);
            $this->expectExceptionMessageMatches('~Scope\.php: .*'.$reason.'~i');
            $this->findings([$path]);
        });
    }

    public function testUnresolvedOrUnrelatedDependencyDoesNotExemptPrivateInputs(): void
    {
        $this->withProject(function (string $root): void {
            $this->write($root, 'vendor/vendor/api/src/Scope.php', '<?php namespace Vendor\Api; interface Scope { public function apply($builder, $model); }');
            $path = $this->write($root, 'src/OwnScope.php', '<?php namespace App; class OwnScope implements \Missing\Scope { public function apply($builder, $model) {} }');
            self::assertSame([], $this->findings([$path]));
            $this->write($root, 'src/OwnScope.php', '<?php namespace App; class OwnScope implements \Missing\Scope { public function apply($builder, $model) {} private function own($builder, $model) {} }');
            $findings = $this->findings([$path]);
            self::assertCount(2, $findings);
            self::assertSame(['own', 'own'], array_column($findings, 'method'));
            self::assertStringContainsString('$builder', $findings[0]->message);
            self::assertStringContainsString('$model', $findings[1]->message);
            $this->write($root, 'vendor/vendor/api/src/Scope.php', '<?php namespace Vendor\Api; interface Scope { public function apply($builder); }');
            $this->write($root, 'src/OwnScope.php', '<?php namespace App; class OwnScope implements \Vendor\Api\Scope { public function apply($builder, $model) {} private function own($builder, $model) {} }');
            $findings = $this->findings([$path]);
            self::assertCount(3, $findings);
            self::assertSame(['apply', 'own', 'own'], array_column($findings, 'method'));
            self::assertStringContainsString('$model', $findings[0]->message);
        });
    }

    public function testArgumentLimitUsesInstalledParentTraitWithoutExecutingIt(): void
    {
        $this->withProject(function (string $root): void {
            $this->write($root, 'vendor/vendor/api/src/Relations.php', '<?php namespace Vendor\Api; throw new \RuntimeException("Do not execute"); trait Relations { protected function relation($a, $b, $c, $d) {} }');
            $this->write($root, 'vendor/vendor/api/src/Model.php', '<?php namespace Vendor\Api; class Model { use Relations; }');
            $trait = $this->write($root, 'src/Relations.php', '<?php namespace App; trait Relations { protected function relation($a, $b, $c, $d) {} }');
            $host = $this->write($root, 'src/Model.php', '<?php namespace App; class Model extends \Vendor\Api\Model { use Relations; }');
            $config = Soda::configure()->with([new MaxArguments(3)]);
            self::assertTrue((new Runner)->check([$trait, $host], $config->checks())->isPassing());
            self::assertTrue((new Runner)->check([$host, $trait], $config->checks())->isPassing());
            file_put_contents($trait, '<?php namespace App; trait Relations { protected function relation($a, $b, $c, $d, $extra) {} }');
            self::assertCount(1, (new Runner)->check([$trait, $host], $config->checks())->violations);
        });
    }

    private function findings(array $paths): array
    {
        return (new Runner)->check($paths, Soda::configure()->with([new NoUnusedParameters])->checks())->violations->all();
    }

    private function withProject(callable $test): void
    {
        $root = tempnam(sys_get_temp_dir(), 'soda-composer-contract-');
        unlink($root);
        mkdir($root);

        try {
            $this->write($root, 'vendor/composer/installed.json', json_encode(['packages' => [[
                'name'     => 'vendor/api', 'install-path' => '../vendor/api',
                'autoload' => ['psr-4' => ['Vendor\\Api\\' => ['missing/', 'src/']]],
            ]]], JSON_THROW_ON_ERROR));
            $test($root);
        } finally {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
        }
    }

    private function write(string $root, string $relative, string $source): string
    {
        $path = $root.'/'.$relative;
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), recursive: true);
        }
        file_put_contents($path, $source);

        return $path;
    }
}
