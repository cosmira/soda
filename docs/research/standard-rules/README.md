# Standard rules for Soda 2.2

Run the standard rules on the same files before and after a change. Check what each recommendation would do to the program. A lower total alone cannot establish better advice.

## Results

The [13 public samples](sources.csv) contain 3,912 PHP files. Each sample ran separately with PHP 8.5.11. The [counts for all 111 rules](counts.csv) include both totals and the candidate breakdown by sample. Soda 2.2 keeps 110 checks in the standard configuration. All thresholds and severities stay the same. The sample columns count standard diagnostics. The table below shows how many findings an explicit selection restores.

| Rule | v2.1.0 | Candidate | Reason for the change |
| --- | ---: | ---: | --- |
| [no_mode_parameters](../../rules/no_mode_parameters.md) | 30 | 34 | Detect direct choices between operations in Laravel and Symfony. |
| [no_reflection](../../rules/no_reflection.md) | 151 | 128 | Resolve native types instead of matching a name prefix. |
| [prefer_null_coalesce_assignment](../../rules/prefer_null_coalesce_assignment.md) | 19 | 5 | Preserve the advice to keep the original parameter. |
| [no_process_configuration_mutation](../../rules/no_process_configuration_mutation.md) | 16 | 15 | Carbon reads the current locale. |
| [no_unused_private_state](../../rules/no_unused_private_state.md) | 5 | 2 | Parameter defaults read constants in CommonMark and Soda. |
| [prefer_combined_conditions](../../rules/prefer_combined_conditions.md) | 7 | 6 | Keep a write out of a combined condition in Symfony. |
| [prefer_combined_guards](../../rules/prefer_combined_guards.md) | 242 | Off | Teams can still opt into all 242 findings. |
| All standard rules | 55,833 | 55,553 | The other 104 counts stayed the same. |

A first pass also flagged three closures in Carbon. Their callers supply the flag as part of a callback contract. The revised check limits direct boolean choices to named functions and methods. It keeps four new findings. Laravel's [Uri::user](https://github.com/laravel/framework/blob/1449bf241017087fbd38c118ecaabef3f6797fdc/src/Illuminate/Support/Uri.php#L138-L143) chooses between a username and full user information. Symfony chooses between [JSON and raw data](https://github.com/symfony/http-foundation/blob/30fa3efe6e736b0d06f5331cc6abe813582c0a26/JsonResponse.php#L49), [adding and removing a directive](https://github.com/symfony/http-foundation/blob/30fa3efe6e736b0d06f5331cc6abe813582c0a26/Response.php#L626-L630) and [flushing and discarding output](https://github.com/symfony/http-foundation/blob/30fa3efe6e736b0d06f5331cc6abe813582c0a26/Response.php#L1283-L1287). Review the public contract before splitting a method. For example, a setter can legitimately represent a desired state.

PHPUnit constructs five exceptions and three mappers at the affected sites. Symfony Console constructs twelve instances of its own ReflectionMember. Laravel Support uses a package wrapper at three sites. A wrapper can perform reflection internally. Its name alone cannot prove that behavior.

The two remaining private fields deserve a manual check. Monolog reserves memory for error handling. Symfony keeps references alive. Neither field needs a conventional read to serve its purpose. Soda still reports the missing read and now asks the reader to check the lifetime before removal.

The counts measure diagnostics. They do not measure precision or recall. The study reviewed changes and selected overlaps. It did not classify every finding. A zero means the sample produced no violations. The representation study reports evidence separately.

## Does a trait need multiple consumers?

We found 139 trait declarations across the 13 samples. Within each sample, we resolved names in trait imports and counted distinct importing classes, enums and traits. We found one direct consumer for 80 declarations, multiple consumers for 35 and no visible consumer for 24. The count excludes inherited uses and consumers outside the sample.

A rule against single use would flag [HasTimestamps on Eloquent's Model](https://github.com/laravel/framework/blob/1449bf241017087fbd38c118ecaabef3f6797fdc/src/Illuminate/Database/Eloquent/Model.php#L47-L56). That trait groups operations that change together. In Soda we moved two groups of private methods beside their callers and shared the call checks used by eight rules. The [trait guidance](../../rules/max_traits_per_class.md) explains both choices. The existing limits still count methods and lines contributed by traits.

## What happens after a rewrite?

### Separate early returns

Laravel's [Password::passes](https://github.com/laravel/framework/blob/1449bf241017087fbd38c118ecaabef3f6797fdc/src/Illuminate/Validation/Rules/Password.php#L340-L346) accepts both a missing optional field and a blank nullable value. Those checks have different reasons to return true. Joining them with `||` creates a condition with six operands. The standard limit is four.

We tested each suggested merge separately on a fresh copy of the complete source file. Each trial used all 111 checks at revision `29a46f3`, before changing the defaults. We grouped each operand in parentheses and placed the second operand on a new line with one extra level of indentation. We compared rule counts against the same file before editing.

| Rewrite | Trials | New boolean limit findings | New line length findings |
| --- | ---: | ---: | ---: |
| Adjacent guards with `||` | 242 | 21 | 8 |
| Nested checks with `&&` | 7 | 0 | 0 |

One guard rewrite raised both counts. In total 28 guard rewrites increased another rule's count. Line length depends on formatting. The boolean limit still applies after wrapping. Sixteen second guards also carried comments. An identical exit does not tell us whether two checks express the same policy.

The nested checks each lost a level of indentation. Two combined headers would exceed 100 characters on one line even without indentation. In [Symfony's profiler](https://github.com/symfony/http-kernel/blob/460658504e26a2794aa614b4fbe6cf9bac2076fe/EventListener/ProfilerListener.php#L120-L123), the first condition assigns a parent request and the second uses it. The original advice competed with the rule against assignments in conditions. The new check skips either operand when it contains an assignment. The assignment warning stays active.

The trials measured diagnostics for the original suggestions. They did not execute application code or establish behavioral equivalence. A single file cannot reproduce every project-wide interaction.

### Check the examples against other rules

The [interaction table](interactions.csv) covers all 111 original rules. Each row lists the passing PHP block numbers or a supplemental control. The last two columns list the rules whose counts rose in the earlier and revised examples. Blank cells indicate no increase or no matching documentation pair. An increase means another rule reported more findings after the change. Equal counts can hide a change of location.

We paired each passing example with the last unused counterexample on its page. Of 148 pairs, 137 triggered the intended rule and cleared it in the passing example. Those pairs covered 97 rules. Eleven did not reproduce the target in isolation and stay outside the comparison.

In the earlier documentation, 30 of those 137 pairs increased at least one other standard count. After editing the examples, none did. One example for cognitive complexity still triggers the optional guard check. The comparison measures increases only. The snippets illustrate design choices and can differ in behavior. A passing example can still contain unrelated findings.

For example, replacing `return $value = calculate();` with an assignment followed by `return $value;` introduces a temporary variable. When the local has no other reader or alias, `return calculate();` satisfies both checks. A separate name helps when a later step uses the value.

Run [replay.php](replay.php) from the project root to compare the examples. It parses snippets without executing them. It wraps standalone members in a class and splits files at filename comments.

```sh
php docs/research/standard-rules/replay.php
```

For the earlier examples, pass the path to `docs/rules` from revision `29a46f3` as the first argument. Compare rows with `target_removed=yes`. Count a row once if any increased rule belongs to the standard configuration.

### Supplemental controls

We checked 14 more cases outside the snippet runner. Each case used the same checks before and after the edit.

- Split 105, 505 or 705 sequential calls into phases of at most 20 calls. Check method, declared class, effective class and file lengths.
- Split 41 public methods across three owners with 15, 15 and 11 methods. Check declared and public counts.
- Split 16 types between two namespaces. Consolidate two variants in a 301-class project. Review the responsibilities of three service classes in a four-class directory.
- Replace two repeated type switches with calls on the selected object. Give three consumers a named CSV constructor, a visibility query or a debit operation on the owner.
- Delay text construction in the [representation fixture](../../../tests/fixtures/representation/text) and remove the unused dependencies. Count research candidates separately from violations.

These controls test interactions at fixed thresholds. They do not recommend splitting code by size or renaming a class to satisfy a metric.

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
