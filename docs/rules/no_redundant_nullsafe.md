# no_redundant_nullsafe

📝 Redundant nullsafe property reads before `??`.

💼 This rule is enabled in the ✅ `standard` config.

## Why

When reading a property with a fixed name directly to the left of `??`,
PHP already selects the fallback for a null receiver or a missing property.
Keep the fallback and simplify only the final property operator.
For simple variables, the message names the receiver so reads of the same
property on one line are distinguishable. Call arguments stay out of the message.

The check skips method calls, dynamic property names and accesses earlier
in a chain. Those can change which expressions run when the receiver is null.

## Examples

```php
// ❌ Two operators handle a null customer.
$name = $customer?->name ?? 'Guest';

// ✅ The fallback covers both a missing customer and a missing name.
$name = $customer->name ?? 'Guest';

// ✅ The method call still needs protection.
$name = $customer?->displayName() ?? 'Guest';
```

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Complexity\NoRedundantNullsafe;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([new NoRedundantNullsafe()]);
```

## Related rules

- [no_unneeded_ternary](no_unneeded_ternary.md)
