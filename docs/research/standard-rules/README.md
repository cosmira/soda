# Standard rules for Soda 2.2

Run the standard rules on the same files before and after a change. Check what each recommendation would do to the program. A lower total alone cannot establish better advice.

## Results

The [13 public samples](sources.csv) contain 3,912 PHP files. Each sample ran separately with PHP 8.5.11. The [counts for all 111 rules](counts.csv) include both totals and the candidate breakdown by sample. All limits and standard memberships stayed the same.

| Rule | v2.1.0 | Candidate | Reason for the change |
| --- | ---: | ---: | --- |
| [no_reflection](../../rules/no_reflection.md) | 151 | 128 | Resolve native types instead of matching a name prefix. |
| [prefer_null_coalesce_assignment](../../rules/prefer_null_coalesce_assignment.md) | 19 | 5 | Preserve the advice to keep the original parameter. |
| [no_process_configuration_mutation](../../rules/no_process_configuration_mutation.md) | 16 | 15 | Carbon reads the current locale. |
| [no_unused_private_state](../../rules/no_unused_private_state.md) | 5 | 2 | Parameter defaults read constants in CommonMark and Soda. |
| All standard rules | 55,833 | 55,792 | The other 107 counts stayed the same. |

PHPUnit constructs five exceptions and three mappers at the affected sites. Symfony Console constructs twelve instances of its own ReflectionMember. Laravel Support uses a package wrapper at three sites. A wrapper can perform reflection internally. Its name alone cannot prove that behavior.

The two remaining private fields deserve a manual check. Monolog reserves memory for error handling. Symfony keeps references alive. Neither field needs a conventional read to serve its purpose. Soda still reports the missing read and now asks the reader to check the lifetime before removal.

The counts measure diagnostics. They do not measure precision or recall. The study reviewed changes and selected overlaps. It did not classify every finding. A zero means the sample produced no violations. The representation study reports evidence separately.

## Check for conflicting advice

Carbon uses assignments like `$year = $year ?? $getDefault('year');`. One check asks for a new local variable to preserve the input. Another suggests `$year ??= $getDefault('year');`, which still overwrites the parameter.

In 14 cases the two warnings shared a line. Each retained its input warning. Local variables still qualify for the shorter assignment.

Other overlaps have different explanations.

- In 41 cases, declared and effective class lengths had the same file, class, value and threshold. Method counts matched in 47 cases. Moving methods to a trait can separate those measurements.
- In 11 cases an assignment appeared inside both a condition and a return. A single expression can break both contracts. Moving a write outside a short-circuit expression can change when it runs.
- Long lines and missing method documentation shared 653 locations. Wrapping a line cannot explain what a method promises.

Keep the separate rule identifiers and severities. Never collapse all findings on a line into one.

## Check behavior beyond the samples

The regression tests cover slices that stop before the last byte, position zero, encoding choices, first-class callables and nested parameter scopes. For example, `substr('abcdef', -4, 2)` returns `cd`, although the string ends in `ef`.

Taking `sleep(...)` does not block the caller. A computed method reference still chooses a method dynamically. The runtime hook policy also checks references to the registration functions.

## Reproduce the counts

Use [sources.csv](sources.csv) to prepare one directory per sample under `research/inputs/`. Use the source subdirectory named after the Composer package in each row. For Soda itself, export the recorded source snapshot.

Keep each input tree separate from its dependencies. The digest covers relative PHP paths in byte order. For each file, hash its relative path, a zero byte, the hexadecimal SHA-256 of its content and a line feed into the same SHA-256 context.

Run this example from the directory containing `research/` and a Soda checkout named `soda/` with dependencies installed. Use the same input paths for v2.1.0 and the candidate. Replace `console` with each sample name.

```php
<?php

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;

require 'soda/vendor/autoload.php';

$files = [];
$directory = new RecursiveDirectoryIterator('research/inputs/console');

foreach (new RecursiveIteratorIterator($directory) as $file) {
    if ($file->getExtension() === 'php') {
        $files[] = (string) $file;
    }
}

sort($files);
$result = (new Runner)->check($files, RuleCatalog::standard());

print_r($result->violations->countBy('rule')->all());
```

Check for parse errors first. Count missing rule IDs as zero. For overlaps, group by file and non-null line, then count each distinct rule pair once per location. Compare class measurements separately by file, class, value and threshold.
