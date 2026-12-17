# duplicate_methods

📝 Finds methods that repeat the same decisions, even after you rename the method, parameters or local variables.

## Enable the rule

`duplicate_methods` is opt-in. Soda enables it for its own `src/` directory. The standard bundle and `soda init` leave it disabled.

To **keep your existing rules**, import `Cosmira\Soda\Rules\Design\DuplicateMethods` in `soda.php` and add `new DuplicateMethods()` to your existing `with([...])` list. If you use the standard bundle, append a second `with()` call as shown below.

```php
<?php

use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Design\DuplicateMethods;

return Soda::configure()
    ->withPaths([__DIR__.'/src'])
    ->with(RuleCatalog::standard())
    ->with([new DuplicateMethods()]);
```

Replace `src` with your source directory. Run `vendor/bin/soda quality` from the project root. To **check only duplicates**, omit the `->with(RuleCatalog::standard())` line and its import.

## Why

When two methods enforce the same policy, a change to one can leave the other behind. Use the warning to decide whether both need to change together.

## Before extracting code

Start with the callers. Two image protocols might contain identical methods that recognize PNG, JPEG, GIF, and WebP. One caller displays the detected format. The other only accepts PNG.

```php
// The decoder needs the format name.
$format = $this->detectImageFormat($data);

// The encoder only checks whether it can send these bytes.
if (! str_starts_with($data, "\x89PNG\r\n\x1a\n")) {
    return '';
}
```

Ask what the next change would touch. Adding BMP support to the decoder leaves the encoder alone. If both protocols must enforce the same PNG validation policy, give that decision one home, such as `ImageFormat::isPng($data)`.

Soda uses the declarations to guide this review:

- Within one class, consider a private method when both copies must change together.
- Across classes, check which results and side effects each caller relies on. For a validator that returns nothing, compare the failures it promises to report.
- When a copy refers to `$this`, `self`, `static`, or `parent`, check the requirements it places on each owner. A trait makes sense when those owners promise the same behavior and provide the required state. Keep policies separate if they can evolve independently.

These hints do not change the similarity score. Soda cannot infer future requirements or prove that two callers need the same results.

## Examples

These methods search batches of Laravel collections. Only the field and the property that supplies its value change.

```php
final class Membership
{
    public function __construct(private int $user_id, private int $team_id) {}

    public function forUser(array $batches): bool
    {
        foreach ($batches as $batch) {
            if ($batch->where('user_id', $this->user_id)->isNotEmpty()) {
                return true;
            }
        }

        return false;
    }

    public function forTeam(array $batches): bool
    {
        foreach ($batches as $batch) {
            if ($batch->where('team_id', $this->team_id)->isNotEmpty()) {
                return true;
            }
        }

        return false;
    }
}
```

Soda reports one group at `forTeam`. The warning starts with this summary.

```text
Minimum pairwise similarity: 92%. Differences: user_id → team_id.
```

The key and property account for two differences among 25 syntax nodes. Soda rounds the matching fraction down to a whole percentage. Here, 23 of 25 nodes match, so the pair passes at 90 and drops out at 93.

If both searches follow the same policy, extract the loop into a helper that accepts the batches, field and ID. Keep separate methods if the policies evolve independently.

## Options and exclusions

| Argument | Default | Effect |
| --- | --- | --- |
| `similarity` | `90` | Minimum percentage for every pair, from 1 to 100. Use 100 for exact matches after normalization. |
| `minNodes` | `15` | Minimum syntax nodes in the signature, attributes and body, excluding the method name. Must be at least 1. |
| `minOccurrences` | `2` | Minimum declarations including the first. Set it to 3 to allow pairs. Values below 2 are invalid. |
| `ignore` | `[]` | Case-insensitive masks for fully qualified class names or `Class::method`. Use `*::method` across all classes. |

To skip specific declarations and files, replace the last `with()` call in the configuration above.

```php
    ->with([
        (new DuplicateMethods(
            similarity: 90,
            minNodes: 15,
            minOccurrences: 2,
            ignore: [
                App\Models\LegacyAccount::class,
                'App\Policies\*',
                'App\Imports\Orders::map',
                '*::toArray',
            ],
        ))->exclude([
            __DIR__.'/src/Generated',
            __DIR__.'/src/Legacy/Importer.php',
            '*Adapter.php',
        ]),
    ]);
```

`ignore` filters declarations. The rule's `exclude()` filters directories, files and filename patterns. Both apply before counting occurrences. Other rules still check those files. To skip files for every rule, call `exclude()` on the configuration itself.

## What counts as a copy

Soda compares whole methods in named classes, traits and enums. It ignores formatting, comments and method names. It tracks parameter positions and local variable use, so consistent renaming is free.

**Control flow must match at every threshold.** Adding `!`, changing `>=` to `<`, switching `true` to `false` or replacing `if ($model->exists())` with `if ($model->missing())` prevents a match.

Soda allows differences in these positions:

- Direct class types on parameters and return values, including nullable classes.
- Properties passed to method calls, including a matching string key immediately before the property.
- A method that supplies a local variable later used as the receiver of another method call.

The spellings `?Person`, `Person|null` and `null|Person` count as the same two syntax nodes. Changing whether a type accepts null prevents a match. Unions with several class names must match exactly.

These renames also work with `?->`. Changing `->` to `?->` prevents a match.

In `$items = $items->get()`, the call reads the previous value of `$items`.
Only the method that produced that earlier value can vary on this evidence.
For example, `$account = $account->isActive()` followed by a boolean check
does not make `isActive()` interchangeable with `isBlocked()`.

A rename must be consistent. For example, `between($this->start, $this->end)` cannot match a call that swaps those properties or passes `$this->start` twice. Lowering `similarity` cannot override this check.

### Which methods qualify

Comments and empty statements do not affect a match, even inside a loop or branch. Soda preserves the order of executable statements.

A method needs two decisions, or one decision with at least three top-level statements. Each `if`, `elseif`, loop or `catch` counts once. A `match` arm counts if a condition is a call or binary expression. A literal lookup table alone does not count.

A parameterless closure with an explicit `use` list can contribute decisions inside a transaction. Soda skips other nested functions, arrow functions, nested classes, magic methods and methods returning by reference.

Soda also skips magic constants, superglobals, global or static locals, variable variables, dynamic function calls, `compact`, `extract`, `get_defined_vars`, `eval` and file includes.

## Reading a warning

Soda adds each method to the first group where it matches every member. If A matches B and B matches C, A and C must also match for all three to appear together. Scan order can affect which pair you see.

Each group produces one warning at the declaration that reaches `minOccurrences`. The message lists the lowest pairwise score, changed names relative to the first declaration and every location.

For three matching methods, the report depends on when you want Soda to warn.

| `minOccurrences` | Warning location | `value` (extra copies) | `threshold` (allowed extra copies) |
| --- | --- | --- | --- |
| 2 | Second method | 2 | 0 |
| 3 | Third method | 2 | 1 |

A warning makes `vendor/bin/soda quality` exit with code `1`. Review the differences before sharing code. Matching syntax cannot prove identical runtime behavior.

## Related rules

- [repeated_owner_concern](repeated_owner_concern.md) looks for groups of stateful methods across independent classes.
- [no_identical_branches](no_identical_branches.md) compares expressions within one conditional.
