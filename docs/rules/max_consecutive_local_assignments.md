# max_consecutive_local_assignments

📝 Limits the number of consecutive first assignments to new local variables in the direct body of a callable.

💼 This rule is enabled in the ✅ `standard` config.

## Why

A long sequence of assignments makes the reader remember several values at once. Look for a calculation whose name would explain why those values belong together.

The implicit `$value` in a property setter is an input. Assigning to it ends a run of new local bindings.

Soda checks each run of first assignments in the direct body of a callable, including runs after a guard. A statement that does something else ends the run. Assignments inside a nested branch do not extend it. A name already used in that scope cannot start another first assignment. For example, `fn () => $total` captures the outer variable, while `fn ($total) => $total` uses its own parameter. Each excessive run produces one report at its first assignment.

## Examples

```php
// ❌ nine initial local bindings in a row
function report(): array
{
    $width = measure();
    $height = measure();
    $depth = measure();
    $area = $width * $height;
    $volume = $area * $depth;
    $weight = estimate($volume);
    $cost = price($weight);
    $tax = tax($cost);
    $total = $cost + $tax;

    return compact('total');
}

// ✅ name the preparation as one calculation
function report(): array
{
    $invoice = buildInvoice();

    return ['total' => $invoice->total()];
}
```

## Options

- `limit` (default `8`): inclusive maximum run length of consecutive initial local assignments. Parameter reads, re-assignments of existing variables, compound updates, destructuring, references and assignments inside nested blocks break the run. `0` rejects any initial local binding.

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Complexity\MaxConsecutiveLocalAssignments;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new MaxConsecutiveLocalAssignments(8),
    ]);
```

## Related rules

- [max_statements_per_callable](max_statements_per_callable.md) — bounds the total statement count of a callable, of which preparation sequences are one part.
- [no_chained_assignments](no_chained_assignments.md) — forbids packing several assignments into one expression instead of a readable sequence.
