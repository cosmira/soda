<?php

declare(strict_types=1);

namespace Cosmira\Soda\Commands;

use Cosmira\Soda\Config\SodaInitFileEmitter;
use Cosmira\Soda\Support\ConfigException;

use function getcwd;

use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

final class InitCommand extends Command
{
    /**
     * Console signature accepted by the init command.
     */
    protected $signature = 'init';

    /**
     * Summary shown by `soda list`.
     */
    protected $description = 'Create soda.php with default quality rules';

    /**
     * Execute the console command and return its exit status.
     */
    public function handle(): int
    {
        try {
            $this->createConfiguration();
        } catch (ConfigException $configException) {
            $this->error(OutputFormatter::escape($configException->getMessage()));

            return self::FAILURE;
        }

        $this->info('Created soda.php');

        return self::SUCCESS;
    }

    /**
     * PHP can resolve dangling links before applying exclusive creation.
     *
     * @throws ConfigException
     */
    private function createConfiguration(): void
    {
        $cwd = getcwd();
        $path = $cwd === false ? throw new ConfigException('Cannot determine current directory') : $cwd.'/soda.php';
        $entries = scandir($cwd);
        $exists = $entries === false ? throw new ConfigException('Cannot list '.$cwd) : in_array('soda.php', $entries, true);

        throw_if($exists, ConfigException::class, 'soda.php already exists');
        $content = SodaInitFileEmitter::emit();

        try {
            $file = new \SplFileObject($path, 'xb');
        } catch (\RuntimeException $runtimeException) {
            $message = file_exists($path) ? 'soda.php already exists' : 'Failed to create '.$path;

            throw new ConfigException($message, 0, $runtimeException);
        }

        throw_if($file->fwrite($content) !== strlen($content), ConfigException::class, 'Failed to write soda.php');
    }
}
