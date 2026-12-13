# duplicate_methods

📝 Finds methods that repeat the same decisions, even after you rename the method, parameters or local variables.

## Enable the rule

`duplicate_methods` is opt-in. The standard bundle and `soda init` leave it disabled.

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

## Options and exclusions

`DuplicateMethods()` takes **no constructor arguments**. The rule compares exact normalized syntax. The minimum of two decisions is fixed. There is no similarity percentage, minimum line count or method-name ignore list.

To exclude files from this rule alone, replace the last `with()` call above with this one.

```php
    ->with([
        (new DuplicateMethods())->exclude([
            __DIR__.'/src/Generated',
            __DIR__.'/src/Legacy/Importer.php',
            '*Adapter.php',
        ]),
    ]);
```

The directory includes its descendants. The filename pattern matches at any depth. Other rules still check those files. If only one copy remains after exclusions, the group disappears. Use `exclude()` on the configuration itself to skip files for every rule.

## Why

Suppose two importers calculate the same total. If the minimum changes from inclusive to exclusive, you need to remember both implementations. Share the calculation if both importers follow the same policy.

## Examples

```php
// ❌ Both methods apply the same threshold.
final class Orders
{
    public function total(array $prices, int $minimum): int
    {
        $sum = 0;
        foreach ($prices as $price) {
            if ($price >= $minimum) {
                $sum += $price;
            }
        }

        return $sum;
    }
}

final class Returns
{
    public function amount(array $refunds, int $limit): int
    {
        $result = 0;
        foreach ($refunds as $refund) {
            if ($refund >= $limit) {
                $result += $refund;
            }
        }

        return $result;
    }
}
```

```php
// ✅ If both importers share the policy, call the same calculation.
$total = $policy->total($prices, $minimum);
$amount = $policy->total($refunds, $limit);
```

## What counts as a copy

Soda compares whole methods in named classes, traits and enums across the selected files. It preserves modifiers, attributes, types, defaults, parameter positions, literals, operators and call targets. It ignores comments and formatting.

A method needs at least two decisions. Each `if`, `elseif`, loop or `catch` counts once. A `match` arm counts once if a condition is a call or binary expression. A literal lookup table alone does not count.

Soda skips magic methods, methods returning by reference and bodies with nested scopes, magic constants, superglobals, global or static locals, variable variables or dynamic function calls. It also skips `compact`, `extract`, `get_defined_vars`, `eval` and file includes.

## Reading a warning

Each group produces one warning at the second declaration and lists all locations. Three matching methods give a value of `2` and a threshold of `0`. The warning fails the quality check with exit code `1`.

Matching syntax cannot prove identical runtime behavior. Check receiver types, inherited state and late static binding before you merge implementations.

## Related rules

- [repeated_owner_concern](repeated_owner_concern.md) looks for groups of stateful methods across independent classes.
- [no_identical_branches](no_identical_branches.md) compares expressions within one conditional.
