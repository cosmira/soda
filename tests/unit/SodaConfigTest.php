<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Config\ConfigLoader;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Rules\Naming\ClassNameLength;
use Cosmira\Soda\Rules\Structure\MaxArguments;
use Cosmira\Soda\Rules\Structure\MaxFileLoc;
use Cosmira\Soda\Rules\Structure\MaxMethodLength;
use Cosmira\Soda\Support\ConfigException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class SodaConfigTest extends TestCase
{
    #[TestWith([MaxArguments::class])]
    #[TestWith([Check::class])]
    public function testRuleRejectsClassesThatCannotBeConstructedDirectly(string $class): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($class.' cannot be constructed without arguments. Pass a configured instance to with().');

        Soda::configure()->rule($class);
    }

    public function testRuleAcceptsOptionalConstructorArguments(): void
    {
        $checks = Soda::configure()->rule(ClassNameLength::class)->checks();

        self::assertEquals([new ClassNameLength], $checks);
    }

    public function testWithAcceptsRuleInstances(): void
    {
        $soda = Soda::configure()
            ->with([
                new MaxMethodLength(80),
                new MaxFileLoc(500),
            ]);

        $checkers = $soda->checks();

        $this->assertCount(2, $checkers);
        $this->assertInstanceOf(MaxMethodLength::class, $checkers[0]);
        $this->assertInstanceOf(MaxFileLoc::class, $checkers[1]);
    }

    public function testWithIsChainable(): void
    {
        $soda = Soda::configure()
            ->with([new MaxFileLoc(300)])
            ->with([new MaxMethodLength(100)]);

        $this->assertCount(2, $soda->checks());
    }

    public function testStandardRulesDeclaresEveryEnabledRuleId(): void
    {
        $soda = Soda::configure()->with(RuleCatalog::standard());

        $this->assertSame(array_keys(RuleCatalog::standardDefinitions()), array_map(fn ($check) => $check->id(), $soda->checks()));
    }

    public function testWithRejectsInvalidType(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Soda::configure()->with([new \stdClass]);
    }

    public function testCustomArrayPreservesInstancesAndRegistrationOrder(): void
    {
        $first = new MaxFileLoc(300);
        $second = new MaxMethodLength(70);
        $config = Soda::configure();

        $this->assertSame($config, $config->with([$first, $second])->with([$first]));
        $this->assertSame([$first, $second, $first], $config->checks());
    }

    public function testEmptyRuleSetKeepsConfigurationEmpty(): void
    {
        $this->assertSame([], Soda::configure()->with([])->checks());
    }

    public function testWithPathsRegistersAnalysisPaths(): void
    {
        $soda = Soda::configure()->withPaths(['src/', 'tests/']);

        $this->assertSame(['src/', 'tests/'], $soda->paths());
    }

    public function testClassBodyPathsAccumulateWithoutKeepingInvalidBatches(): void
    {
        $config = Soda::configure()->measureClassBodiesIn(['Models/*.php'])->measureClassBodiesIn(['Actions/*.php']);

        try {
            $config->measureClassBodiesIn(['Jobs/*.php', '']);
            self::fail('An empty path must be rejected.');
        } catch (InvalidArgumentException) {
            self::assertSame(['Models/*.php', 'Actions/*.php'], $config->classBodyPaths());
        }
    }

    public function testExcludeAccumulatesPathsAndIsChainable(): void
    {
        $config = Soda::configure();

        $this->assertSame($config, $config->exclude(['generated'])->exclude(['/tmp/cache']));
        $this->assertSame(['generated', '/tmp/cache'], $config->excludedPaths());
        $this->assertSame([], Soda::configure()->excludedPaths());
    }

    #[TestWith(["bad\0path"])]
    #[TestWith([''])]
    #[TestWith([42])]
    public function testExcludeRejectsInvalidPaths(mixed $path): void
    {
        $this->expectException(InvalidArgumentException::class);

        Soda::configure()->exclude([$path]);
    }

    public function testInvalidRuleDoesNotRegisterEarlierRulesInTheBatch(): void
    {
        $first = new MaxFileLoc(30);
        $config = Soda::configure()->with([$first]);

        try {
            $config->with([new MaxMethodLength(10), 42]);
            self::fail('Expected invalid rule to be rejected.');
        } catch (InvalidArgumentException) {
            self::assertSame([$first], $config->checks());
        }
    }

    #[TestWith([42])]
    #[TestWith(["bad\0path"])]
    public function testRejectedRootsLeaveConfigurationIntact(mixed $path): void
    {
        $config = Soda::configure()->withPaths(['src']);

        try {
            $config->withPaths(['app', $path]);
            self::fail('Expected invalid root to be rejected.');
        } catch (InvalidArgumentException) {
            self::assertSame(['src'], $config->paths());
        }
    }

    public function testRejectedExclusionsLeaveConfigurationIntact(): void
    {
        $config = Soda::configure()->exclude(['vendor']);

        try {
            $config->exclude(['*', "bad\0path"]);
            self::fail('Expected invalid path to be rejected.');
        } catch (InvalidArgumentException) {
            self::assertSame(['vendor'], $config->excludedPaths());
        }
    }

    public function testFromPhpConfiguratorFileLoadsInstance(): void
    {
        $path = sys_get_temp_dir().'/soda-php-cfg-'.uniqid().'.php';
        file_put_contents($path, <<<'PHP'
<?php
declare(strict_types=1);
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Structure\MaxMethodLength;
return Soda::configure()
    ->withPaths(['src/'])
    ->with([new MaxMethodLength(77)]);
PHP);

        try {
            $qc = (new ConfigLoader())->load($path);
            $this->assertCount(1, $qc->checks());
            $this->assertInstanceOf(MaxMethodLength::class, $qc->checks()[0]);
            $this->assertSame(['src/'], $qc->paths());
        } finally {
            unlink($path);
        }
    }

    #[TestWith(['rule("MissingRule")', InvalidArgumentException::class])]
    #[TestWith(['rule(\Cosmira\Soda\Rules\Structure\MaxArguments::class)', ConfigException::class])]
    #[TestWith(['withPaths([""])', InvalidArgumentException::class])]
    #[TestWith(['with(\Cosmira\Soda\Config\RuleCatalog::checks("physical_complexity"))', ConfigException::class])]
    public function testInvalidConfigIdentifiesTheFileAndPreservesTheCause(string $call, string $cause): void
    {
        $path = sys_get_temp_dir().'/soda-invalid-'.uniqid().'.php';
        file_put_contents($path, '<?php $path = "src"; return \Cosmira\Soda\Config\Soda::configure()->'.$call.';');

        try {
            (new ConfigLoader)->resolve([__FILE__], $path);
            self::fail('Invalid configuration accepted.');
        } catch (ConfigException $error) {
            self::assertInstanceOf($cause, $error->getPrevious());
            self::assertSame($path.': '.$error->getPrevious()->getMessage(), $error->getMessage());
        } finally {
            unlink($path);
        }
    }

    public function testInvalidPhpConfigReportsTheParseLocation(): void
    {
        $path = sys_get_temp_dir().'/soda-invalid-php-'.uniqid().'.php';
        file_put_contents($path, "<?php\n\nreturn (;\n");

        try {
            (new ConfigLoader)->load($path);
            self::fail('Invalid PHP configuration accepted.');
        } catch (ConfigException $error) {
            self::assertInstanceOf(\ParseError::class, $error->getPrevious());
            self::assertSame(realpath($path).':3: '.$error->getPrevious()->getMessage(), $error->getMessage());
        } finally {
            unlink($path);
        }
    }

    public function testFromPhpConfiguratorFileRejectsNonCallable(): void
    {
        $path = sys_get_temp_dir().'/soda-php-bad-'.uniqid().'.php';
        file_put_contents($path, "<?php\nreturn [];\n");

        try {
            $this->expectException(ConfigException::class);
            (new ConfigLoader())->load($path);
        } finally {
            unlink($path);
        }
    }
}
