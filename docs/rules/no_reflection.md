# no_reflection

📝 Prefer factories for known types and isolate runtime metadata discovery.

💼 This rule is enabled in the ✅ `standard` config.

## Why

Constructing an object through `ReflectionClass` can bypass its constructor. Prefer an explicit factory when the caller knows which type to create.

Reading an attribute or a source location can be the purpose of the code. A factory cannot supply that information. Keep the lookup in one place and pass the result to the code that needs it. The rule reports reflector creation even at that boundary.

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
