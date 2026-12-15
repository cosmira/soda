# prefer_first_class_callable

📝 Forwarding arrows used as callbacks.

💼 This rule is enabled in the ✅ `standard` config.

## Why

When an arrow passes its only parameter unchanged to a private instance
method on `$this`, PHP can create the callback directly from that method.
Check that the consumer invokes the callback positionally. Named invocation
and reflection can observe a change in parameter names or callable identity.

Soda looks at arrows passed as arguments inside instance methods. The target
must be declared in the same class or trait. Both signatures must use the
same type spelling. Defaults, references, variadics, parameter attributes,
named arguments and unpacking are excluded. Methods containing a nested
class are skipped to avoid resolving its receiver against the outer class.

## Examples

```php
class Names
{
    private function clean(string $value): string
    {
        return trim($value);
    }

    public function normalize(array $names): array
    {
        // ❌ The arrow only forwards the name.
        return array_map(fn (string $name): string => $this->clean($name), $names);
    }
}
```

Replace the return statement in `normalize()` with the following call.

```php
// ✅ array_map passes each name by position.
return array_map($this->clean(...), $names);
```

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Usage\PreferFirstClassCallable;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([new PreferFirstClassCallable()]);
```

## Related rules

- [no_trivial_delegating_classes](no_trivial_delegating_classes.md)
