# unused_methods

📝 Flags private and protected methods that are never called in the project.

💼 This rule is enabled in the ✅ `standard` config.

## Why

A method that no code calls is dead code: it still has to be read, tested, and kept consistent with the rest of the class, but contributes nothing. The rule analyses method usage across all configured project files, including calls through inheritance and trait composition, and reports private and protected methods that are never invoked. Protected methods that clearly belong to a supertype contract are exempt, as are magic methods. The advice is to delete the method; if it is an intended extension point, express that contract explicitly instead of leaving it as uncallable code.

An arrow function inherits typed receivers from its enclosing scope. A regular closure sees an outer parameter such as `$item` only through `use ($item)`. A local variable of the same name can refer to a different object.

Soda follows direct method calls through local aliases created with `=`, `=&` or `??=`. After `$alias =& $item`, a call to `$alias->save()` keeps `save()` in use. A literal name such as `$alias->{"save"}()` selects only `save()`. Closure parameters with the same name are independent. If the alias escapes, is captured by reference, or the method name is dynamic, Soda keeps all possible targets on that receiver.

A clone keeps the class of its source object. Calls and callback arrays using the clone keep their selected methods in use.

Inside `Base`, an object call such as `$child->save()` uses the private `Base::save()` even when `Child` declares its own method with that name. An explicit `Child::save()` selects the child method.

A call from a sibling class can reach a protected override when an ancestor they share declares the method as protected. Soda keeps both the override and the declaration that grants access.

Calls inside PHP 8.4 property hooks count, including hooks on promoted properties and traits. For example, `get => $this->load();` keeps `load()` in use.

For literal callback arrays, PHP reads the receiver at key `0` and the method at key `1`. Both `[$this, "load"]` and `[1 => "load", 0 => $this]` reference `load()`. An associative array such as `["owner" => $this, "method" => "load"]` does not.

PHP also converts boolean and floating-point keys to integers. A pair such as `[$this, 1]` cannot call a method because the second value must be a string.

For string callbacks, the first positional argument or the named `callback` argument identifies the method. For example, `call_user_func_array(args: [], callback: "Importer::load")` uses `Importer::load()`.

The native `#[\Override]` attribute and its imported aliases mark a protected method as part of an inherited contract. A namespaced attribute such as `#[App\Override]` does not establish that contract.

## Examples

```php
// ❌
class Importer
{
    public function run(): void
    {
        $this->load();
    }

    private function load(): void {}

    private function validate(): void {} // never called
}

// ✅
class Importer
{
    public function run(): void
    {
        $this->load();
    }

    private function load(): void {}
}
```

```php
// ✅ Exempted: PHPUnit lifecycle methods are skipped by default
class ImporterTest extends TestCase
{
    protected function setUp(): void {}
}
```

Calls from any configured project file count as usage, so a method used only from tests inside the configured paths is not reported.

## Trait methods

Soda reports an unused private trait method once, at its declaration. If two
traits import the same method, a call through either path counts. A public
alias also exposes the method, even when another alias is private.

```php
trait SavesOrders
{
    private function save(): void {}
}

class Checkout
{
    use SavesOrders {
        save as public submit;
        save as private backup;
    }
}
```

Here, callers can use `$checkout->submit()`, so Soda keeps `SavesOrders::save()`
out of the report.

## Options

| Argument | Type | Default | Description |
| --- | --- | --- | --- |
| `ignore` | `list<string>` | `[]` | Extra private method names to never flag, merged with the built-in lifecycle exceptions `setUp`, `tearDown`, `setUpBeforeClass`, and `tearDownAfterClass`. |

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Usage\NoUnusedMethods;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new NoUnusedMethods(ignore: ['seedDatabase', 'actingAs']),
    ]);
```

## Related rules

- [no_unused_private_state](no_unused_private_state.md) — flags private properties and constants that are never read.
- [no_unused_parameters](no_unused_parameters.md) — flags parameters that are never used, the signature-level sibling of dead methods.
