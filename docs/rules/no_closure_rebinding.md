# no_closure_rebinding

📝 Forbid `Closure::bind()` and `bindTo()`; pass an explicit collaborator instead of changing a closure scope at runtime.

💼 This rule is enabled in the ✅ `standard` config.

## Why

Rebinding a closure changes which object and class scope its `$this` refers to after the closure was written. That bypasses the visible scope and ownership model: code that never mentions a class can reach into its private state. The rule reports `Closure::bind(...)` static calls and `$closure->bindTo(...)` method calls, and advises passing an explicit collaborator contract instead.

Soda also reports `->call($owner)` on a closure literal, an arrow function, a first-class callable or the result of `Closure::fromCallable()`. A method named `call` on an unknown service is left alone. Nullsafe calls and literal method names such as `$callback->{"bindTo"}($owner)` follow the same rules. Taking a reference such as `Closure::bind(...)` does not invoke it.

## Examples

```php
// ❌
final class EncapsulatedPolicyAdapter
{
    public function prepare(): string
    {
        $policy = Closure::bind(static fn (): string => 'working', null);

        return $policy instanceof Closure ? 'bound' : 'missing';
    }
}

// ✅ Pass the collaborator explicitly
final class PolicyAdapter
{
    public function prepare(Policy $policy): string
    {
        return $policy->apply();
    }
}
```

```php
// ❌
$bound = $policy->bindTo($target);

// ✅ Declare the dependency in the signature instead
function prepare(Policy $policy, Target $target): string
{
    return $policy->applyTo($target);
}
```

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Architecture\NoClosureRebinding;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new NoClosureRebinding(),
    ]);
```

## Related rules

- [no_dynamic_invocation](no_dynamic_invocation.md) — flags runtime-selected callables, the call-side counterpart of runtime scope changes.
- [no_runtime_code_evaluation](no_runtime_code_evaluation.md) — flags `eval`, the most extreme form of manufacturing behavior at runtime.
