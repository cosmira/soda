<?php

declare(strict_types=1);

namespace Cosmira\Soda\Config;

use Cosmira\Soda\Support\ConfigException;

/** Generates editable configuration from the built-in standard configuration. */
final class SodaInitFileEmitter
{
    /**
     * Copy the explicit rule instances and their constructor arguments.
     *
     * @throws ConfigException
     */
    public static function emit(): string
    {
        $path = __DIR__.'/../../resources/standard.php';
        $content = is_file($path) && is_readable($path) ? file_get_contents($path) : false;

        return $content === false || $content === '' ? throw new ConfigException('Cannot read standard configuration: '.$path) : $content;
    }
}
