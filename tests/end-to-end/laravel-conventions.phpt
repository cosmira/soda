--TEST--
The Laravel profile checks Blade paths while the PHP parser still reports broken PHP
--FILE--
<?php declare(strict_types=1);
require __DIR__ . '/../../vendor/autoload.php';

$project = sys_get_temp_dir() . '/soda-laravel-' . uniqid();
$views = $project . '/resources/views';
mkdir($views, 0700, true);

$files = [
    $views . '/receipt.blade.php' => '<?php if ($ready): ?>{{ $message }}@endif',
    $views . '/ReceiptCard.blade.php' => '<?php if ($ready): ?>{{ $message }}@endif',
    $project . '/broken.php' => '<?php function (',
    $project . '/soda.php' => <<<'CONFIG'
        <?php
        use Cosmira\Soda\Config\RuleCatalog;
        use Cosmira\Soda\Config\Soda;

        return Soda::configure()
            ->withPaths(['.'])
            ->with(RuleCatalog::checks('laravel'));
        CONFIG,
];
foreach ($files as $file => $contents) {
    file_put_contents($file, $contents);
}

$report = $project . '/report.json';
$_SERVER['argv'] = ['soda', 'quality', '--config', $project . '/soda.php', '--report-type=json', '--report-file', $report];
define('SODA_ENTRY_NO_EXIT', true);

$cwd = getcwd();
chdir($project);
try {
    $status = require __DIR__ . '/../../soda';
    $data = json_decode(file_get_contents($report), true, flags: JSON_THROW_ON_ERROR);
    $rows = array_map(static fn (array $issue): string => $issue['rule'] . ' ' . basename($issue['file']) . ' ' . $issue['line'], $data['violations']);
    sort($rows);
    echo 'STATUS=' . $status . PHP_EOL . implode(PHP_EOL, $rows) . PHP_EOL;
} finally {
    chdir($cwd);
    foreach ([...array_keys($files), $report] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
    rmdir($views);
    rmdir(dirname($views));
    rmdir($project);
}
--EXPECTF--
%A
STATUS=1
blade_view_naming ReceiptCard.blade.php 1
parse_error broken.php 1
