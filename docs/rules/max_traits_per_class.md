# max_traits_per_class

📝 Limits the number of traits a single class composes.

💼 This rule is enabled in the ✅ `standard` config.

## Why

Soda counts the traits each class imports directly. When a class exceeds the limit, look for the behavior each trait adds and the state it expects from the class.

Keep methods together when they change for the same reason. For example, Eloquent's `HasTimestamps` groups timestamp creation, updates and column names. A single consumer can still benefit from that grouping.

When several rules need the same behavior, a small trait can keep them consistent. In Soda, eight rules share the distinction between calling `sleep(1)` and taking a reference with `sleep(...)`. Each rule still owns its list of functions and its message.

If one private method sends the reader to another file for no clear reason, try placing it beside its caller. Check the [effective method count](max_effective_methods_per_class.md) and [effective class length](max_effective_class_length.md) as well. Moving code into a trait leaves both measurements in place.

## Examples

```php
// ❌ eleven traits composed into one class
final class OrderProcessor
{
    use HandlesValidation;
    use HandlesPricing;
    use HandlesDiscounts;
    use HandlesTaxes;
    use HandlesShipping;
    use HandlesBilling;
    use HandlesRefunds;
    use HandlesNotifications;
    use HandlesAuditing;
    use HandlesCaching;
    use HandlesSerialization; // 11 traits total

    public function process(Order $order): void {}
}
```

```php
// ✅ cohesive concerns stay on their owner
final class OrderProcessor
{
    use HandlesPricing;

    public function process(Order $order): void {}
}
```

## Options

- `limit` (default `10`): maximum accepted number of traits imported by a class declaration. A non-positive limit disables the check.

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Structure\MaxTraitsPerClass;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new MaxTraitsPerClass(10),
    ]);
```

## Related rules

- [max_effective_methods_per_class](max_effective_methods_per_class.md) — counts the method surface that trait composition creates.
- [max_effective_class_length](max_effective_class_length.md) — counts the source that trait composition adds to a class.
- [max_interfaces_per_class](max_interfaces_per_class.md) — bounds the other kind of contract stacking on one class.

