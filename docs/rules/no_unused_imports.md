# no_unused_imports

📝 Unused class, namespace, function and constant imports.

💼 This rule is enabled in the ✅ `standard` config.

## Why

Unused imports suggest dependencies that the file no longer has. Soda checks each
member of a group separately and reports the line of the unused member.

## Examples

```php
namespace App;

use Domain\{
    Order as Purchase,
    Receipt, // ❌ Unused
    function format,
    const CURRENCY
};

/** @param list<Purchase> $orders */
function summarize(array $orders): string
{
    return format(count($orders), CURRENCY);
}
```

```php
// ✅ Keep the alias used in PHPDoc and both names used by the function.
use Domain\{Order as Purchase, function format, const CURRENCY};
```

## Analysis boundaries

Each namespace block has its own imports. An alias starts at its declaration.
A qualified name such as `Billing\format()` uses the namespace alias `Billing`.
A fully qualified call such as `\Billing\format()` bypasses imports.

Class and function names ignore case. Constants preserve it. String literals,
ordinary comments and method names do not count as references. Soda conservatively
keeps type names found in PHPDoc tags, including annotations and multiline types.
Email addresses and array shape keys do not count as type references.
In `@return array{Check: Result}`, only `Result` can use a class import.
In `@return "Check"|Result`, `"Check"` is a string literal. Custom annotations such as
`@Relation(targetEntity="Check")` can still refer to the imported class.
In `@see Soda::configure()`, only `Soda` can refer to an imported class.
It can keep an unnecessary import if a tag description mentions its name.

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Usage\NoUnusedImports;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new NoUnusedImports(),
    ]);
```

## Related rules

- [no_unused_parameters](no_unused_parameters.md) checks parameter usage.
