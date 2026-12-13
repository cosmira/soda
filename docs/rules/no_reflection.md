# no_reflection

📝 Replace reflective construction with explicit factories, mapping, or framework conventions.

💼 This rule is enabled in the ✅ `standard` config.

## Why

Constructing an object through `ReflectionClass` can bypass its constructor. Prefer an explicit factory when the caller knows which type to create.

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
// ✅ An explicit factory names the constructed type and its requirements
final class ReportFactory
{
    public function create(string $kind): Report
    {
        return match ($kind) {
            'summary' => new SummaryReport,
            'detail' => new DetailReport,
        };
    }
}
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
