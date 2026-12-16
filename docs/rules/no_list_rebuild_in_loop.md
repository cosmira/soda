# no_list_rebuild_in_loop

📝 Reports loops that rebuild a growing local list to append one value.

💼🚫 This rule is not enabled by default. Add it to your `soda.php` config to enable it.

## Why

Each spread copies the entries collected so far. Building a list one item at a
time this way can take quadratic time. Append the new item directly to preserve
the order and keep duplicates.

## Examples

```php
// ❌ Copies every previous identifier on each pass.
$ids = [];
foreach ($orders as $order) {
    $ids = [...$ids, $order->id];
}

// ✅ Appends one identifier.
$ids = [];
foreach ($orders as $order) {
    $ids[] = $order->id;
}
```

## Scope

Soda looks for a local variable initialized with an unkeyed array literal
immediately before a `foreach`, `for`, `while` or `do` loop. Each matching
statement must spread that variable first and add one unkeyed value.
Soda skips other uses of the variable in the loop, including changes in the
loop header. It also skips keyed arrays, references in array literals and
additional spreads.

For example, `[...$ids, ...$batch]` can preserve string keys from `$batch`.
Check those keys before changing how a batch is added. Spreading an array
with gaps also renumbers integer keys.

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Complexity\NoListRebuildInLoop;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([new NoListRebuildInLoop()]);
```
