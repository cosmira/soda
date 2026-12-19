# max_delegation_depth

📝 Limits consecutive transparent forwarding methods, rather than the size of each individual method.

💼 This rule is enabled in the ✅ `standard` config.

## Why

A forwarding method adds a name to the call path without adding an operation: it neither decides, transforms, nor produces anything. Chains of such methods hide where the real work happens and force readers to hop through several files to understand one call. The rule reports each chain of transparent forwarding methods longer than the limit — and always reports forwarding cycles — and advises removing forwarding steps; moving a call into another method does not simplify the operation.

Soda follows local copies of parameters and returned results. An assignment to `$_SESSION` changes state outside the call and ends the chain.

If two declarations share a type name, Soda cannot choose which implementation
runs. It stops following calls at that type.

A call to a private method from outside its declaring scope can invoke magic
dispatch. Soda stops there instead of following the inaccessible method body.

An inherited method resolves `static::` against the called class. `self::` stays
bound to the declaring class.

Each cycle is reported once. If both `run()` and `resume()` lead into
`first() → second() → first()`, the diagnostic counts the two methods in
the loop and points to one of them.

Reading a property with hooks can run application code before the call.
Soda stops tracing at that read because the getter may perform work
such as checking permissions or constructing the receiver.

A field typed as `self` or `parent` keeps the meaning it had in the class
that declared it or imported it from a trait. A subclass inherits that binding.

An inherited method still reads its declaring class's private field. A child
field with the same name has its own type. Redeclaring a public field can
preserve an inherited getter, so Soda still stops at that read.

Soda treats `$this->{"repo"}->{"save"}()` like `$this->repo->save()`.
A computed method or property name ends the trace.

A constructor with promoted parameters initializes properties before its body runs. That write ends the chain even when the body only calls the parent constructor.

## Examples

```php
// ❌ four transparent hops before real work happens
final class First
{
    public function __construct(private Second $next) {}

    public function run($value)
    {
        // forwards, decides nothing
        return $this->next->send($value);
    }
}

final class Second
{
    public function __construct(private Third $next) {}

    public function send($value)
    {
        return $this->next->write($value);
    }
}

final class Third
{
    public function __construct(private Fourth $next) {}

    public function write($value)
    {
        return $this->next->apply($value);
    }
}

final class Fourth
{
    public function __construct(private Terminal $next) {}

    public function apply($value)
    {
        return $this->next->finish($value);
    }
}

final class Terminal
{
    public function finish($value)
    {
        return trim($value);
    }
}
```

```php
// ✅ an operation or transformation ends the transparent chain
final class Workflow
{
    public function __construct(private Terminal $terminal) {}

    public function run($value)
    {
        authorize($value);

        return $this->terminal->finish(trim($value));
    }
}
```

## Options

- `limit` (default `3`): maximum accepted number of consecutive forwarding methods. The limit must be positive; the check resolves calls through private methods, traits and inheritance, so local indirection cannot hide a chain.

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Structure\MaxDelegationDepth;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new MaxDelegationDepth(3),
    ]);
```

## Related rules

- [no_trivial_delegating_classes](no_trivial_delegating_classes.md) — flags whole classes whose entire surface is forwarding to a single dependency.
- [max_method_length](max_method_length.md) — bounds the size of the methods that such chains split artificially.
- [max_dependencies](max_dependencies.md) — constructor dependency counts often grow alongside forwarding chains.
