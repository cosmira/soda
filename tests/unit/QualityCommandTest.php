<?php

declare(strict_types=1);
/*
 * This file is part of Soda.
 *
 * (c) Cosmira
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cosmira\Soda\Commands;

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Analyzer;
use Cosmira\Soda\Application;
use Cosmira\Soda\Reporting\QualityResult;
use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Console\OutputStyle;
use Illuminate\Events\Dispatcher;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

final class QualityCommandTest extends TestCase
{
    /** Keep enum coverage when changing the complexity collector. */
    #[Group('enum-workaround')]
    public function testQualityRunsOnFixtureWithEnumWithoutCrashing(): void
    {
        $container = new Application();
        $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
        $artisan->setAutoExit(false);
        $artisan->add($container->make(QualityCommand::class));

        $input = new ArrayInput([
            'command' => 'quality',
            'path'    => [__DIR__.'/../quality-fixture'],
        ]);
        $output = new BufferedOutput();

        $exitCode = $artisan->run($input, new OutputStyle($input, $output));

        $this->assertContains($exitCode, [0, 1], 'Не должно падать с AssertionError на Enum');
    }

    public function testReportJsonIncludesGateResultAndViolations(): void
    {
        $reportPath = sys_get_temp_dir().'/soda-quality-test-'.uniqid().'.json';

        $container = new Application();
        $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
        $artisan->setAutoExit(false);
        $artisan->add($container->make(QualityCommand::class));

        $input = new ArrayInput([
            'command'       => 'quality',
            'path'          => [__DIR__.'/../quality-fixture'],
            '--report-type' => 'json',
            '--report-file' => $reportPath,
        ]);
        $output = new BufferedOutput();

        $artisan->run($input, new OutputStyle($input, $output));

        $this->assertFileExists($reportPath);

        $json = file_get_contents($reportPath);
        unlink($reportPath);

        $data = json_decode($json, true);
        $this->assertIsArray($data);
        $this->assertArrayHasKey('schema_version', $data);
        $this->assertSame(4, $data['schema_version']);
        $this->assertArrayHasKey('passed', $data);
        $this->assertTrue($data['passed']);
        $this->assertArrayNotHasKey('score', $data);
        $this->assertArrayNotHasKey('metrics', $data);
        $this->assertArrayHasKey('violations', $data);
        $this->assertArrayNotHasKey('directories', $data);
        $this->assertArrayNotHasKey('files', $data);
        $this->assertArrayNotHasKey('loc', $data);
        $this->assertArrayNotHasKey('complexity', $data);
        $this->assertArrayNotHasKey('errors', $data);
    }

    public function testReportJsonIncludesViolationLocationAndMessage(): void
    {
        $project = $this->assignmentInConditionProject('soda-quality-json-violation');
        $reportPath = $project['dir'].'/quality.json';

        try {
            $container = new Application();
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add($container->make(QualityCommand::class));

            $input = new ArrayInput([
                'command'       => 'quality',
                'path'          => [$project['dir']],
                '--config'      => $project['soda'],
                '--report-type' => 'json',
                '--report-file' => $reportPath,
            ]);
            $output = new BufferedOutput();

            $exitCode = $artisan->run($input, new OutputStyle($input, $output));

            $this->assertSame(1, $exitCode);
            $json = file_get_contents($reportPath);
            $this->assertNotFalse($json);
            $data = json_decode($json, true);
            $this->assertIsArray($data);
            $this->assertFalse($data['passed']);
            $this->assertCount(1, $data['violations']);

            $violation = $data['violations'][0];
            $this->assertSame('no_assignment_in_condition', $violation['rule']);
            $this->assertSame(realpath($project['php']), $violation['file']);
            $this->assertNull($violation['method']);
            $this->assertNull($violation['class']);
            $this->assertSame(7, $violation['line']);
            $this->assertSame(1, $violation['value']);
            $this->assertSame(0, $violation['threshold']);
            $this->assertStringContainsString('Assignment inside condition', $violation['message']);
            $this->assertSame(
                'Assign first, then make the condition a pure question with no hidden state change.',
                $violation['recommendation'],
            );
        } finally {
            if (is_file($reportPath)) {
                unlink($reportPath);
            }

            $this->cleanupAssignmentInConditionProject($project);
        }
    }

    public function testReportJunitWritesFailedTestCases(): void
    {
        $project = $this->assignmentInConditionProject('soda-quality-junit');
        $reportPath = $project['dir'].'/quality-junit.xml';

        try {
            $container = new Application();
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add($container->make(QualityCommand::class));

            $input = new ArrayInput([
                'command'       => 'quality',
                'path'          => [$project['dir']],
                '--config'      => $project['soda'],
                '--report-type' => 'junit',
                '--report-file' => $reportPath,
            ]);
            $output = new BufferedOutput();

            $exitCode = $artisan->run($input, new OutputStyle($input, $output));

            $this->assertSame(1, $exitCode);
            $xml = file_get_contents($reportPath);
            $this->assertNotFalse($xml);
            $this->assertStringContainsString('<testsuite name="soda quality" tests="1" failures="1" errors="0">', $xml);
            $this->assertStringContainsString(
                '<testcase name="'.realpath($project['php']).':7 no_assignment_in_condition" file="'.realpath($project['php']).'" line="7">',
                $xml,
            );
            $this->assertStringContainsString('<failure type="no_assignment_in_condition" message="Assignment inside condition', $xml);
        } finally {
            if (is_file($reportPath)) {
                unlink($reportPath);
            }

            $this->cleanupAssignmentInConditionProject($project);
        }
    }

    public function testReportTeamCityPrintsFindingsAsFailedTests(): void
    {
        $project = $this->assignmentInConditionProject('soda-quality-teamcity');

        try {
            $container = new Application();
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add($container->make(QualityCommand::class));

            $input = new ArrayInput([
                'command'       => 'quality',
                'path'          => [$project['dir']],
                '--config'      => $project['soda'],
                '--report-type' => 'teamcity',
            ]);
            $output = new BufferedOutput();

            $exitCode = $artisan->run($input, new OutputStyle($input, $output));
            $text = $output->fetch();

            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString("##teamcity[testSuiteStarted name='soda quality']", $text);
            $this->assertStringContainsString(
                "##teamcity[testFailed name='".realpath($project['php']).':7 no_assignment_in_condition',
                $text,
            );
            $this->assertStringContainsString("message='Assignment inside condition", $text);
            $this->assertStringContainsString("##teamcity[testSuiteFinished name='soda quality']", $text);
        } finally {
            $this->cleanupAssignmentInConditionProject($project);
        }
    }

    #[TestWith([true, 'missing'])]
    #[TestWith([false, 'missing'])]
    #[TestWith([true, 'Example.php'])]
    #[TestWith([true, 'missing/*'])]
    public function testInvalidSourceAlongsideValidDirectoryStopsAnalysis(bool $explicit, string $invalid): void
    {
        $project = $this->minimalConfiguredProject('soda-invalid-root');
        $dir = $project['dir'];
        $report = $dir.'/quality.json';
        $paths = [$dir, $dir.'/'.$invalid];
        $arguments = ['command' => 'quality', '--report-type' => 'json', '--report-file' => $report];
        if ($explicit) {
            $arguments['path'] = $paths;
        } else {
            file_put_contents($project['soda'], '<?php return \Cosmira\Soda\Config\Soda::configure()->withPaths('.var_export($paths, true).')->with([]);');
            $arguments['--config'] = $project['soda'];
        }

        try {
            $container = new Application;
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add($container->make(QualityCommand::class));
            $input = new ArrayInput($arguments);
            $output = new BufferedOutput;

            self::assertSame(1, $artisan->run($input, new OutputStyle($input, $output)));
            self::assertStringContainsString($dir.'/'.$invalid, $output->fetch());
            self::assertFileDoesNotExist($report);
        } finally {
            if (is_file($report)) {
                unlink($report);
            }
            $this->cleanupMinimalConfiguredProject($project);
        }
    }

    #[TestWith([['--report-type' => 'json', '--report-file' => 'alias.json', '--research-json' => 'quality.json'], '--report-file', true])]
    #[TestWith([['--report-type' => 'json', '--report-file' => 'quality.json', '--research-json' => 'alias.json'], '--research-json', true])]
    #[TestWith([['--exclude' => ["*\0.php"]], '--exclude'])]
    #[TestWith([['--config' => '<error>config</error>.php'], '<error>config</error>.php'])]
    #[TestWith([['--report-type' => 'json', '--report-file' => '<info>missing</info>/report.json'], '<info>missing</info>/report.json'])]
    #[TestWith([['--config' => ''], '--config'])]
    #[TestWith([['--config' => null], '--config'])]
    #[TestWith([['--report-file' => 'quality.json'], '--report-type'])]
    #[TestWith([['--report-type' => 'json', '--report-file' => ''], '--report-file'])]
    #[TestWith([['--research-json' => ''], '--research-json'])]
    #[TestWith([['--report-type' => 'junit', '--report-file' => 'missing/report.xml'], 'missing/report.xml'])]
    #[TestWith([['--report-type' => 'teamcity', '--report-file' => '.'], '--report-file'])]
    #[TestWith([['--report-type' => 'json', '--report-file' => 'quality.json', '--research-json' => 'missing/research.json'], 'missing/research.json'])]
    #[TestWith([['--report-type' => 'json', '--report-file' => 'quality.json', '--research-json' => './quality.json'], '--research-json'])]
    public function testInvalidOptionsStopBeforeLoadingConfiguration(array $options, string $reason, bool $dangling = false): void
    {
        $project = $this->minimalConfiguredProject('soda-invalid-report');
        $dir = $project['dir'];
        $marker = $dir.'/loaded';
        file_put_contents($project['soda'], '<?php touch(__DIR__."/loaded"); return \Cosmira\Soda\Config\Soda::configure()->with([]);');
        foreach (['--report-file', '--research-json'] as $option) {
            if (! empty($options[$option])) {
                $options[$option] = $dir.'/'.$options[$option];
            }
        }

        try {
            if ($dangling) {
                $target = $dir.'/quality.json';
                self::assertTrue(touch($target));
                self::assertTrue(symlink(realpath($target), $dir.'/alias.json'));
                self::assertTrue(unlink($target));
            }

            $container = new Application();
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add($container->make(QualityCommand::class));
            $input = new ArrayInput(['command' => 'quality', 'path' => [$dir], ...$options]);
            $output = new BufferedOutput();

            self::assertSame(1, $artisan->run($input, new OutputStyle($input, $output)));
            $text = $output->fetch();
            self::assertStringContainsString($reason, $text);
            self::assertStringNotContainsString('[OK]', $text);
            self::assertFileDoesNotExist($marker);
            self::assertFileDoesNotExist($dir.'/quality.json');
        } finally {
            if (is_link($dir.'/alias.json')) {
                unlink($dir.'/alias.json');
            }
            foreach ([$marker, $dir.'/quality.json'] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            $this->cleanupMinimalConfiguredProject($project);
        }
    }

    #[TestWith(['--report-file', 'source'])]
    #[TestWith(['--research-json', 'config'])]
    #[TestWith(['--report-file', 'suffix'])]
    #[TestWith(['--research-json', 'symlink'])]
    #[TestWith(['--report-file', 'hardlink'])]
    #[TestWith(['--report-file', 'excluded'])]
    #[TestWith(['--research-json', 'vendor'])]
    public function testReportsCannotReplaceInputs(string $option, string $kind): void
    {
        $project = $this->minimalConfiguredProject('soda-report-input');
        $dir = $project['dir'];
        $folder = $dir.($kind === 'vendor' ? '/vendor' : '/src');
        mkdir($folder);
        $source = $folder.'/Example.'.($kind === 'suffix' ? 'inc' : 'php');
        $alias = $dir.'/report.json';
        $original = '<?php final class Example {}';
        file_put_contents($source, $original);
        $config = file_get_contents($project['soda']);

        try {
            if ($kind === 'hardlink') {
                self::assertTrue(link($source, $alias));
            } elseif ($kind === 'symlink') {
                self::assertTrue(symlink(realpath($source), $alias));
            }

            $container = new Application();
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add($container->make(QualityCommand::class));
            $input = new ArrayInput([
                'command'       => 'quality',
                'path'          => [in_array($kind, ['excluded', 'vendor'], true) ? $dir : $folder],
                '--exclude'     => $kind === 'excluded' ? ['src'] : [],
                '--suffix'      => '.inc',
                '--report-type' => 'json',
                $option         => match ($kind) {
                    'config'              => $project['soda'],
                    'symlink', 'hardlink' => $alias,
                    default               => $source,
                },
            ]);
            $output = new BufferedOutput();

            self::assertSame(1, $artisan->run($input, new OutputStyle($input, $output)));
            self::assertStringContainsString('Cannot overwrite input', $output->fetch());
            self::assertSame($original, file_get_contents($source));
            self::assertSame($config, file_get_contents($project['soda']));
        } finally {
            if (is_file($alias)) {
                unlink($alias);
            }
            unlink($source);
            rmdir($folder);
            $this->cleanupMinimalConfiguredProject($project);
        }
    }

    #[TestWith(['--report-file'])]
    #[TestWith(['--research-json'])]
    public function testReportsProtectFilesLoadedByChecks(string $option): void
    {
        $project = $this->minimalConfiguredProject('soda-check-input');
        $data = $project['dir'].'/data.inc';
        $other = $project['dir'].'/other.json';
        file_put_contents($data, '<?php return 42;');
        file_put_contents($project['soda'], <<<'PHP'
<?php
return \Cosmira\Soda\Config\Soda::configure()->with([new class extends \Cosmira\Soda\Contracts\Check {
    public function id(): string { return 'custom'; }
    public function checkProject(\Cosmira\Soda\Analysis\ProjectFacts $project): iterable {
        require __DIR__.'/data.inc';
        return [];
    }
}]);
PHP);

        try {
            $container = new Application();
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add($container->make(QualityCommand::class));
            $input = new ArrayInput([
                'command'         => 'quality',
                'path'            => [$project['dir']],
                '--report-type'   => 'json',
                '--report-file'   => $option === '--report-file' ? $data : $other,
                '--research-json' => $option === '--research-json' ? $data : $other,
            ]);
            $output = new BufferedOutput();

            self::assertSame(1, $artisan->run($input, $output));
            self::assertStringContainsString('Cannot overwrite input', $output->fetch());
            self::assertSame('<?php return 42;', file_get_contents($data));
            self::assertFileDoesNotExist($other);
        } finally {
            unlink($data);
            if (is_file($other)) {
                unlink($other);
            }
            $this->cleanupMinimalConfiguredProject($project);
        }
    }

    #[TestWith(['link', 'Example.php'])]
    #[TestWith(['symlink', 'Example.php'])]
    #[TestWith(['link', 'quality.json'])]
    #[TestWith(['symlink', 'missing.json'])]
    #[TestWith(['symlink', 'existing.json'])]
    public function testReportsRemainDistinctFromInputsAndEachOtherAfterAnalysis(string $link, string $target): void
    {
        $project = $this->minimalConfiguredProject('soda-late-link');
        $quality = $project['dir'].'/quality.json';
        $research = $project['dir'].'/research.json';
        $existing = $project['dir'].'/existing.json';
        file_put_contents($existing, 'keep');
        $source = file_get_contents($project['php']);
        file_put_contents($quality, 'previous report');
        file_put_contents($project['soda'], <<<PHP
<?php
return \\Cosmira\\Soda\\Config\\Soda::configure()->with([new class extends \\Cosmira\\Soda\\Contracts\\Check {
    public function id(): string { return 'custom'; }
    public function checkProject(\\Cosmira\\Soda\\Analysis\\ProjectFacts \$project): iterable {
        \$path = __DIR__.'/$target';
        if ('$target' === 'missing.json') {
            touch(\$path);
        }
        if (! {$link}(realpath(\$path), __DIR__.'/research.json')) {
            throw new \\RuntimeException('Cannot create test link');
        }
        if ('$target' === 'missing.json') {
            unlink(\$path);
        }
        return [];
    }
}]);
PHP);

        try {
            $container = new Application();
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add($container->make(QualityCommand::class));
            $input = new ArrayInput([
                'command'         => 'quality',
                'path'            => [$project['dir']],
                '--report-type'   => 'json',
                '--report-file'   => $quality,
                '--research-json' => $research,
            ]);
            $output = new BufferedOutput();
            $exit = $artisan->run($input, $output);

            if ($target === 'missing.json') {
                self::assertTrue(is_link($research));
                self::assertFileDoesNotExist($project['dir'].'/missing.json');
            }
            self::assertSame($source, file_get_contents($project['php']));
            self::assertSame('keep', file_get_contents($existing));
            self::assertSame('previous report', file_get_contents($quality));
            self::assertSame(1, $exit);
            $reason = match ($target) {
                'quality.json'  => 'different files',
                'existing.json' => 'destination changed',
                'missing.json'  => 'Cannot write',
                default         => 'Cannot overwrite input',
            };
            self::assertStringContainsString($reason, $output->fetch());
        } finally {
            if (is_file($research) || is_link($research)) {
                unlink($research);
            }
            unlink($existing);
            unlink($quality);
            if (is_file($project['dir'].'/missing.json')) {
                unlink($project['dir'].'/missing.json');
            }
            $this->cleanupMinimalConfiguredProject($project);
        }
    }

    public function testHardLinkedReportsCannotOverwriteEachOther(): void
    {
        $project = $this->minimalConfiguredProject('soda-linked-reports');
        $quality = $project['dir'].'/quality.json';
        $research = $project['dir'].'/research.json';
        file_put_contents($quality, 'previous report');

        try {
            self::assertTrue(link($quality, $research));
            $container = new Application();
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add($container->make(QualityCommand::class));
            $input = new ArrayInput([
                'command'         => 'quality',
                'path'            => [$project['dir']],
                '--report-type'   => 'json',
                '--report-file'   => $quality,
                '--research-json' => $research,
            ]);
            $output = new BufferedOutput();

            self::assertSame(1, $artisan->run($input, new OutputStyle($input, $output)));
            self::assertStringContainsString('different files', $output->fetch());
            self::assertSame('previous report', file_get_contents($quality));
        } finally {
            unlink($quality);
            if (is_file($research)) {
                unlink($research);
            }
            $this->cleanupMinimalConfiguredProject($project);
        }
    }

    #[TestWith(['xml'])]
    #[TestWith([null])]
    public function testUnknownReportTypeFailsBeforeAnalysis(?string $type): void
    {
        $container = new Application();
        $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
        $artisan->setAutoExit(false);
        $artisan->add($container->make(QualityCommand::class));

        $input = new ArrayInput([
            'command'       => 'quality',
            'path'          => [__DIR__.'/../quality-fixture'],
            '--report-type' => $type,
        ]);
        $output = new BufferedOutput();

        $exitCode = $artisan->run($input, new OutputStyle($input, $output));
        $text = $output->fetch();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('json, junit, teamcity', $text);
    }

    public function testTextReportIncludesAssignmentInConditionLineAndMessage(): void
    {
        $project = $this->assignmentInConditionProject('soda-quality-text-violation');

        try {
            $container = new Application();
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add($container->make(QualityCommand::class));

            $input = new ArrayInput([
                'command'  => 'quality',
                'path'     => [$project['dir']],
                '--config' => $project['soda'],
            ]);
            $output = new BufferedOutput();

            $exitCode = $artisan->run($input, new OutputStyle($input, $output));
            $text = $output->fetch();

            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString('Example.php', $text);
            $this->assertStringContainsString('Line 7', $text);
            $this->assertStringContainsString('Assignment inside condition', $text);
        } finally {
            $this->cleanupAssignmentInConditionProject($project);
        }
    }

    public function testReportJsonIncludesNamespaceNameLengthViolation(): void
    {
        $project = $this->namespaceNameLengthProject('soda-quality-namespace-name');
        $reportPath = $project['dir'].'/quality.json';

        try {
            $container = new Application();
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add($container->make(QualityCommand::class));

            $input = new ArrayInput([
                'command'       => 'quality',
                'path'          => [$project['dir']],
                '--config'      => $project['soda'],
                '--report-type' => 'json',
                '--report-file' => $reportPath,
            ]);
            $output = new BufferedOutput();

            $exitCode = $artisan->run($input, new OutputStyle($input, $output));

            $this->assertSame(1, $exitCode);
            $json = file_get_contents($reportPath);
            $this->assertNotFalse($json);
            $data = json_decode($json, true);
            $this->assertIsArray($data);
            $this->assertFalse($data['passed']);
            $this->assertCount(1, $data['violations']);

            $violation = $data['violations'][0];
            $this->assertSame('namespace_name_length', $violation['rule']);
            $this->assertSame(realpath($project['php']), $violation['file']);
            $this->assertSame(3, $violation['line']);
            $this->assertSame(1, $violation['value']);
            $this->assertSame(3, $violation['threshold']);
            $this->assertSame('Name "X" has length 1.', $violation['message']);
            $this->assertSame(
                'Use a short domain term for the capability and remove organizational words that add no distinction.',
                $violation['recommendation'],
            );
        } finally {
            if (is_file($reportPath)) {
                unlink($reportPath);
            }

            $this->cleanupMinimalConfiguredProject($project);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testConfiguredPathsAndRulesComeFromOneConfigExecution(bool $explicit): void
    {
        $project = $this->minimalConfiguredProject('soda-config-once');
        $counter = $project['dir'].'/loads';
        $cwd = getcwd();
        $config = file_get_contents($project['soda']);
        file_put_contents($project['soda'], str_replace(
            'return Soda::configure()',
            "file_put_contents(__DIR__.'/loads', 'loaded\\n', FILE_APPEND);\nreturn Soda::configure()",
            $config,
        ));

        try {
            chdir($project['dir']);
            $container = new Application;
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add($container->make(QualityCommand::class));
            $arguments = ['command' => 'quality'];
            if ($explicit) {
                $arguments['--config'] = $project['soda'];
            }
            $input = new ArrayInput($arguments);
            $output = new BufferedOutput;

            $this->assertSame(0, $artisan->run($input, new OutputStyle($input, $output)));
            $this->assertSame('loaded\\n', file_get_contents($counter));
        } finally {
            chdir($cwd);
            if (is_file($counter)) {
                unlink($counter);
            }
            $this->cleanupMinimalConfiguredProject($project);
        }
    }

    public function testSharedTraitsCountAtTheirDeclarationInBothEntryPoints(): void
    {
        $project = $this->minimalConfiguredProject('soda-shared-traits');
        file_put_contents($project['php'], <<<'PHP'
<?php
namespace App;
trait Shared { function read() {} function write() {} }
trait Local { use Shared; function find() {} }
class Record { use Local; function save() {} }
PHP);
        file_put_contents($project['soda'], <<<'PHP'
<?php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Structure\{MaxEffectiveClassLength, MaxEffectiveMethodsPerClass, MaxPublicMethods};

return Soda::configure()
    ->withSharedTraits([App\Shared::class])
    ->with([new MaxEffectiveClassLength(2), new MaxEffectiveMethodsPerClass(2), new MaxPublicMethods(2)]);
PHP);

        try {
            $result = Analyzer::file($project['php'])->config($project['soda'])->analyze();
            self::assertTrue($result->isPassing());

            $container = new Application;
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add($container->make(QualityCommand::class));
            $input = new ArrayInput(['command' => 'quality', 'path' => [$project['dir']], '--config' => $project['soda']]);
            $output = new BufferedOutput;
            $exit = $artisan->run($input, new OutputStyle($input, $output));
            self::assertSame(0, $exit, $output->fetch());
        } finally {
            $this->cleanupMinimalConfiguredProject($project);
        }
    }

    public function testUsesInjectedQualityAnalyser(): void
    {
        $result = new QualityResult(collect([]));

        $stub = new class($result) extends Runner
        {
            public function __construct(private QualityResult $out) {}

            #[\Override]
            public function check(array $files, array $checks): QualityResult
            {
                return $this->out;
            }
        };

        $container = new Application();
        $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
        $artisan->setAutoExit(false);
        $container->instance(Runner::class, $stub);
        $artisan->add($container->make(QualityCommand::class));

        $input = new ArrayInput([
            'command' => 'quality',
            'path'    => [__DIR__.'/../quality-fixture'],
        ]);
        $output = new BufferedOutput();

        $exitCode = $artisan->run($input, new OutputStyle($input, $output));

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('[OK]', $output->fetch());
    }

    public function testExcludesVendorAndExpandsRelativeExclusions(): void
    {
        $dir = sys_get_temp_dir().'/soda-quality-exclusions-'.uniqid();
        mkdir($dir.'/vendor/package', 0700, true);
        mkdir($dir.'/generated', 0700, true);
        file_put_contents($dir.'/Project.php', "<?php\n");
        file_put_contents($dir.'/vendor/package/Dependency.php', "<?php\n");
        file_put_contents($dir.'/generated/Generated.php', "<?php\n");

        $result = new QualityResult(collect([]));
        $stub = new class($result) extends Runner
        {
            /** @var list<non-empty-string> */
            public array $files = [];

            public function __construct(private readonly QualityResult $out) {}

            #[\Override]
            public function check(array $files, array $checks): QualityResult
            {
                $this->files = $files;

                return $this->out;
            }
        };

        try {
            $container = new Application();
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $container->instance(Runner::class, $stub);
            $artisan->add($container->make(QualityCommand::class));
            $input = new ArrayInput([
                'command'   => 'quality',
                'path'      => [$dir],
                '--exclude' => ['generated'],
            ]);

            $artisan->run($input, new OutputStyle($input, new BufferedOutput()));

            $this->assertSame([realpath($dir.'/Project.php')], $stub->files);
        } finally {
            unlink($dir.'/Project.php');
            unlink($dir.'/vendor/package/Dependency.php');
            unlink($dir.'/generated/Generated.php');
            rmdir($dir.'/vendor/package');
            rmdir($dir.'/vendor');
            rmdir($dir.'/generated');
            rmdir($dir);
        }
    }

    #[TestWith([false, false])]
    #[TestWith([true, false])]
    #[TestWith([true, true])]
    #[TestWith([true, true, true])]
    #[TestWith([true, true, false, true])]
    #[TestWith([true, true, false, false, true])]
    #[TestWith([true, true, false, true, true])]
    public function testConfigAndCliExclusionsAreCombined(
        bool $requestedPaths,
        bool $explicitConfig,
        bool $cliPattern = false,
        bool $absolute = false,
        bool $literalBackslash = false,
    ): void {
        if ($literalBackslash && DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('Windows filenames cannot contain a literal backslash.');
        }

        $project = $this->minimalConfiguredProject('soda-config-exclusions');
        $cwd = getcwd();
        foreach (['generated', 'cache', 'cli-excluded', 'generated-code'] as $directory) {
            mkdir($project['dir'].'/'.$directory);
            file_put_contents($project['dir'].'/'.$directory.'/Example.php', "<?php\n");
        }
        $fixtures = ['notes.txt', 'generated-code/SkipMe.php', 'generated-code/Explicit.php', 'View.blade.php', 'generated-code/View.blade.php', 'generated-code/View.blade.php.php', 'OnlyRoot.php', 'generated-code/OnlyRoot.php'];
        if ($literalBackslash) {
            $fixtures[] = 'generated-code\\Literal.php';
            $fixtures[] = 'generated-code/Literal.php';
        }
        foreach ($fixtures as $file) {
            file_put_contents($project['dir'].'/'.$file, "<?php\n");
        }
        $pattern = $cliPattern ? '' : ", '*.blade.php', 'generated-code/Skip*.php'";
        $config = file_get_contents($project['soda']);
        file_put_contents($project['soda'], str_replace(
            '->with([])',
            "->exclude(['generated', __DIR__.'/cache', 'OnlyRoot.php'{$pattern}])->with([])",
            $config,
        ));
        $stub = new class extends Runner
        {
            /** @var list<non-empty-string> */
            public array $files = [];

            #[\Override]
            public function check(array $files, array $checks): QualityResult
            {
                $this->files = $files;

                return new QualityResult(collect([]));
            }
        };

        try {
            chdir($project['dir']);
            $container = new Application;
            $container->instance(Runner::class, $stub);
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add($container->make(QualityCommand::class));
            $arguments = ['command' => 'quality', '--exclude' => ['cli-excluded', 'generated-code\\Explicit.php']];
            if ($literalBackslash) {
                $arguments['--exclude'][] = ($absolute ? $project['dir'].'/' : '').'generated-code\\Literal.php';
            }
            if ($cliPattern) {
                $arguments['--exclude'][] = '*.blade.php';
                $arguments['--exclude'][] = 'generated-code/Skip*.php';
                $arguments['--suffix'] = '';
            }
            if ($absolute) {
                $arguments['--suffix'] = '.txt';
                $arguments['--exclude'][] = '';
                $arguments['--exclude'][] = null;
            }
            if ($requestedPaths) {
                $arguments['path'] = [$absolute ? $project['dir'] : '.'];
            }
            if ($explicitConfig) {
                $arguments['--config'] = $project['soda'];
            }
            $input = new ArrayInput($arguments);

            $this->assertSame(0, $artisan->run($input, new OutputStyle($input, new BufferedOutput)));
            $this->assertEqualsCanonicalizing([
                realpath($project['php']),
                realpath($project['soda']),
                ...($absolute ? [realpath($project['dir'].'/notes.txt')] : []),
                ...($literalBackslash ? [realpath($project['dir'].'/generated-code/Literal.php')] : []),
                realpath($project['dir'].'/generated-code/Example.php'),
                realpath($project['dir'].'/generated-code/OnlyRoot.php'),
                realpath($project['dir'].'/generated-code/View.blade.php.php'),
            ], $stub->files);
        } finally {
            chdir($cwd);
            foreach ($fixtures as $file) {
                unlink($project['dir'].'/'.$file);
            }
            foreach (['generated', 'cache', 'cli-excluded', 'generated-code'] as $directory) {
                unlink($project['dir'].'/'.$directory.'/Example.php');
                rmdir($project['dir'].'/'.$directory);
            }
            $this->cleanupMinimalConfiguredProject($project);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testQualityRunsOnMinimalTempProject(bool $pattern): void
    {
        $dir = sys_get_temp_dir().'/soda-quality-e2e-'.uniqid();
        mkdir($dir, 0700, true);
        $php = $dir.'/T.php';
        file_put_contents($php, "<?php\n\nfinal class T {}\n");
        $soda = $dir.'/soda.php';
        file_put_contents($soda, <<<'PHP'
<?php

declare(strict_types=1);

use Cosmira\Soda\Config\Soda;

return Soda::configure()
    ->withPaths([__DIR__])
    ->with([]);
PHP);

        try {
            $container = new Application();
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add($container->make(QualityCommand::class));

            $input = new ArrayInput([
                'command'  => 'quality',
                'path'     => [$pattern ? substr($dir, 0, -1).'?' : $dir],
                '--config' => $soda,
            ]);
            $output = new BufferedOutput();

            $exitCode = $artisan->run($input, new OutputStyle($input, $output));

            $this->assertSame(0, $exitCode);
            $this->assertStringContainsString('Soda Quality', $output->fetch());
        } finally {
            unlink($php);
            unlink($soda);
            rmdir($dir);
        }
    }

    public function testInvalidComposerMetadataFailsWithoutWritingAPartialReport(): void
    {
        $project = $this->minimalConfiguredProject('soda-invalid-composer');
        $manifest = $project['dir'].'/composer.json';
        $report = $project['dir'].'/quality.json';

        try {
            file_put_contents($manifest, '{"autoload":{"psr-4":false}}');
            file_put_contents($project['php'], '<?php class Job implements Local\Scope { function apply($item) {} }');
            file_put_contents($project['soda'], '<?php return \Cosmira\Soda\Config\Soda::configure()->with([new \Cosmira\Soda\Rules\Usage\NoUnusedParameters]);');

            $container = new Application();
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add($container->make(QualityCommand::class));
            $input = new ArrayInput([
                'command'       => 'quality',
                'path'          => [$project['dir']],
                '--report-type' => 'json',
                '--report-file' => $report,
            ]);
            $output = new BufferedOutput();

            self::assertSame(1, $artisan->run($input, new OutputStyle($input, $output)));
            self::assertStringContainsString('composer.json: autoload.psr-4', $output->fetch());
            self::assertFileDoesNotExist($report);
        } finally {
            if (is_file($report)) {
                unlink($report);
            }
            unlink($manifest);
            $this->cleanupMinimalConfiguredProject($project);
        }
    }

    public function testQualityReportsMultipleImplicitConfigsWithoutThrowing(): void
    {
        $left = $this->minimalConfiguredProject('soda-quality-left');
        $right = $this->minimalConfiguredProject('soda-quality-right');

        try {
            $container = new Application();
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add($container->make(QualityCommand::class));

            $input = new ArrayInput([
                'command' => 'quality',
                'path'    => [$left['dir'], $right['dir']],
            ]);
            $output = new BufferedOutput();

            $exitCode = $artisan->run($input, new OutputStyle($input, $output));
            $text = $output->fetch();

            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString('Multiple soda.php configs found', $text);
            $this->assertStringContainsString('--config', $text);
        } finally {
            $this->cleanupMinimalConfiguredProject($left);
            $this->cleanupMinimalConfiguredProject($right);
        }
    }

    public function testQualityDoesNotCrashOnRegularAssignments(): void
    {
        $dir = sys_get_temp_dir().'/soda-quality-assignments-'.uniqid();
        mkdir($dir, 0700, true);
        $php = $dir.'/Example.php';
        file_put_contents($php, <<<'PHP'
<?php

final class Example
{
    public function render(object $user, string $line): void
    {
        $line = trim($line);

        if ($user->isActive()) {
            $user->notify();
        }
    }
}
PHP);
        $soda = $dir.'/soda.php';
        file_put_contents($soda, <<<'PHP'
<?php

declare(strict_types=1);

use Cosmira\Soda\Config\Soda;

return Soda::configure()
    ->withPaths([__DIR__])
    ->with([]);
PHP);

        try {
            $container = new Application();
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add($container->make(QualityCommand::class));

            $input = new ArrayInput([
                'command'  => 'quality',
                'path'     => [$dir],
                '--config' => $soda,
            ]);
            $output = new BufferedOutput();

            $exitCode = $artisan->run($input, new OutputStyle($input, $output));

            $this->assertContains($exitCode, [0, 1]);
            $this->assertStringContainsString('Soda Quality', $output->fetch());
        } finally {
            unlink($php);
            unlink($soda);
            rmdir($dir);
        }
    }

    public function testQualityReportsLayerMixingForDominantDirectory(): void
    {
        $dir = sys_get_temp_dir().'/soda-quality-layer-mixing-'.uniqid();
        mkdir($dir.'/app/Feature', 0700, true);
        $soda = $dir.'/soda.php';
        file_put_contents($soda, <<<'PHP'
<?php

declare(strict_types=1);

use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Structure\MaxLayerDominancePercentage;

return Soda::configure()
    ->withPaths(['app/Feature'])
    ->with([new MaxLayerDominancePercentage(50, 4)]);
PHP);

        foreach (range(1, 5) as $index) {
            file_put_contents($dir.'/app/Feature/User'.$index.'.php', "<?php\n\nnamespace App\\Services;\n\nclass User{$index}Service extends UserService {}\n");
        }

        foreach (range(1, 2) as $index) {
            file_put_contents($dir.'/app/Feature/Controller'.$index.'.php', "<?php\n\nnamespace App\\Services;\n\nclass Page{$index}Controller extends Controller {}\n");
        }

        file_put_contents($dir.'/app/Feature/Plain.php', "<?php\n\nnamespace App\\Services;\n\nclass Plain {}\n");

        try {
            $container = new Application();
            $artisan = new ConsoleApplication($container, new Dispatcher($container), '8.0');
            $artisan->setAutoExit(false);
            $artisan->add($container->make(QualityCommand::class));

            $input = new ArrayInput([
                'command'  => 'quality',
                'path'     => [$dir.'/app'],
                '--config' => $soda,
            ]);
            $output = new BufferedOutput();

            $exitCode = $artisan->run($input, new OutputStyle($input, $output));
            $text = $output->fetch();

            $this->assertSame(1, $exitCode);
            $this->assertStringContainsString('Directory naming convention:', $text);
            $this->assertStringContainsString('Service suffix appears in 62.5%', $text);
        } finally {
            foreach (glob($dir.'/app/Feature/*.php') ?: [] as $file) {
                unlink($file);
            }

            unlink($soda);
            rmdir($dir.'/app/Feature');
            rmdir($dir.'/app');
            rmdir($dir);
        }
    }

    /**
     * @return array{dir: string, php: string, soda: string}
     */
    private function minimalConfiguredProject(string $prefix): array
    {
        $dir = sys_get_temp_dir().'/'.$prefix.'-'.uniqid();
        mkdir($dir, 0700, true);
        $php = $dir.'/Example.php';
        file_put_contents($php, "<?php\n\nfinal class Example {}\n");
        $soda = $dir.'/soda.php';
        file_put_contents($soda, <<<'PHP'
<?php

declare(strict_types=1);

use Cosmira\Soda\Config\Soda;

return Soda::configure()
    ->withPaths([__DIR__])
    ->with([]);
PHP);

        return [
            'dir'  => $dir,
            'php'  => $php,
            'soda' => $soda,
        ];
    }

    /**
     * @param array{dir: string, php: string, soda: string} $project
     */
    private function cleanupMinimalConfiguredProject(array $project): void
    {
        foreach (['php', 'soda'] as $key) {
            if (is_file($project[$key])) {
                unlink($project[$key]);
            }
        }

        if (is_dir($project['dir'])) {
            rmdir($project['dir']);
        }
    }

    /**
     * @return array{dir: string, php: string, soda: string}
     */
    private function namespaceNameLengthProject(string $prefix): array
    {
        $dir = sys_get_temp_dir().'/'.$prefix.'-'.uniqid();
        mkdir($dir, 0700, true);
        $php = $dir.'/Example.php';
        file_put_contents($php, <<<'PHP'
<?php

namespace App\X\Domain;

final class Example {}
PHP);
        $soda = $dir.'/soda.php';
        file_put_contents($soda, <<<'PHP'
<?php

declare(strict_types=1);

use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Naming\NamespaceNameLength;

return Soda::configure()
    ->withPaths([__DIR__])
    ->with([new NamespaceNameLength(min: 3, max: 32)]);
PHP);

        return [
            'dir'  => $dir,
            'php'  => $php,
            'soda' => $soda,
        ];
    }

    /**
     * @return array{dir: string, php: string, soda: string}
     */
    private function assignmentInConditionProject(string $prefix): array
    {
        $dir = sys_get_temp_dir().'/'.$prefix.'-'.uniqid();
        mkdir($dir, 0700, true);

        $php = $dir.'/Example.php';
        file_put_contents($php, <<<'PHP'
<?php

final class Example
{
    public function run(): void
    {
        if ($value = nextValue()) {
            echo $value;
        }
    }
}
PHP);

        $soda = $dir.'/soda.php';
        file_put_contents($soda, <<<'PHP'
<?php

declare(strict_types=1);

use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Complexity\NoAssignmentInCondition;

return Soda::configure()
    ->withPaths([__DIR__])
    ->with([new NoAssignmentInCondition()]);
PHP);

        return [
            'dir'  => $dir,
            'php'  => $php,
            'soda' => $soda,
        ];
    }

    /**
     * @param array{dir: string, php: string, soda: string} $project
     */
    private function cleanupAssignmentInConditionProject(array $project): void
    {
        foreach (['php', 'soda'] as $key) {
            if (is_file($project[$key])) {
                unlink($project[$key]);
            }
        }

        if (is_dir($project['dir'])) {
            rmdir($project['dir']);
        }
    }
}
