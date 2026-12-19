# no_boolean_parameters

📝 Replace boolean parameters that select behavior with named methods or readonly value state.

💼🚫 This rule is **not** enabled by default. Add it to your `soda.php` config to enable it.

## Why

A call like `send(true)` can hide the choice between sending now and queuing a message.
This optional check reports parameters declared as `bool`, `true` or `false`, including nullable and union types, and parameters with a boolean default.
Use [no_mode_parameters](no_mode_parameters.md) to focus on parameters that select distinct operations.

Soda accepts two simple ways to store a value directly.

- A constructor promotes the input to a readonly property or assigns it to a declared readonly property. A readonly class also qualifies. Using the input for another purpose can still trigger the check.
- An instance method accepts one input, writes it unchanged to a property on `$this` or to a fixed string key on that property, then returns `$this`. Passing an input by reference, computing the key, forwarding the input or performing extra work falls outside this exception.

Soda treats `$this->{"enabled"}` and `$this->enabled` as the same property. Property names are case-sensitive. Computed names stay unresolved.

A closure or arrow function can declare its own parameter with the same name. Only a capture of the constructor input counts as another use. Reading the input through `compact('enabled')`, `get_defined_vars()`, `func_get_args()` or the matching `func_get_arg()` position also counts as a use. A snapshot inside a nested function sees its own variables.
Trailing comments do not change a fluent setter.

## Examples

```php
// ✅ The caller supplies the state to store.
final class Panel
{
    private array $options = [];

    public function visible(bool $value): self
    {
        $this->options['visible'] = $value;

        return $this;
    }
}
```

```php
// ❌ The caller cannot see what the flag does
final readonly class Sender
{
    public function send(bool $audit): void {}
}

(new Sender())->send(true);

// ✅ Separate the behaviors
final readonly class Sender
{
    public function send(): void {}

    public function sendWithAudit(): void {}
}
```

```php
// ❌ Promoted boolean state on a mutable class is still a flag
final class Preference
{
    public function __construct(public bool $enabled) {}
}

// ✅ Boolean data inside a readonly value object is accepted
final readonly class Preference
{
    public function __construct(private bool $enabled) {}
}
```

```php
// ❌ Ordinary constructor argument, not recognized readonly state
final readonly class Preference
{
    public function __construct(bool $enabled) {}
}

// ✅ Explicit assignment to a declared readonly property is accepted
final class InheritedPreference
{
    private readonly bool $enabled;

    public function __construct(bool $enabled)
    {
        $this->enabled = $enabled;
    }
}
```

```php
// ❌ Boolean defaults and literal true/false types hide flags too
function dispatch(true $first, $third = false): void {}

// ✅ Non-boolean defaults stay untouched
function paginate(?int $perPage = null): Paginator {}
```

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Architecture\NoBooleanParameters;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new NoBooleanParameters(),
    ]);
```

## Related rules

- [no_mode_parameters](no_mode_parameters.md) — checks whether a parameter selects distinct operations. This includes direct boolean choices in named functions and methods.
- [no_untyped_parameters](no_untyped_parameters.md) — requires a declared type on every parameter.
