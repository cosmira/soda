# no_repeated_compound_conditions

📝 Reports the same compound condition repeated across several methods of a class.

💼 This rule is enabled in the ✅ `standard` config.

## Why

When three or more methods of a class test the same compound condition over its properties — for example `$this->active && ! $this->suspended` — the decision has no name, so every future change must find and update all copies. Soda compares expressions that combine property reads with boolean operators. It includes methods from known parents and traits when the reads resolve to the same properties. A trait method and its aliases count once. The report lists every matching line in each method.

Soda treats `&&` and `and`, and `||` and `or`, as equivalent when PHP parses
them with the same grouping. Different operator precedence can produce different
conditions. `$this->paused` and `$this->{'paused'}` also refer to the same
property when that name resolves to a declared field.

Inside a namespace, `FLAG` can refer to a local constant while `\FLAG` always refers to the global one. Soda keeps these lookups separate without evaluating either constant.

A parent method can read its own private property on a child instance.
A child method cannot use that same private property. Soda keeps these
reads separate even when both methods use the same property name.

Soda follows a local assignment into the immediately following condition,
including a string used as the name of a declared property.
For example, after `$ready = $this->active && !$this->paused;`, Soda recognizes the decision
in `$label = $ready ? 'open' : 'closed';`. Copying `$label` does not repeat the decision.
It stops when a loop body, initializer, update expression or earlier condition can change state before a test.
For example, in `$ready = $this->active && !$this->paused; do { $ready = poll(); } while ($ready);`,
the loop tests the result of `poll()`.

Extract a named predicate when the repeated conditions express the same decision; reevaluate it at each use and do not cache mutable state.

## Examples

```php
// ❌ one decision copied into three methods
final class Subscription
{
    private bool $active;
    private bool $suspended;

    public function invoice(): void
    {
        if ($this->active && ! $this->suspended) { /* ... */ }
    }

    public function renew(): void
    {
        if ($this->active && ! $this->suspended) { /* ... */ }
    }

    public function cancel(): void
    {
        if ($this->active && ! $this->suspended) { /* ... */ }
    }
}

// ✅ the decision gets one named owner
final class Subscription
{
    private bool $active;
    private bool $suspended;

    /**
     * Only active subscriptions in good standing can change.
     */
    private function isUsable(): bool
    {
        return $this->active && ! $this->suspended;
    }

    public function invoice(): void
    {
        if ($this->isUsable()) { /* ... */ }
    }

    public function renew(): void
    {
        if ($this->isUsable()) { /* ... */ }
    }

    public function cancel(): void
    {
        if ($this->isUsable()) { /* ... */ }
    }
}
```

## Options

- `minMethods` (default `3`): minimum number of distinct methods that must share one condition fingerprint for a finding. Must be at least `2`.

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Complexity\NoRepeatedCompoundConditions;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new NoRepeatedCompoundConditions(3),
    ]);
```

## Related rules

- [max_boolean_conditions](max_boolean_conditions.md) — bounds the operand count of a single condition.
- [no_complex_control_conditions](no_complex_control_conditions.md) — keeps each individual condition readable.
- [repeated_owner_concern](repeated_owner_concern.md) — detects the broader pattern of duplicated owner behavior across methods.
