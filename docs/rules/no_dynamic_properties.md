# no_dynamic_properties

📝 Reports the `#[AllowDynamicProperties]` attribute that licenses undeclared object state.

💼 This rule is enabled in the ✅ `standard` config.

## Why

Dynamic properties let code attach arbitrary fields to an object at runtime. The class declaration no longer describes the object's shape. Readers, static analysis, and serialization must then depend on which code paths ran first. The rule reports each `#[AllowDynamicProperties]` attribute. Declare typed properties or hydrate a named value object with a stable shape instead.

Soda resolves imports and aliases. Only PHP’s `#[\AllowDynamicProperties]` enables dynamic properties. A local `#[App\AllowDynamicProperties]` has no such effect.

## Examples

```php
// ❌
#[AllowDynamicProperties]
final class FlexiblePartnerRecord
{
    public function hydrate(string $reference): string
    {
        $this->reference = $reference;

        return $this->reference;
    }
}

// ✅ Declared typed state
final class PartnerRecord
{
    /**
     * Bind the partner reference when the record arrives.
     */
    public function __construct(
        /**
         * Identifier assigned by the partner.
         */
        private readonly string $reference,
    ) {}

    /**
     * Use the original reference for reconciliation.
     */
    public function reference(): string
    {
        return $this->reference;
    }
}
```

```php
// ❌
#[AllowDynamicProperties]
class ImportRow {}

$row = new ImportRow();
$row->email = 'user@example.com';

// ✅ Hydrate a named value object with a stable shape
final class ImportRow
{
    /**
     * Keep the address supplied by the import.
     */
    public function __construct(
        /**
         * Address before normalization.
         */
        public readonly string $email,
    ) {}
}

$row = new ImportRow(email: 'user@example.com');
```

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Architecture\NoDynamicProperties;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new NoDynamicProperties(),
    ]);
```

## Related rules

- [no_behavior_magic_methods](no_behavior_magic_methods.md) — flags magic methods that hide the supported contract the same way.
- [no_static_mutable_properties](no_static_mutable_properties.md) — flags the other undeclared, unbounded storage channel.
