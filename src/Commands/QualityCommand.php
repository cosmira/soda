<?php

declare(strict_types=1);

namespace Cosmira\Soda\Commands;

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\ConfigLoader;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Reporting\QualityJsonReportFormatter;
use Cosmira\Soda\Reporting\QualityJunitReportFormatter;
use Cosmira\Soda\Reporting\QualityResult;
use Cosmira\Soda\Reporting\QualityTeamCityReportFormatter;
use Cosmira\Soda\Reporting\ReportFormatter;
use Cosmira\Soda\Reporting\ResearchJsonReportFormatter;
use Cosmira\Soda\Reporting\RuleMetadata;
use Cosmira\Soda\Support\ConfigException;
use Cosmira\Soda\Support\FnmatchPathExclusion;

use function explode;
use function file_put_contents;
use function getcwd;

use Illuminate\Console\Command;

use function implode;
use function in_array;
use function is_string;
use function json_encode;
use function preg_match;
use function rtrim;

use SebastianBergmann\FileIterator\Facade;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class QualityCommand extends Command
{
    /**
     * Report formats accepted by the --report-type option.
     */
    private const REPORT_TYPES = ['json', 'junit', 'teamcity'];

    /**
     * Compose the command with the runner executing the configured checks.
     *
     * @param Runner $runner Runs the configured checks and assembles the quality report.
     */
    public function __construct(
        private readonly Runner $runner,
    ) {
        parent::__construct();
    }

    /**
     * Console signature accepted by the quality command.
     */
    protected $signature = 'quality
        {path?* : Directory or directories to analyze}
        {--suffix= : Include files with names ending in suffix (default: .php)}
        {--exclude=* : Exclude files with path in their path}
        {--config= : Path to soda.php}
        {--report-type= : Report format: json, junit or teamcity}
        {--report-file= : Write the report to this file instead of stdout}
        {--research-json= : Write nongating research evidence to a separate JSON file}
    ';

    /**
     * Summary shown by `soda list`.
     */
    protected $description = 'Analyze code quality and check against configured thresholds';

    /**
     * Execute the console command and return its exit status.
     */
    public function handle(): int
    {
        /** @var list<non-empty-string> $directories */
        $directories = $this->argument('path');

        $root = getcwd();
        if ($root === false) {
            $this->error('Cannot determine current directory');

            return self::FAILURE;
        }

        try {
            [$file, $research] = $this->reportPaths();
            [$result, $sources] = $this->analyze($directories, $root, [$file, $research]);
            $metadata = new RuleMetadata(RuleCatalog::definitions());
            $report = $this->writeReports($result, $metadata, $file, $research, $sources);
        } catch (ConfigException $configException) {
            $this->error(OutputFormatter::escape($configException->getMessage()));

            return self::FAILURE;
        }

        (new ReportFormatter($metadata))->write($this->output, $result, $root);
        if ($report !== null) {
            foreach (explode("\n", rtrim($report, "\n")) as $line) {
                $this->output->writeln(OutputFormatter::escape($line));
            }
        }

        return $result->isPassing() ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Both destinations must remain writable and distinct through analysis.
     *
     * @throws ConfigException
     *
     * @return array{?string, ?string}
     */
    private function reportPaths(): array
    {
        $file = $this->reportPath('report-file');
        $research = $this->reportPath('research-json');
        $type = $this->option('report-type');
        $omitted = $type === null && ! $this->input->hasParameterOption('--report-type');
        throw_if(! $omitted && ! in_array($type, self::REPORT_TYPES, true), ConfigException::class, 'The report type must be one of: json, junit, teamcity.');
        throw_if($file !== null && $omitted, ConfigException::class, '--report-file requires --report-type.');
        if ($file !== null && $research !== null) {
            $sameFile = $file === $research || (is_file($file) && is_file($research) && stat($file) === stat($research));
            throw_if($sameFile, ConfigException::class, '--report-file and --research-json must use different files.');
        }

        return [$file, $research];
    }

    /**
     * Load configuration, expand the requested inputs and run every configured check.
     *
     * @param list<non-empty-string> $requested
     * @param non-empty-string       $root
     * @param list<string|null>      $reports
     *
     * @throws ConfigException
     *
     * @return array{QualityResult, list<string>}
     */
    private function analyze(array $requested, string $root, array $reports): array
    {
        $configPath = $this->pathOption('config');
        $paths = $this->cliExclusions();
        $config = $requested === [] ? (new ConfigLoader)->resolve([$root], $configPath) : null;
        $directories = $config?->paths() ?? $requested;

        throw_if($directories === [], ConfigException::class, 'No directory specified. Add withPaths([...]) to soda.php or pass a path.');

        $suffix = $this->option('suffix');
        $suffixes = is_string($suffix) && $suffix !== '' ? ['.php', $suffix] : ['.php'];
        $sources = $this->sourceFiles($directories, $suffixes);
        $files = $this->withoutExcludedFiles($sources, $directories, $paths, $suffixes);
        $config ??= (new ConfigLoader)->resolve($files, $configPath);
        $this->protectInputs($reports, $sources);
        if ($config->excludedPaths() !== []) {
            $files = $this->withoutExcludedFiles($files, $directories, $config->excludedPaths(), $suffixes);
        }

        throw_if($files === [], ConfigException::class, 'No files found to scan');

        $runner = $this->runner->withClassBodyPaths($config->classBodyPaths());

        return [$runner->check($files, $config->checks()), $sources];
    }

    /**
     * Discovery and report paths are canonical. Hard links can still share an inode.
     *
     * @param list<string|null> $reports
     * @param list<string>      $files
     *
     * @throws ConfigException
     */
    private function protectInputs(array $reports, array $files): void
    {
        foreach ($reports as $report) {
            if ($report === null || ! is_file($report)) {
                continue;
            }

            $inputs = [...$files, ...get_included_files()];
            throw_if(in_array($report, $inputs, true), ConfigException::class, 'Cannot overwrite input: '.$report);
            $target = stat($report);
            $links = $target === false ? throw new ConfigException('Cannot inspect report: '.$report) : $target['nlink'];

            if ($links <= 1 && ! is_link($report)) {
                continue;
            }

            foreach ($inputs as $input) {
                throw_if(is_file($input) && stat($input) === $target, ConfigException::class, 'Cannot overwrite input: '.$input);
            }
        }
    }

    /**
     * Reject unusable masks before loading project configuration.
     *
     * @throws ConfigException
     *
     * @return list<non-empty-string>
     */
    private function cliExclusions(): array
    {
        /** @var list<string|null> $exclusions */
        $exclusions = $this->option('exclude');
        $paths = ['vendor'];
        foreach ($exclusions as $path) {
            if (! is_string($path) || $path === '') {
                continue;
            }

            throw_unless(FnmatchPathExclusion::isValidOperand($path), ConfigException::class, 'Invalid --exclude path or pattern.');
            $paths[] = $path;
        }

        return $paths;
    }

    /**
     * Excluded sources still need protection from report writes.
     *
     * @param list<non-empty-string> $directories
     * @param list<non-empty-string> $suffixes
     *
     * @throws ConfigException
     *
     * @return list<non-empty-string>
     */
    private function sourceFiles(array $directories, array $suffixes): array
    {
        $finder = new Facade;
        $files = [];
        foreach (array_unique($directories) as $directory) {
            $matches = $finder->getFilesAsArray($directory, $suffixes);
            throw_if($matches === [] && (! is_dir($directory) || ! is_readable($directory)), ConfigException::class, 'Cannot scan source directory: '.$directory);
            array_push($files, ...$matches);
        }

        $files = array_unique($files);
        sort($files);

        return $files;
    }

    /**
     * Relative exclusions apply to each analysis root, including the automatic
     * vendor boundary. Absolute exclusions remain independent of those roots.
     *
     * @param list<non-empty-string> $directories
     * @param list<non-empty-string> $requested
     *
     * @return list<non-empty-string>
     */
    private function exclusionPaths(array $directories, array $requested): array
    {
        $paths = [];

        foreach ($requested as $exclude) {
            $normalized = strtr($exclude, '\\', '/');
            if (str_starts_with($normalized, '/') || preg_match('~^[A-Za-z]:/~', $normalized) === 1) {
                $paths[] = $this->literalExclusion($exclude, $normalized);

                continue;
            }

            foreach ($directories as $directory) {
                $root = rtrim($directory, '/'.DIRECTORY_SEPARATOR).'/';
                $paths[] = $this->literalExclusion($root.$exclude, $root.$normalized);
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * An existing file can contain a literal backslash on Unix.
     *
     * @param non-empty-string $literal
     * @param non-empty-string $normalized
     *
     * @return non-empty-string
     */
    private function literalExclusion(string $literal, string $normalized): string
    {
        return $literal !== $normalized && is_file($literal) ? $literal : $normalized;
    }

    /**
     * Filter the same source snapshot before and after implicit config discovery.
     *
     * @param list<non-empty-string> $files
     * @param list<non-empty-string> $directories
     * @param list<non-empty-string> $requested
     * @param list<non-empty-string> $suffixes
     *
     * @throws ConfigException
     *
     * @return list<non-empty-string>
     */
    private function withoutExcludedFiles(array $files, array $directories, array $requested, array $suffixes): array
    {
        $exclude = $this->exclusionPaths($directories, $requested);
        foreach ($exclude as $path) {
            throw_unless(FnmatchPathExclusion::isValidOperand($path), ConfigException::class, 'Invalid --exclude path or pattern.');
        }

        $directoryMasks = array_values(array_filter($exclude, static fn (string $path): bool => ! str_contains($path, '\\') || ! is_file($path)));
        $excludedFiles = [
            ...(new Facade)->getFilesAsArray($directoryMasks, $suffixes),
            ...array_filter(array_map(realpath(...), $exclude), is_string(...)),
        ];

        $basenames = array_filter($requested, static fn (string $path): bool => strpbrk($path, '/\\') === false);
        $patterns = array_filter([...$directoryMasks, ...$basenames], static fn (string $path): bool => strpbrk($path, '*?[') !== false);
        $exclusion = new FnmatchPathExclusion(array_values($patterns), []);
        $excluded = array_fill_keys($excludedFiles, true);

        return array_values(array_filter(
            $files,
            static fn (string $file): bool => ! array_key_exists($file, $excluded) && ! $exclusion->isExcludedPath($file),
        ));
    }

    /**
     * A missing option uses the default. An explicit option needs a path.
     *
     * @throws ConfigException
     */
    private function pathOption(string $option): ?string
    {
        $value = $this->option($option);
        if ($value === null && ! $this->input->hasParameterOption('--'.$option)) {
            return null;
        }

        return is_string($value) && $value !== '' ? $value : throw new ConfigException('--'.$option.' requires a file path.');
    }

    /**
     * Resolve the parent before analysis so equivalent paths cannot overwrite one another.
     *
     * @throws ConfigException
     */
    private function reportPath(string $option): ?string
    {
        $path = $this->pathOption($option);
        if ($path === null) {
            return null;
        }

        $parent = realpath(dirname($path));
        $existing = realpath($path);
        $writable = $existing === false
            ? ! is_link($path) && is_writable(dirname($path))
            : is_file($path) && is_writable($path);

        return match (true) {
            $parent === false, ! is_dir($parent), ! $writable, str_ends_with($path, DIRECTORY_SEPARATOR) => throw new ConfigException('Cannot write --'.$option.' to '.$path),
            $existing !== false                                                                          => $existing,
            default                                                                                      => $parent.DIRECTORY_SEPARATOR.basename($path),
        };
    }

    /**
     * Return only the report destined for stdout after all requested files are written.
     *
     * @param list<string> $sources All discovered inputs, including excluded files.
     *
     * @throws ConfigException
     */
    private function writeReports(QualityResult $result, RuleMetadata $metadata, ?string $file, ?string $research, array $sources): ?string
    {
        $report = match ($this->option('report-type')) {
            'json'     => $this->json((new QualityJsonReportFormatter($metadata))->format($result))."\n",
            'junit'    => (new QualityJunitReportFormatter($metadata))->format($result),
            'teamcity' => implode("\n", (new QualityTeamCityReportFormatter($metadata))->format($result))."\n",
            default    => null,
        };

        $outputs = [];
        if ($file !== null && $report !== null) {
            $outputs[$file] = $report;
            $report = null;
        }

        if ($research !== null) {
            $outputs[$research] = $this->json((new ResearchJsonReportFormatter)->format($result));
        }

        // Checks and formatters can load files or change links after discovery.
        if ($outputs !== []) {
            clearstatcache(true);
            $this->protectInputs(array_keys($outputs), $sources);
            throw_if($this->reportPaths() !== [$file, $research], ConfigException::class, 'Cannot write reports: destination changed during analysis.');
        }

        foreach ($outputs as $path => $content) {
            throw_if(file_put_contents($path, $content) !== strlen($content), ConfigException::class, 'Failed to write report to '.$path);
        }

        return $report;
    }

    /**
     * Both JSON formats must reject unencodable findings before writing a file.
     *
     * @param array<string, mixed> $data
     *
     * @throws ConfigException
     */
    private function json(array $data): string
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        return $json === false ? throw new ConfigException('Cannot encode report: '.json_last_error_msg()) : $json;
    }
}
