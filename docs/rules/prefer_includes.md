# prefer_includes

📝 Reports strpos comparisons that ask the substring question.

💼 This rule is enabled in the ✅ `standard` config.

## Why

Use `str_contains($text, $seed)` for `strpos($text, $seed) !== false`. Use `!str_contains($text, $seed)` for `=== false`. Soda accepts either operand order.

A loose comparison treats position zero like a missing match. For example, `strpos('abc', 'a') != false` returns false even though the text contains `a`. Decide whether position zero should count before changing this code.

The same risk applies to `mb_strpos($text, $seed) == false`. Use a strict comparison if a match at the start counts. Keep the multibyte search to preserve its encoding.

Soda checks searches with an omitted offset or a literal zero. It skips other offsets and unpacked arguments because they can change the search range.

If the same file declares a namespace function named `strpos` or `mb_strpos`,
Soda skips unqualified calls even when the declaration is conditional.
Explicit global calls and imports of the native functions are still checked.

## Examples

```php
// ❌ a sentinel comparison
if (strpos($template, '{{total}}') !== false) {
    $template = $this->fill($template);
}

// ✅ the question reads as a question
if (str_contains($template, '{{total}}')) {
    $template = $this->fill($template);
}
```

```php
// ✅ position still matters here and stays
if (strpos($line, 'ERROR') === 0) {
    $this->report($line);
}
```

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Usage\PreferIncludes;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new PreferIncludes(),
    ]);
```

## Related rules

- [prefer_string_starts_ends_with](prefer_string_starts_ends_with.md) — applies the same question shape to prefixes and suffixes.
- [no_repeated_string_literals](no_repeated_string_literals.md) — names the searched value when it repeats across calls.
