# What did Soda predict in Laravel changes?

We compared the standard checks in Soda 2.1.0 and 2.2.0 on both sides of 18 merged Laravel framework changes. The sample spans branches 9.x through 13.x. We selected examples of early returns, method extraction, traits, parameters, flags and simpler expressions. We included changes that add flags as well as changes that remove them.

## Results

[Counts by change](results.csv) show the same per-rule changes in both releases. Six patches reduced the total, six increased it and six left it unchanged. The totals for 2.2 went from 1,704 to 1,709. The two releases start at different counts in two pairs. Neither difference changed the result of the edit.

| Change | Evidence from the affected code |
| --- | --- |
| [TokenGuard](https://github.com/laravel/framework/pull/58923) | Both releases flagged a branch that returned true or false. Laravel returned the result as a boolean. |
| [ArtisanServiceProvider](https://github.com/laravel/framework/pull/57658) | Both detected the unused callback parameter. Removing it also cleared a type warning. |
| [PendingRequest](https://github.com/laravel/framework/pull/57943) | The early return cleared a cognitive complexity finding in the affected method. That measurement identified a difficult method without prescribing this edit. |
| [Resource routes](https://github.com/laravel/framework/pull/46677) | Removing two flags cleared two type warnings. Neither release proposed dropping the flags. The methods stored the arguments without branching. |
| [MySQL grammar](https://github.com/laravel/framework/pull/58821) | Neither suggested the direct return. The assignment read the same variable on its right side, which [the rule](../../rules/no_temporary_return_variable.md) explicitly excludes. |
| [Response traits](https://github.com/laravel/framework/pull/45789) | Response gained an effective method count finding. A trait can add useful behavior and still enlarge the public surface. |
| [Cache prefix](https://github.com/laravel/framework/pull/60390) | Sharing a constant introduced a coupling finding in DatabaseStore. Check the dependency before duplicating the string again. |

A merged change provides an example of a maintainer decision. It cannot establish that every edit improved readability. Each side contains only the changed production PHP files, so projects with external contracts can give different results. Counts can also hide a change of location. We inspected the examples above and did not execute upstream code in this comparison.

## Repeat the comparison

Use PHP 8.5 with Composer dependencies installed. The [manifest](sources.csv) pins each changed PHP file under `src/` to the merge commit or its first parent and records its SHA-256 digest. The following commands download source as data into a fresh directory. Run them from the Soda root.

```sh
set -eu
study=docs/research/laravel-changes
pairs=$(mktemp -d)
tail -n +2 "$study/sources.csv" | while IFS=, read -r pr side revision path hash; do
    file="$pairs/$pr/$side/$path"
    mkdir -p "$(dirname "$file")"
    curl -fsSL "https://raw.githubusercontent.com/laravel/framework/$revision/$path" -o "$file"
done
php "$study/compare.php" "$pairs" > "$pairs/report.csv"
```

[compare.php](compare.php) checks all digests before analysis. It reports one row per pull request and standard rule, including zeros. Compare the same inputs on the next release and inspect any changed rows in the source. When a rule leaves the standard set, record that selection change separately. The historical table counts every occurrence and lists decreases and increases by rule.

For example, the following command shows the rule changes for TokenGuard.

```sh
awk -F, '$1 == 58923 && $5 != 0' "$pairs/report.csv"
```

Both releases give `58923,no_redundant_boolean_returns,1,0,-1`.
