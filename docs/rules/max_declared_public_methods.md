# max_declared_public_methods

Limits the number of public methods declared in each class or trait.
Add this optional rule to `soda.php` to enable it.

## Why

A class can inherit a large public API and declare only a few methods.
Use this rule to limit the public methods you maintain in each declaration.
Overrides and abstract public methods count. Inherited methods, trait imports
and their aliases do not count.

## Examples

With a limit of one, `Invoice` exceeds the limit by declaring two public methods.

```php
class Invoice
{
    public function total(): int { return 100; }
    public function currency(): string { return 'EUR'; }
}
```

`Receipt` passes with one public method of its own.

```php
class Receipt extends Invoice
{
    public function print(): void {}
}
```

## Options

Pass the maximum number of public methods as `limit`. A non-positive limit disables the rule.

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Structure\MaxDeclaredPublicMethods;

return Soda::configure()
    ->withPaths([__DIR__.'/src'])
    ->with([new MaxDeclaredPublicMethods(20)]);
```

## Related rules

- [max_public_methods](max_public_methods.md) includes methods from parents and traits.
- [max_methods_per_class](max_methods_per_class.md) counts declarations of every visibility.
