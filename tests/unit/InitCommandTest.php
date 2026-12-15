<?php

declare(strict_types=1);

namespace Cosmira\Soda\Commands;

use Cosmira\Soda\Application;
use Cosmira\Soda\Config\ConfigLoader;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Config\SodaConfig;
use Cosmira\Soda\Config\SodaInitFileEmitter;
use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Console\OutputStyle;
use Illuminate\Events\Dispatcher;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class InitCommandTest extends TestCase
{
    public function testInitCreatesFileWithAllPossibleRules(): void
    {
        $dir = sys_get_temp_dir().'/soda-init-test-'.uniqid();
        mkdir($dir, 0700, true);
        $path = $dir.'/soda.php';

        $cwd = getcwd();
        chdir($dir);

        try {
            $container = new Application();
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add(new InitCommand());

            $input = new ArrayInput(['command' => 'init']);
            $output = new BufferedOutput();

            $exitCode = $artisan->run($input, new OutputStyle($input, $output));

            $this->assertSame(0, $exitCode);
            $this->assertFileExists($path);

            $content = file_get_contents($path);
            $this->assertNotFalse($content);
            $this->assertStringContainsString('Soda::configure()', $content);
            $this->assertStringContainsString('->withPaths([', $content);
            $this->assertStringContainsString("'src/'", $content);
            $this->assertStringContainsString('->with([', $content);

            foreach (RuleCatalog::standardDefinitions() as $id => $init) {
                $expression = 'new '.$this->shortName($init['class']).'(';
                $this->assertStringContainsString($expression, $content, $id);
            }

            $this->assertStringContainsString('new MaxMethodLength(100)', $content);
            $this->assertStringContainsString('new MaxFileLoc(700)', $content);
            $this->assertStringContainsString('new MaxLineLength(100)', $content);
            $this->assertStringContainsString('new VariableNameLength(min: 2, max: 16)', $content);
            $this->assertStringContainsString('new MethodNameLength(min: 2, max: 32)', $content);
            $this->assertStringContainsString('new ClassNameLength(min: 2, max: 32)', $content);
            $this->assertStringContainsString('new NamespaceNameLength(min: 3, max: 32)', $content);
            $this->assertStringContainsString('new MaxLayerDominancePercentage(', $content);
            $this->assertStringContainsString('new MethodsFollowCallOrder()', $content);
            $this->assertStringNotContainsString('new MultilineMethodPhpDoc(', $content);
            $this->assertStringNotContainsString('new MultilinePropertyPhpDoc(', $content);
            $this->assertStringNotContainsString('new MultilineConstantPhpDoc(', $content);

            $config = (new ConfigLoader())->load($path);

            $this->assertEquals(RuleCatalog::standard(), $config->checks());
            $rulesById = [];
            foreach ($config->checks() as $check) {
                $rulesById[$check->id()] = $check;
            }
            $this->assertArrayNotHasKey('max_arguments', $rulesById);
            $this->assertSame(
                array_keys(RuleCatalog::standardDefinitions()),
                array_map(static fn ($check): string => $check->id(), $config->checks()),
            );
            $this->assertNotEmpty($config->checks());
            $this->assertCount(count(RuleCatalog::standardDefinitions()), $config->checks());
            $checkerClasses = array_map(static fn (object $checker): string => $checker::class, $config->checks());
            $this->assertSame(array_values(array_unique($checkerClasses)), $checkerClasses);
            $this->assertInstanceOf(SodaConfig::class, $config);
            $this->assertSame(['src/'], $config->paths());
        } finally {
            chdir($cwd);
            if (is_file($path)) {
                unlink($path);
            }

            rmdir($dir);
        }
    }

    private function shortName(string $fqcn): string
    {
        return substr($fqcn, strrpos($fqcn, '\\') + 1);
    }

    public function testInitCopiesTheStandardConfiguration(): void
    {
        $this->assertSame(
            file_get_contents(dirname(__DIR__, 2).'/resources/standard.php'),
            SodaInitFileEmitter::emit(),
        );
        $configuration = tempnam(sys_get_temp_dir(), 'soda-standard-');
        file_put_contents($configuration, SodaInitFileEmitter::emit());

        try {
            $this->assertEquals(RuleCatalog::standard(), (require $configuration)->checks());
        } finally {
            unlink($configuration);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testInitFailsWhenSodaPhpAlreadyExists(bool $brokenLink): void
    {
        $dir = sys_get_temp_dir().'/soda-init-fail-'.uniqid();
        mkdir($dir, 0700, true);
        if ($brokenLink) {
            $target = $dir.'/target.php';
            self::assertTrue(touch($target));
            self::assertTrue(symlink(realpath($target), $dir.'/soda.php'));
            self::assertTrue(unlink($target));
        } else {
            file_put_contents($dir.'/soda.php', "<?php\nreturn static function (): void {};\n");
        }

        $cwd = getcwd();
        chdir($dir);

        try {
            $container = new Application();
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add(new InitCommand());

            $input = new ArrayInput(['command' => 'init']);
            $output = new BufferedOutput();

            $exitCode = $artisan->run($input, new OutputStyle($input, $output));

            $this->assertSame(1, $exitCode);
            self::assertStringContainsString('already exists', $output->fetch());
            if ($brokenLink) {
                self::assertTrue(is_link($dir.'/soda.php'));
                self::assertFileDoesNotExist($dir.'/target.php');
            } else {
                $this->assertSame("<?php\nreturn static function (): void {};\n", file_get_contents($dir.'/soda.php'));
            }
        } finally {
            chdir($cwd);
            unlink($dir.'/soda.php');
            if (is_file($dir.'/target.php')) {
                unlink($dir.'/target.php');
            }
            rmdir($dir);
        }
    }
}
