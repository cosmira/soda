# no_list_rebuild_in_loop

📝 Reports loops that rebuild a growing local list to append values.

💼🚫 This rule is not enabled by default. Add it to your `soda.php` config to enable it.

The rule also checks loops inside closures and property hooks.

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
statement must spread that variable first and add one unkeyed value or a list
returned by a method on `$this`. Soda requires a native `array` return type
and a single `@return list<…>` contract in the method's PHPDoc. The method
must be declared on the calling class, and either the class is `final` or
the method is `final` or `private`. Other tags can follow the return type.

```php
// ❌ Copies previous entries for each group.
$ids = [...$ids, ...$this->idsFor($group)];

// ✅ Append all entries when idsFor returns a list.
array_push($ids, ...$this->idsFor($group));
```

Soda skips loops with a falsy literal condition and iteration over an empty
array or a single explicit item. A spread such as `[...$rows]` can supply
multiple items, so it remains eligible.

When the loop ends with an unconditional exit, Soda looks for a `continue`
after the copy in the same branch that can restart the loop. A `continue`
before the copy followed by a copy and a `break` allows only one copy.

Soda skips other uses of the variable in the loop, including changes in the
loop header. It also skips keyed arrays, references in array literals and
batches with unknown keys. A reference in another function or a closure
parameter with the same name does not share the list. A closure that captures
the list inside the loop counts as another use. Soda also skips lists bound to
a global variable or passed into the function by reference.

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
