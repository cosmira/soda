<?php

declare(strict_types=1);

namespace Cosmira\Soda\Config;

use Cosmira\Soda\Support\ConfigException;

final class ConfigLoader
{
    /**
     * Limit implicit configuration lookup to ten ancestor directories.
     */
    private const MAX_DEPTH = 10;

    /**
     * Find and load one configuration, or use the standard rules when none exists.
     *
     * @param list<non-empty-string> $files
     *
     * @throws ConfigException
     */
    public function resolve(array $files, ?string $explicitPath = null): SodaConfig
    {
        $path = $this->locate($files, $explicitPath);

        return $path !== null ? $this->load($path) : $this->loadDefault();
    }

    /**
     * Reject ambiguous project configurations instead of choosing by file order.
     *
     * @param list<non-empty-string> $files
     *
     * @throws ConfigException
     *
     * @return non-empty-string|null
     */
    private function locate(array $files, ?string $explicitPath): ?string
    {
        if ($explicitPath !== null) {
            return $explicitPath === '' ? throw new ConfigException('--config requires a file path.') : $explicitPath;
        }

        $directories = array_unique(array_map(static fn (string $file) => is_dir($file) ? $file : dirname($file), $files));
        $paths = array_unique(array_filter(array_map($this->firstConfigInAncestors(...), $directories), is_string(...)));
        throw_if(count($paths) > 1, ConfigException::class, 'Multiple soda.php configs found. Use --config to choose one: '.implode(', ', $paths));

        return array_shift($paths);
    }

    /**
     * Walk project parents directly; no callback or traversal object is needed.
     *
     * @throws ConfigException
     *
     * @return non-empty-string|null
     */
    private function firstConfigInAncestors(string $directory): ?string
    {
        $resolved = realpath($directory);
        $current = $resolved === false ? throw new ConfigException('Cannot list directory: '.$directory) : $resolved;

        for ($depth = 0; $depth < self::MAX_DEPTH; $depth++) {
            $path = $current.'/soda.php';
            if ($this->isExactFilename($current)) {
                return $path;
            }

            $parent = dirname($current);
            if ($parent === $current) {
                break;
            }

            $current = $parent;
        }

        return null;
    }

    /**
     * Require exact casing even on case-insensitive filesystems.
     *
     * @throws ConfigException
     */
    private function isExactFilename(string $directory): bool
    {
        $entries = scandir($directory);

        return $entries === false ? throw new ConfigException('Cannot list directory: '.$directory) : in_array('soda.php', $entries, true);
    }

    /**
     * Load the fluent configuration once and reject unsupported exports.
     *
     * @throws ConfigException
     */
    public function load(string $path): SodaConfig
    {
        $isPhp = str_ends_with($path, '.php');
        if (! $isPhp) {
            throw new ConfigException(sprintf('Config must be a .php file; JSON is no longer supported (%s).', $path));
        }

        $isReadable = is_file($path) && is_readable($path);
        throw_unless($isReadable, ConfigException::class, 'Config file not readable: '.$path);

        try {
            $config = (static fn () => require $path)();
        } catch (\ParseError $error) {
            throw new ConfigException(sprintf('%s:%d: %s', $error->getFile(), $error->getLine(), $error->getMessage()), previous: $error);
        } catch (ConfigException|\InvalidArgumentException $error) {
            throw new ConfigException($path.': '.$error->getMessage(), previous: $error);
        }

        if ($config instanceof SodaConfig) {
            return $config;
        }

        throw new ConfigException(sprintf('PHP config "%s" must return a %s instance.', $path, SodaConfig::class));
    }

    /**
     * Use the standard bundle when no project configuration exists.
     *
     * @throws ConfigException
     */
    public function loadDefault(): SodaConfig
    {
        return Soda::configure()->with(RuleCatalog::standard());
    }
}
