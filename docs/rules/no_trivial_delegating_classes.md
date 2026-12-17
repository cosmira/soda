# no_trivial_delegating_classes

📝 Reports behavior-free classes that only pass their operations through to one dependency.

💼 This rule is enabled in the ✅ `standard` config.

## Why

A class that forwards unchanged arguments to one collaborator adds a name to the call path without adding a concept. Every operation must be mirrored, hiding where the work happens. The rule reports concrete composed classes that extend a parent or use traits. Every operation must delegate to one property, and the constructor must only wire that dependency. Call the collaborator directly when the wrapper adds no concept. Preserve genuine adapters and boundaries; adding an interface alone does not simplify the call path.

When several declarations share a parent or trait name, Soda cannot prove which implementation the wrapper uses. It skips that composition.

Several traits can require the same abstract method. Soda checks the concrete implementation even when a separate `use` statement supplies it. Two conflicting implementations still prevent a finding.

Soda recognizes direct wiring such as `$this->next = $repository` when `$repository` is a constructor parameter. A dynamic variable such as `$$key` selects a dependency at runtime, so the class does more than forward calls. This applies to plain classes, inherited constructors and traits.

Soda treats `$this->{"next"}` and `$this->next` as the same property. Property names are case-sensitive. Computed names stay unresolved.

A method that stores a parameter or a result in `$_SESSION` has an observable side effect. Only local copies with a known source qualify as simple forwarding.

Soda treats `$this->{"repo"}->{"save"}()` like `$this->repo->save()`.
A computed method or property name ends the trace.

The dependency must be an instance property without hooks. A setter can transform the dependency during construction, and a getter can run code on every call.

## Examples

```php
// ❌ the class only forwards to one dependency
final class OrderSaver
{
    public function __construct(private OrderRepository $repository) {}

    public function save(Order $order): void
    {
        $this->repository->save($order);
    }
}
```

```php
// ✅ the method adds a policy decision of its own
final class OrderSaver
{
    public function __construct(private OrderRepository $repository) {}

    public function save(Order $order): void
    {
        if ($order->isValid()) {
            $this->repository->save($order);
        }
    }
}
```

```php
// ✅ an adapter transforms an argument, so it owns behavior
final class OrderSaver
{
    public function __construct(private OrderRepository $repository) {}

    public function save(Order $order): void
    {
        $this->repository->save($order->normalized());
    }
}
```

## Options

- `contracts` (default `[]`): list of qualified boundary class or interface names that must remain available unchanged; matching classes are exempt regardless of case. Source markers alone never exempt a class.

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Structure\NoTrivialDelegatingClasses;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new NoTrivialDelegatingClasses(),
    ]);
```

## Related rules

- [max_delegation_depth](max_delegation_depth.md) — bounds chains of transparent forwarding methods, including cross-class ones.
- [no_trivial_factories](no_trivial_factories.md) — flags methods that only forward their parameters into a `new` expression.
- [max_dependencies](max_dependencies.md) — bounds the constructor wiring that trivial wrappers add to.

