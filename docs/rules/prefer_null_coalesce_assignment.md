# prefer_null_coalesce_assignment

📝 Reports fallback assignments that repeat the target on both sides.

💼 This rule is enabled in the ✅ `standard` config.

## Why

`$value = $value ?? $fallback` names the target twice and asks the reader to confirm both spellings agree. The `??=` operator assigns the fallback in one step and evaluates the target once. The rule compares assignments whose right side is a null coalesce whose left operand prints exactly like the assignment target.

In a property setter, the implicit `$value` input inherits the property type. An explicit setter parameter supplies its own type.

Targets evaluated through calls, assignments or increments stay outside the comparison: the merged operator would evaluate them once instead of twice, changing behavior. Dynamic names such as `$$name` and `Record::$$name` can invoke `__toString()` twice. Using `??=` can skip the second conversion.

For static properties, the class and property names must be fixed in the expression, as in `Record::$key`.
Autoloading or evaluating the fallback can change a variable class name before `??=` writes the value.

An array offset qualifies only in the first statement of a callable, on a by-value native `array` parameter with a literal string or integer key. Its fallback must be a named local, a string or integer literal, `true`, `false`, `null`, or a literal array of these values without references or unpacking. Unknown containers, nested offsets and earlier setup stay outside this bounded proof: `ArrayAccess::offsetSet()` observes the write that `??=` can skip.

A property qualifies only when it is an ordinary declared mutable field on `$this`
inside a method of a final class with no parent, traits or magic accessors.
This includes mutable properties promoted in the constructor. Hooked,
readonly and unknown properties stay outside the recommendation: `??=` can skip
an observable write when the current value is non-null. Rebound closures do not
inherit their enclosing method's property proof.

For a by-value parameter, keep the input intact. In `function label(?string $title)`, use `$label = $title ?? 'Draft';` when you need a local fallback. Replacing the assignment with `$title ??= 'Draft';` would still overwrite the input. See [no_reassigned_parameters](no_reassigned_parameters.md).

## Examples

```php
// ❌ the target is spelled twice
$scope = $scope ?? 'web';

// ✅ one operator carries the fallback
$scope ??= 'web';
```

```php
// ❌ a proved native array repeats an inert element target
function defaults(array $cache): void
{
    $cache['limits'] = $cache['limits'] ?? [];
}

// ✅
function defaults(array $cache): void
{
    $cache['limits'] ??= [];
}
```

```php
// ✅ a call on the left side is evaluated for a reason and stays
$value = resolve($value) ?? 'draft';

// ✅ the model's setter may need to observe every assignment
$subscription->type = $subscription->type ?? 'default';
```

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Complexity\PreferNullCoalesceAssignment;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new PreferNullCoalesceAssignment(),
    ]);
```

## Related rules

- [no_chained_assignments](no_chained_assignments.md) — keeps one write per statement.
- [max_consecutive_local_assignments](max_consecutive_local_assignments.md) — caps the preparation runs these fallbacks often pad.
- [useless_variable](useless_variable.md) — removes variables whose fallback is never read.
