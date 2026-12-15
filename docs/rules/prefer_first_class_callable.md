# prefer_first_class_callable

📝 Forwarding arrows used as callbacks.

💼 This rule is enabled in the ✅ `standard` config.

## Why

When an arrow passes its only parameter unchanged to a method, PHP can create
the callback directly. Check that the consumer calls it positionally. Named
invocation and reflection can observe changes to parameter names or callable
identity. A first-class callable also resolves the target when the callback is
created, so check the timing of autoloading if the callback may never run.

Soda checks arrows passed as arguments. It recognizes three forms.

- `$this->method($value)` requires a private instance method in the same class or trait.
- `self::method($value)` requires a concrete static method declared in that scope.
- `Filter::method($value)` requires a public static method declared directly in a
  single unconditional class in the analyzed files. Soda resolves imports in both
  files and keeps the caller's alias in the suggestion.

Local signatures must use the same type spelling. Across named classes, Soda
compares resolved class names, built-in types and missing types. It skips relative,
nullable and compound types in that comparison. Defaults, references, variadics,
parameter attributes, named forwarding, unpacking and late-bound targets such as
`static::method` are excluded. A nested closure cannot establish the enclosing
method's local receiver.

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

A callback can also refer to a public static method in another analyzed file.

```php
use Domain\Product;
use Domain\Stock as Inventory;

// ❌ Inventory::available accepts Product and returns bool.
$available = array_filter($items, static fn (Product $item): bool => Inventory::available($item));

// ✅ Preserve the import alias.
$available = array_filter($items, Inventory::available(...));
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
