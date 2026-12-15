# no_renamed_parameters

📝 Reports parameter names that change when a method overrides a parent or implements an interface.

💼🚫 This rule is not enabled by default. Add it to your `soda.php` config to enable it.

## Why

PHP accepts an implementation with a different parameter name. A named call
uses the spelling declared by the implementation selected at runtime.

```php
interface Store
{
    public function save(string $file): void;
}

function export(Store $store): void
{
    $store->save(file: 'orders.csv');
}
```

## Examples

```php
// ❌ export() fails with “Unknown named parameter $file”.
final class LocalStore implements Store
{
    public function save(string $path): void
    {
        touch($path);
    }
}

// ✅ The named call works.
final class DiskStore implements Store
{
    public function save(string $file): void
    {
        touch($file);
    }
}
```

Check callers that use the concrete class before renaming a published parameter.
Positional calls keep their meaning.

## Analysis boundaries

Soda compares parameter names by position and case, following each class or
interface path to the nearest declaration. It also reads reachable Composer
sources without executing them. For built-in classes and interfaces, Soda
uses the signatures available in the PHP process running the check. It never
autoloads application classes to discover parameter names. Each finding points to the overriding parameter.

Private methods, variadic slots, additional parameters and concrete parent
constructors are skipped. Interface and abstract constructors can impose a
contract. The rule skips ambiguous owners and positions with conflicting
inherited names. For a method imported from a project trait, Soda follows nested
uses, aliases and precedence rules. It reports the original trait parameter
once, even when several classes use the implementation. If those classes
require different names for the same position, Soda skips that position.
Missing external contracts are not inferred.

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Usage\NoRenamedParameters;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new NoRenamedParameters,
    ]);
```

## Related rules

- [no_reassigned_parameters](no_reassigned_parameters.md) checks writes to parameters inside a method.
