# duplicate_methods

📝 Finds methods that repeat the same decisions, even after you rename the method, parameters or local variables.

💼🚫 This rule is **not** enabled by default. When enabled, each group produces one warning that fails the quality check.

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

The warning points to the second declaration and lists all locations. Its value counts copies after the first. Matching syntax cannot prove identical runtime behavior. Check receiver types, inherited state and late static binding before you merge implementations.

## Configuration

```php
<?php

use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Design\DuplicateMethods;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([new DuplicateMethods()]);
```

## Related rules

- [repeated_owner_concern](repeated_owner_concern.md) looks for groups of stateful methods across independent classes.
- [no_identical_branches](no_identical_branches.md) compares expressions within one conditional.
