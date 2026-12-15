# prefer_string_starts_ends_with

📝 Reports substr comparisons that ask the prefix or suffix question.

💼 This rule is enabled in the ✅ `standard` config.

## Why

Use `str_starts_with($text, 'sku')` for `substr($text, 0, 3) === 'sku'`. Use `str_ends_with($path, '.php')` for `substr($path, -4) === '.php'`. Negate the result for an inequality.

The slice must match the literal's byte length. For example, `substr('abcdef', -4, 2)` returns `cd`. The string ends in `ef`, so a suffix test would change the result.

Soda skips same-file namespace overrides of the native function, loose comparisons with numeric strings, named or unpacked arguments, dynamic lengths and `mb_substr()`. Keep encoding choices explicit when working with multibyte strings.

## Examples

```php
// ❌ a cut that only serves the comparison
if (substr($reference, 0, 4) === 'INV-') {
    $this->routeInvoice($reference);
}

// ✅ the question reads as a question
if (str_starts_with($reference, 'INV-')) {
    $this->routeInvoice($reference);
}
```

```php
// ❌ the suffix is cut by hand
if (substr($path, -4) === '.php') {
    $this->parse($path);
}

// ✅ one call carries the intent
if (str_ends_with($path, '.php')) {
    $this->parse($path);
}
```

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Usage\PreferStringStartsEndsWith;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new PreferStringStartsEndsWith(),
    ]);
```

## Related rules

- [prefer_includes](prefer_includes.md) — applies the same question shape to substring membership.
- [no_numeric_array_index](no_numeric_array_index.md) — keeps positional access from hiding named questions elsewhere.
