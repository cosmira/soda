# no_reflection

📝 Keep reflection close to the code that needs runtime information.

💼🚫 This rule is not enabled by default. Add it to your `soda.php` config to enable it.

## Why

Calling `ReflectionClass::newInstanceWithoutConstructor()` bypasses the constructor. Prefer an explicit factory when the caller knows which type to create.

Reading an attribute or a source location can be the purpose of the code. A factory cannot supply that information. Keep the lookup in one place and pass the result to the code that needs it. The rule reports reflector creation even at that boundary.

Soda tailors the review to the call directly on the reflector. For example, `getFileName()` can return `false` for an internal class. Check that the caller handles that case before using the path. For `getAttributes()`, check how the code handles no matches or a repeatable attribute.

When a variable holds the reflector, Soda reports the lookup without guessing how later code uses it. A lookup by method name can break after a rename even when all direct calls have changed.

Soda checks resolved native reflector names, including imported aliases. It skips `new ReflectionException()` and application classes such as `App\ReflectionMapper`. Sharing a name prefix does not establish that a class performs reflection. The check does not load project classes or infer the behavior of third-party wrappers.

## Examples

```php
// ❌ The constructed type and its contract are invisible until runtime
final class MetadataHydrator
{
    public function hydrate(string $class): object
    {
        $metadata = new ReflectionClass($class);

        return $metadata->newInstanceWithoutConstructor();
    }
}
```

```php
// ✅ Construct the known type with its required data
$report = new SummaryReport($period, $orders);
```

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Architecture\NoReflection;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new NoReflection(),
    ]);
```

## Related rules

- [no_runtime_contract_probes](no_runtime_contract_probes.md) — flags runtime capability discovery, the reflective reading side of the same problem.
- [no_anonymous_classes](no_anonymous_classes.md) — flags unnamed types, the other construction pattern tools cannot follow.
