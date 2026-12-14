<?php

declare(strict_types=1);

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Rules\Architecture\NoModeParameters;
use Cosmira\Soda\Rules\Architecture\NoReflection;
use Cosmira\Soda\Rules\Design\DuplicateMethods;
use Cosmira\Soda\Rules\Usage\NoReassignedParameters;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$root = $argv[1] ?? throw new InvalidArgumentException('Pass the Symfony checkout directory.');
$manifest = fopen(__DIR__.'/symfony.csv', 'rb');
fgetcsv($manifest, escape: '');
$checks = [new NoModeParameters, new DuplicateMethods, new NoReassignedParameters, new NoReflection];
while ($row = fgetcsv($manifest, escape: '')) {
    [$package, $directory, $count, $digest] = $row;
    $source = "$root/$directory";
    $hashes = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = substr($file->getPathname(), strlen($source) + 1);
        if ($file->getExtension() !== 'php' || preg_match('~(^|/)(Tests|tests|Fixtures|Resources|vendor|stubs|bin)/~', $path)) {
            continue;
        }

        $hashes[$path] = hash_file('sha256', $file->getPathname())."  $path\n";
    }

    ksort($hashes, SORT_STRING);
    if (count($hashes) !== (int) $count || hash('sha256', implode($hashes)) !== $digest) {
        throw new RuntimeException("Unexpected source files in $package");
    }

    $files = array_map(static fn (string $path): string => "$source/$path", array_keys($hashes));
    foreach ((new Runner)->check($files, $checks)->violations as $finding) {
        if ($finding->rule === 'parse_error') {
            throw new RuntimeException($finding->message);
        }

        $path = substr($finding->file, strlen($root) + 1);
        $message = str_replace($root.'/', '', $finding->message);
        $entry = [$package, $path, $finding->line, $message, $finding->rule];
        echo json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
    }
}

fclose($manifest);
