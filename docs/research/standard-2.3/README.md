# Which decisions belong to the caller?

A parameter can select two operations even when the caller has no choice. A stream must accept the position that the protocol supplies. A keyboard listener receives the pressed key. Asking the author to split either method would move a decision to a caller that cannot make it.

Soda 2.3 keeps the same 110 standard checks and 20 optional checks as 2.2. The limits and severity levels stay the same. [Mode parameters](../../rules/no_mode_parameters.md) now checks which positions an interface or a framework supplies. A flag that an implementation adds after the required positions still gets checked.

## How one finding can move

Both versions report one mode parameter in this example. The location tells you which decision Soda wants you to review.

```php
interface Transport
{
    public function deliver(bool $later): void;
}

class Mailer implements Transport
{
    public function deliver(bool $later): void
    {
        $later ? queue() : send();
    }
}

class Notification
{
    public function deliver(bool $later): void
    {
        $now = ! $later;

        $now ? send() : queue();
    }
}
```

With only the mode check enabled, 2.2.0 reports `Mailer::deliver()`. Its signature comes from `Transport`. Version 2.3 reports `Notification::deliver()` instead. It follows the inverted flag. If the caller knows which action it wants, `$notification->send()` and `$notification->enqueue()` make that choice explicit.

## Repeat the comparison

The seven JSON Lines files in this directory record each expected diagnostic for 216 PHP files. Each line contains the complete diagnostic, including its message and recommendation. The tests compare the records in any order and retain repeated findings. File names are relative to the package root, including paths in dependency cycle messages.

| Pinned source | PHP files | Soda 2.2.0 | Soda 2.3 |
| --- | ---: | ---: | ---: |
| [Six Laravel packages](../laravel-audit/README.md) | 179 | 1,826 | 1,818 |
| [Sandbox](../sandbox-audit/README.md) | 37 | 156 | 156 |
| Total | 216 | 1,982 | 1,974 |

All eight removed findings came from key listeners in Laravel Prompts. The dispatcher supplies the key through `emit()`. The remaining locations, counts at each location, values and thresholds match the 2.2.0 release. We reviewed the changed wording separately. An intentional `unset()` can break a reference cycle. A metadata lookup can be the purpose of the code.

Use the source versions, hashes, framework dependencies and directory mappings in the two linked manifests. The Sandbox manifest records hashes without a repository revision. You need a saved copy of that snapshot to repeat the Sandbox run. Run from the repository root with Composer dependencies installed.

```sh
SODA_LARAVEL_CORPUS=/path/to/package-roots.json \
SODA_SANDBOX_ROOT=/path/to/sandbox \
vendor/bin/phpunit tests/verification/LaravelAuditCorpusTest.php tests/verification/SandboxAuditCorpusTest.php
```

Without the external sources, PHPUnit still checks that each record points to a file in its manifest. It skips the two comparisons that require those sources. The original ledgers describe an earlier analyzer. They contain 2,325 findings. Of those, 1,273 match the 2.2.0 release by package, rule, file, line, class, method, value and threshold. We reviewed 1,052 outgoing and 709 incoming records before comparing 2.2.0 with 2.3. A change of threshold or location counts on both sides.

## Check the advice against a real change

The [18 Laravel changes](../laravel-changes/README.md) produced the same 3,413 diagnostic locations with multiplicity across both sides of the comparison. Six changes reduced the total, six increased it and six left it unchanged. The counts alone cannot tell a reviewer whether a trait clarifies ownership or a new argument makes the call site harder to read.

To compare locations, follow the download instructions for the 18 changes. Use the same [comparison script](../laravel-changes/compare.php) in both checkouts. Copy the entire `docs/research/laravel-changes` directory into 2.2.0 so the script can read `sources.csv`. Run the first command in 2.2.0 and the second in 2.3 using the same absolute path for `$pairs`.

```sh
php docs/research/laravel-changes/compare.php "$pairs" --locations > "$pairs/old.csv"
php docs/research/laravel-changes/compare.php "$pairs" --locations > "$pairs/new.csv"
LC_ALL=C sort "$pairs/old.csv" > "$pairs/old.sorted"
LC_ALL=C sort "$pairs/new.csv" | diff -u "$pairs/old.sorted" -
```

For [duplicate methods](../../rules/duplicate_methods.md), compare what the callers need before sharing an implementation. Two similar methods on one class may need only a private method. Code that reads different owners' state deserves a closer look before introducing a trait.

## Blind review on Symfony

We kept [46 Symfony packages](symfony.csv) out of development until the final comparison. They contain 3,018 PHP files at [revision 53336f9](https://github.com/symfony/symfony/tree/53336f9d72d3bc4a960d0d7b28d24de4474885ae). Each package ran separately with PHP 8.5.11. This comparison used four rules, including the optional duplicate check.

Three fresh AI reviewers using the same model worked independently. They received source locations and could read the surrounding code. They had no version key or chat history. Each reviewer first judged whether callers would benefit from separate methods. Then each saw the two messages in randomized order and judged each one before choosing a preference. All three identified all six identical pairs as ties. The table excludes those controls.

The [presentation order](review-order.csv) records the version behind each side, including the six pairs with two copies of the 2.3 message. A means left and B means right. We sorted locations by rule, file and line, then shuffled each group using Python's `random.Random(42183763)` in table order. We used the first 21 duplicate cases and 35 reflection cases, with three more from each group as controls. We shuffled the full list and randomized the order and sides again for each reviewer. The records let you check the votes and ordering. They cannot reproduce a model's judgment.

| Rule | Findings in 2.2 | Findings in 2.3 | Pairs reviewed | Useful in 2.2 | Useful in 2.3 |
| --- | ---: | ---: | ---: | ---: | ---: |
| Mode parameters | 28 | 20 | 20 | 2 | 20 |
| Duplicate methods | 24 | 24 | 21 | 21 | 21 |
| Reflection | 251 | 251 | 35 | 0 | 22 |
| Reassigned parameters | 1,119 | 1,119 | 0 | — | — |

The [signature decisions](parameters.csv) were unanimous. All eight removed locations had a reason to keep the signature. Both locations where reviewers wanted a split still appeared. At the other 18 locations, reviewers wanted to keep the interface. A useful prompt to check the caller is different from a recommendation to change the API.

The [individual ratings](messages.csv) cover all remaining mode findings and a random sample of changes to the duplicate and reflection messages. A useful message identifies a concrete next step. A neutral one is accurate but adds little. A harmful one encourages a worse change. A wrong one misstates the code. Each majority requires at least two votes.

- Reviewers preferred the new text in 68 pairs and the old text in six. Two pairs had no majority.
- They rated 63 of 76 new messages useful, up from 23. The other 13 were neutral. All 13 concerned reflection. For example, a method lookup can follow a successful `method_exists()` check. Asking about a missing method adds little there.
- The 83% useful share fell short of our 95% target. Across 228 individual ratings of the new text, four called it wrong and two called it harmful. No such rating reached a majority.

These are judgments about the sampled messages. The reviewers share a model, the cases share packages and the sample gives different weights to different rules. It cannot establish a false positive rate for all checks or predict how quickly developers will understand a change.

### Replay the Symfony checks

Check out the linked revision without installing dependencies in Symfony. With Composer dependencies installed in Soda, run the following command from the Soda root.

```sh
php -d memory_limit=1G docs/research/standard-2.3/replay.php /path/to/symfony > findings.jsonl
```

The [script](replay.php) verifies each package against the manifest before printing the package name, path, line, message and rule ID for each finding. To compare against 2.2.0, copy this directory into the same location in a separate Soda 2.2.0 checkout and repeat the command. The source checks can reproduce findings. A new review can reach different judgments.
