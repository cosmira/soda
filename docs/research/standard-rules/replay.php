<?php

declare(strict_types=1);

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Complexity\PreferCombinedGuards;

require dirname(__DIR__, 3).'/vendor/autoload.php';

/**
 * Pair each passing example with the last unused counterexample on its page.
 */
function examples(string $page): iterable
{
    preg_match_all('~```php\R(.*?)```~s', $page, $blocks);
    $before = null;
    foreach ($blocks[1] as $index => $block) {
        $parts = preg_split('~^\s*//\s*(❌|✅|Violating code|Passing code)[^\n]*\n~mu', $block, -1, PREG_SPLIT_DELIM_CAPTURE);
        for ($i = 1; $i < count($parts); $i += 2) {
            $code = preg_replace('~^<\?php\s*~', '', trim($parts[$i + 1]));
            if (in_array($parts[$i], ['❌', 'Violating code'], true)) {
                $before = $code;

                continue;
            }

            if ($before !== null) {
                yield [$index + 1, $before, $code];
                $before = null;
            }
        }
    }
}

/**
 * Each example gets a fresh project. Only parse source, never execute it.
 */
function counts(string $source, array $checks): array
{
    $files = [];

    try {
        foreach (preg_split('~^// [A-Za-z]+\.php\R~m', $source, -1, PREG_SPLIT_NO_EMPTY) as $snippet) {
            $path = tempnam(sys_get_temp_dir(), 'soda-example-');
            $files[] = $path;
            file_put_contents($path, "<?php\n".$snippet);
        }

        $result = (new Runner)->check($files, $checks);
        $counts = $result->violations->countBy('rule')->all();
        if (isset($counts['parse_error']) && count($files) === 1) {
            file_put_contents($path, "<?php\nclass Sample {\n".$source."\n}");
            $counts = (new Runner)->check($files, $checks)->violations->countBy('rule')->all();
        }

        if (isset($counts['parse_error'])) {
            throw new RuntimeException('Cannot parse example: '.$source);
        }

        return $counts;
    } finally {
        foreach ($files as $file) {
            unlink($file);
        }
    }
}

$checks = [...RuleCatalog::standard(), new PreferCombinedGuards];
$directory = $argv[1] ?? __DIR__.'/../../rules';
fputcsv(STDOUT, ['rule', 'passing_block', 'target_removed', 'increased_rules'], escape: '');
foreach ($checks as $check) {
    $id = $check->id();
    foreach (examples(file_get_contents("$directory/$id.md")) as [$block, $before, $after]) {
        $left = counts($before, $checks);
        $right = counts($after, $checks);
        $removed = isset($left[$id]) && ! isset($right[$id]);
        $increased = [];
        foreach ($right as $rule => $count) {
            if ($count > ($left[$rule] ?? 0)) {
                $increased[] = $rule;
            }
        }

        fputcsv(STDOUT, [$id, $block, $removed ? 'yes' : 'no', implode(' ', $increased)], escape: '');
    }
}
