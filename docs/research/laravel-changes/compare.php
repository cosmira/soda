<?php

declare(strict_types=1);

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;

require dirname(__DIR__, 3).'/vendor/autoload.php';

$root = $argv[1] ?? throw new InvalidArgumentException('Pass the directory containing the pinned source pairs.');
$manifest = fopen(__DIR__.'/sources.csv', 'rb');
fgetcsv($manifest, escape: '');
$groups = [];
while ($row = fgetcsv($manifest, escape: '')) {
    [$pr, $side, $revision, $path, $digest] = $row;
    $file = "$root/$pr/$side/$path";
    if (! is_file($file) || hash_file('sha256', $file) !== $digest) {
        throw new RuntimeException("Missing or modified source at $revision: $path");
    }

    $groups[$pr][$side][] = realpath($file);
}
fclose($manifest);

$checks = RuleCatalog::standard();
fputcsv(STDOUT, ['pr', 'rule', 'before', 'after', 'delta'], escape: '');
foreach ($groups as $pr => $sides) {
    $counts = [];
    foreach (['old', 'new'] as $side) {
        $result = (new Runner)->check($sides[$side], $checks);
        $counts[$side] = $result->violations->countBy('rule')->all();
        if (isset($counts[$side]['parse_error'])) {
            throw new RuntimeException("Cannot parse $pr/$side");
        }
    }

    foreach ($checks as $check) {
        $id = $check->id();
        $before = $counts['old'][$id] ?? 0;
        $after = $counts['new'][$id] ?? 0;
        fputcsv(STDOUT, [$pr, $id, $before, $after, $after - $before], escape: '');
    }
}
