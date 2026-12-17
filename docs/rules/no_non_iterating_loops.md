# no_non_iterating_loops

📝 Loops that always exit on the first pass.

💼 This rule is enabled in the ✅ `standard` config.

## Why

A loop suggests that processing can reach another item. An unconditional
`return`, `break`, `throw` or `exit` at the end of the body rules that out. A final
`if` also qualifies when every branch exits, including the else branch.
The same applies when every arm of a `match` or both sides of a ternary
throw or exit.

Soda checks `foreach`, `for`, `while` and `do-while`. It skips explicit
`do ... while` blocks with a falsy literal condition such as `false`, `0` or `"0"`,
as well as loops with outward jumps or `goto`.
A `continue` inside a nested loop only prevents a finding for the outer loop
when it can restart that loop. PHP counts `switch` as a level in `continue 2`.
Jumps inside a closure or another function belong to that callable.
Trailing comments and empty statements do not change the result.
A `foreach` whose only statement is `break;`, `break 1;`, `return true;` or `return false;`
can start a generator or check for the first item. Soda accepts these forms.
Preserve the empty case, keys and side effects when simplifying. Index zero
works for a list. A generator or keyed array can require a different approach.

If a counted loop exits before its update expression, check whether a retry
was intended. A return from the try block and a throw from every catch leave
no path to the next attempt. An unconditional throw in `finally` also ends
the loop. Soda leaves a possible retry alone when a catch can continue the loop.
When a loop returns the first value, keeping foreach can be appropriate
for lazy iterables. Replacing it with a list lookup may change how null values
and empty inputs are handled.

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

```php
// ✅ Check for results without consuming the entire iterator.
function hasResults(iterable $results): bool
{
    foreach ($results as $result) {
        return true;
    }

    return false;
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
