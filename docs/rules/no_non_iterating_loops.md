# no_non_iterating_loops

📝 Loops that always exit on the first pass.

💼 This rule is enabled in the ✅ `standard` config.

## Why

A loop suggests that processing can reach another item. An unconditional
`return`, `break`, `throw` or `exit` at the end of the body rules that out. A final
`if` also qualifies when every branch exits, including the else branch.

Soda checks `foreach`, `for`, `while` and `do-while`. It skips explicit
`do ... while (false)` blocks and bodies containing `continue` or `goto`, even in nested scopes.
Preserve the empty case, keys and side effects when simplifying. Index zero
works for a list. A generator or keyed array can require a different approach.

## Examples

```php
// ❌ The first iteration always returns.
function firstName(array $names): ?string
{
    foreach ($names as $name) {
        return $name;
    }

    return null;
}
```

```php
// ✅ For a list of strings, read the first element directly.
function firstName(array $names): ?string
{
    return $names[0] ?? null;
}
```

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Complexity\NoNonIteratingLoops;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([new NoNonIteratingLoops()]);
```

## Related rules

- [prefer_continue](prefer_continue.md)
