<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Dependencies;

use Cosmira\Soda\Support\ConfigException;
use JsonException;

/**
 * Reads Composer's JSON package metadata without loading its executable autoloader.
 */
final readonly class ComposerTypeSources
{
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
        $archives = [];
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
                array_push($archives, ...self::archivesIn($root));
                self::addPrefixes($prefixes, $root, $package['autoload'], $source.'.autoload');
            }
        }

        uksort($prefixes, static fn (string $left, string $right): int => strlen($right) <=> strlen($left));

        return new self($prefixes, array_values(array_unique($archives)));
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
        $section = array_key_exists($key, $metadata) ? $metadata[$key] : [];
        if (! is_array($section) || ($section !== [] && array_is_list($section))) {
            throw self::invalid($source.$key.' must be an object.');
        }

        return $section;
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
        $packages = $metadata['packages'] ?? $metadata;
        if (! is_array($packages) || ! array_is_list($packages)) {
            throw self::invalid($path.': packages must be a list.');
        }

        foreach ($packages as $index => $package) {
            $source = $path.': packages['.$index.']';
            if (! is_array($package)) {
                throw self::invalid($source.' must be an object.');
            }

            $location = $package['install-path'] ?? null;
            if ($location === null) {
                continue;
            }

            if (! is_string($location) || $location === '' || str_contains($location, "\0")) {
                throw self::invalid($source.'.install-path must be a non-empty path.');
            }

            yield $source => ['install-path' => $location, 'autoload' => self::section($package, 'autoload', $source.'.')];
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
        if (is_array($roots) && ! array_is_list($roots)) {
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
     * Collect package archives with one glob per extension; GLOB_BRACE is
     * unavailable on PHP builds whose glob lacks brace expansion.
     *
     * @return list<string>
     */
    private static function archivesIn(string $packageRoot): array
    {
        $archives = [];
        foreach (['phar', 'zip', 'tar'] as $extension) {
            $matches = glob($packageRoot.'/*.'.$extension);
            $archives = [...$archives, ...($matches === false ? [] : $matches)];
        }

        sort($archives);

        return $archives;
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
            $decoded = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw new ConfigException($path.': '.$jsonException->getMessage(), 0, $jsonException);
        }

        if (! is_array($decoded) || (basename($path) === 'composer.json' && ! str_starts_with(ltrim($content), '{'))) {
            throw self::invalid($path.': expected Composer metadata.');
        }

        return $decoded;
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
     * @param list<string>                $archives Archives shipped by installed Composer packages.
     */
    private function __construct(private array $prefixes, private array $archives) {}

    /**
     * Locate source candidates; callers verify the declared qualified name.
     *
     * @return list<string>
     */
    public function locate(string $class): array
    {
        $paths = [];

        foreach ($this->prefixes as $prefix => $roots) {
            $matchesPrefix = str_starts_with(strtolower($class), strtolower($prefix));
            if (! $matchesPrefix) {
                continue;
            }

            $relative = str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
            foreach ($roots as $root) {
                $path = realpath(rtrim($root, '/').'/'.$relative);
                if ($path !== false && is_file($path)) {
                    $paths[$path] = true;
                }
            }
        }

        return $paths !== [] ? array_keys($paths) : $this->archiveCandidates($class);
    }

    /**
     * Find PHP entries in configured archives matching the requested class basename.
     *
     * @return list<string>
     */
    private function archiveCandidates(string $class): array
    {
        $name = basename(str_replace('\\', '/', $class)).'.php';
        $paths = [];

        foreach ($this->archives as $archive) {
            $path = realpath($archive);

            if ($path === false) {
                continue;
            }

            foreach ($this->archiveFiles($path) as $file) {
                $matchesName = strcasecmp($file->getFilename(), $name) === 0;
                if ($file->isFile() && $matchesName) {
                    $paths[] = $file->getPathname();
                }
            }
        }

        return $paths;
    }

    /**
     * Iterate archive contents through Phar or PharData when the archive can be opened.
     *
     * @return iterable<\PharFileInfo>
     */
    private function archiveFiles(string $path): iterable
    {
        try {
            try {
                $contents = new \Phar($path);
            } catch (\UnexpectedValueException) {
                $contents = new \PharData($path);
            }

            yield from new \RecursiveIteratorIterator($contents);
        } catch (\UnexpectedValueException) {
            return;
        }
    }
}
