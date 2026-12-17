<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Dependencies;

use Cosmira\Soda\Support\ConfigException;
use JsonException;
use stdClass;

/**
 * Reads Composer's JSON package metadata without loading its executable autoloader.
 */
final class ComposerTypeSources
{
    /**
     * The first PSR-4 miss indexes PHP entries once for all remaining lookups.
     *
     * @var array<string, list<string>>
     */
    private ?array $archiveIndex = null;

    /**
     * Discover package and installed PSR-4 sources enclosing the analyzed files.
     *
     * @param list<string> $files
     *
     * @throws ConfigException
     */
    public static function discover(array $files): self
    {
        $metadata = [];
        foreach (array_unique(array_map(dirname(...), $files)) as $directory) {
            $resolved = realpath($directory);
            if ($resolved !== false) {
                $metadata += self::metadataFor($resolved);
            }
        }

        $prefixes = [];
        $packages = [];
        foreach ($metadata as $path => $manifest) {
            $directory = dirname($path);
            if ($manifest !== null) {
                foreach (['autoload', 'autoload-dev'] as $section) {
                    $autoload = self::section($manifest, $section, $path.': ');
                    self::addPrefixes($prefixes, $directory, $autoload, $path.': '.$section);
                }

                continue;
            }

            foreach (self::installedPackages($path) as $source => $package) {
                $root = $directory.'/'.$package['install-path'];
                $packages[$root] = true;
                self::addPrefixes($prefixes, $root, $package['autoload'], $source.'.autoload');
            }
        }

        uksort($prefixes, static fn (string $left, string $right): int => strlen($right) <=> strlen($left));

        return new self($prefixes, array_keys($packages));
    }

    /**
     * Enclosing bundles may replace the closest package. Defer installed.json until
     * all analyzed directories have been matched to unique installation paths.
     *
     * @throws ConfigException
     *
     * @return array<string, array<array-key, mixed>|null>
     */
    private static function metadataFor(string $start): array
    {
        $paths = [];
        $owner = null;
        for ($directory = $start; dirname($directory) !== $directory; $directory = dirname($directory)) {
            $project = $directory.'/composer.json';
            $package = [];
            if (is_file($project)) {
                $package = self::metadata($project);
                $replaces = self::section($package, 'replace', $project.': ');

                if ($owner === null || array_key_exists($owner, $replaces)) {
                    $paths[$project] = $package;
                }

                $name = array_key_exists('name', $package) ? $package['name'] : '';
                if (! is_string($name)) {
                    throw self::invalid($project.': name must be a string.');
                }

                $owner ??= $name;
            }

            $config = self::section($package, 'config', $project.': ');
            $installed = self::vendorDirectory($directory, $config).'/composer/installed.json';
            if (is_file($installed)) {
                $paths[$installed] = null;

                break;
            }
        }

        return $paths;
    }

    /**
     * Only an omitted section means there are no declarations.
     *
     * @param array<array-key, mixed> $metadata
     *
     * @throws ConfigException
     *
     * @return array<array-key, mixed>
     */
    private static function section(array $metadata, string $key, string $source): array
    {
        if (! array_key_exists($key, $metadata)) {
            return [];
        }

        if (! $metadata[$key] instanceof stdClass) {
            throw self::invalid($source.$key.' must be an object.');
        }

        return get_object_vars($metadata[$key]);
    }

    /**
     * Composer resolves relative vendor directories against the manifest location.
     *
     * @param array<array-key, mixed> $config
     *
     * @throws ConfigException
     */
    private static function vendorDirectory(string $directory, array $config): string
    {
        $vendor = array_key_exists('vendor-dir', $config) ? $config['vendor-dir'] : 'vendor';
        if (! is_string($vendor) || $vendor === '' || str_contains($vendor, "\0")) {
            throw self::invalid($directory.'/composer.json: config.vendor-dir must be a non-empty path.');
        }

        return preg_match('~^(?:[a-z]:)?[/\\\\]~i', $vendor) === 1 ? $vendor : $directory.'/'.$vendor;
    }

    /**
     * Packages without a local installation cannot supply source files.
     *
     * @throws ConfigException
     *
     * @return iterable<string, array{install-path: string, autoload: array<array-key, mixed>}>
     */
    private static function installedPackages(string $path): iterable
    {
        $metadata = self::metadata($path);
        if (! is_array($metadata['packages'] ?? null)) {
            throw self::invalid($path.': packages must be a list.');
        }

        foreach ($metadata['packages'] as $index => $package) {
            $source = $path.': packages['.$index.']';
            if (! $package instanceof stdClass) {
                throw self::invalid($source.' must be an object.');
            }

            $fields = get_object_vars($package);
            $location = $fields['install-path'] ?? null;
            if ($location === null) {
                continue;
            }

            if (! is_string($location) || $location === '' || str_contains($location, "\0")) {
                throw self::invalid($source.'.install-path must be a non-empty path.');
            }

            $autoload = self::section($fields, 'autoload', $source.'.');
            // Composer serializes empty PSR-4 maps as [] in installed.json.
            if (($autoload['psr-4'] ?? null) === []) {
                $autoload['psr-4'] = new stdClass;
            }

            yield $source => ['install-path' => $location, 'autoload' => $autoload];
        }
    }

    /**
     * A PSR-4 prefix accepts one directory or an ordered list, including the empty root.
     *
     * @param array<string, list<string>> $prefixes
     * @param array<array-key, mixed>     $autoload
     *
     * @throws ConfigException
     */
    private static function addPrefixes(array &$prefixes, string $directory, array $autoload, string $source): void
    {
        $mapping = self::section($autoload, 'psr-4', $source.'.');
        foreach ($mapping as $prefix => $roots) {
            if (! is_string($prefix) || ($prefix !== '' && ! str_ends_with($prefix, '\\'))) {
                throw self::invalid($source.'.psr-4 prefix must end in a namespace separator.');
            }

            foreach (self::directories($roots, $source.'.psr-4['.$prefix.']') as $root) {
                $prefixes[$prefix][] = $directory.'/'.$root;
            }
        }
    }

    /**
     * A single directory and an ordered search path are equivalent for PSR-4.
     *
     * @throws ConfigException
     *
     * @return iterable<string>
     */
    private static function directories(mixed $roots, string $source): iterable
    {
        if ($roots instanceof stdClass) {
            throw self::invalid($source.' must be a directory or a list of directories.');
        }

        foreach (is_array($roots) ? $roots : [$roots] as $root) {
            if (! is_string($root) || str_contains($root, "\0")) {
                throw self::invalid($source.' must contain only paths.');
            }

            yield $root;
        }
    }

    /**
     * Package paths are literal, including brackets and other glob metacharacters.
     *
     * @throws ConfigException
     *
     * @return list<string>
     */
    private function archivesIn(string $packageRoot): array
    {
        if (! is_dir($packageRoot)) {
            return [];
        }

        $entries = scandir($packageRoot);

        return $entries === false ? throw new ConfigException('Cannot list '.$packageRoot) : array_values(array_filter(
            $entries,
            static fn (string $entry): bool => in_array(pathinfo($entry, PATHINFO_EXTENSION), ['phar', 'zip', 'tar'], true) && is_file($packageRoot.'/'.$entry),
        ));
    }

    /**
     * A broken manifest must stop analysis before incomplete contracts affect findings.
     *
     * @throws ConfigException
     *
     * @return array<array-key, mixed>
     */
    private static function metadata(string $path): array
    {
        $content = file_get_contents($path);
        if ($content === false) {
            throw self::invalid($path.': cannot read Composer metadata.');
        }

        try {
            $decoded = json_decode($content, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw new ConfigException($path.': '.$jsonException->getMessage(), 0, $jsonException);
        }

        if (is_array($decoded) && basename($path) === 'installed.json') {
            return ['packages' => $decoded];
        }

        if (! $decoded instanceof stdClass) {
            throw self::invalid($path.': expected Composer metadata.');
        }

        return get_object_vars($decoded);
    }

    /**
     * Keep configuration failures distinct from PHP source findings in CLI output.
     */
    private static function invalid(string $message): ConfigException
    {
        return new ConfigException('Invalid Composer metadata in '.$message);
    }

    /**
     * Store only source directories declared by Composer.
     *
     * @param array<string, list<string>> $prefixes Composer namespace prefixes.
     * @param list<string>                $packages Installed package directories to search for archives.
     */
    private function __construct(private readonly array $prefixes, private readonly array $packages) {}

    /**
     * Locate source candidates; callers verify the declared qualified name.
     *
     * @throws ConfigException
     *
     * @return list<string>
     */
    public function locate(string $class): array
    {
        $paths = [];
        $filename = str_replace('\\', '/', $class).'.php';

        foreach ($this->prefixes as $prefix => $roots) {
            $matchesPrefix = str_starts_with(strtolower($class), strtolower($prefix));
            if (! $matchesPrefix) {
                continue;
            }

            $relative = substr($filename, strlen($prefix));
            foreach ($roots as $root) {
                $path = realpath(rtrim($root, '/').'/'.$relative);
                if ($path !== false && is_file($path)) {
                    $paths[$path] = true;
                }
            }
        }

        if ($paths !== []) {
            return array_keys($paths);
        }

        $this->archiveIndex ??= $this->indexArchives();
        $name = basename($filename);

        return $this->archiveIndex[strtolower($name)] ?? [];
    }

    /**
     * Preserve every candidate so callers can verify namespaces and detect ambiguity.
     *
     * @throws ConfigException
     *
     * @return array<string, list<string>>
     */
    private function indexArchives(): array
    {
        $index = [];
        foreach ($this->packages as $package) {
            foreach ($this->archivesIn($package) as $archive) {
                foreach ($this->archiveFiles($package.'/'.$archive) as $name => $path) {
                    $index[$name][] = $path;
                }
            }
        }

        return $index;
    }

    /**
     * Read executable archives without invoking their stubs.
     *
     * @throws ConfigException
     *
     * @return iterable<string, string>
     */
    private function archiveFiles(string $archive): iterable
    {
        $resolved = realpath($archive);
        $path = $resolved === false ? throw new ConfigException('Cannot read archive '.$archive) : $resolved;

        try {
            $contents = str_ends_with($archive, '.phar') ? new \Phar($path) : new \PharData($path);
            /** @var \PharFileInfo $file */
            foreach (new \RecursiveIteratorIterator($contents) as $file) {
                $name = strtolower($file->getFilename());
                if (str_ends_with($name, '.php') && $file->isFile()) {
                    yield $name => $file->getPathname();
                }
            }
        } catch (\UnexpectedValueException $unexpectedValueException) {
            throw new ConfigException('Cannot read archive '.$path.': '.$unexpectedValueException->getMessage(), 0, $unexpectedValueException);
        }
    }
}
