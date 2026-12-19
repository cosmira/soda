# no_unused_private_state

📝 Reports unread private properties and constants, including composed trait state.

💼 This rule is enabled in the ✅ `standard` config.

## Why

A private field that only receives writes can hide a missing read. A constant with no readers can leave an obsolete option in the code. Check how the class uses the value before removing it.

Soda skips duplicate class declarations and treats duplicate traits as unresolved. This keeps fields and readers from different implementations separate.

A literal such as `$this->{"id"}` counts as a read of `id` alone. A variable name such as `$this->{$field}` can refer to any instance property. A computed static access covers only static properties.

PHP also accepts an object before `::`. Soda counts reads such as `$this::TOKEN` and `$peer::$shared` when it can identify the object as an instance of the declaring class.

An intersection identifies the declaring class when it requires that class. In a union,
every non-null alternative must identify the declaring class.

Cloning a known instance preserves its class for subsequent private member reads.

Casting a known instance of the declaring class to an array reads its instance properties. Static properties and constants are outside the resulting array.

For a partial scan, Soda reads missing traits from unambiguous Composer sources without executing them. Files declaring a different qualified name do not count as matches. If a candidate cannot be parsed, analysis stops and identifies the file. Soda reports only declarations in the scan. If a trait cannot be resolved, check it for reads before removing the member.

The rule composes each class with its traits; a trait member belongs to every class using that trait. It reports private properties or constants with no read anywhere in the composed surface. Public and protected state is exempt because external code may read it. Ordinary writes, including array element writes, do not protect a field. Reads and explicit releases do: assigning `null` or unsetting a slot releases the previous value and can end a resource or allocation lifetime.

A field used as the key or value target of a `foreach` loop only receives a write.
The same applies to targets inside `list()` or `[]` destructuring, including nested
targets. A field used to select a key or supply the iterable is read.

```php
// Writes only
[$this->value] = $row;
foreach ($rows as $this->value) {}

// Reads
[$this->key => $value] = $row;
foreach ($this->rows as $row) {}
```

## Examples

```php
// ❌
class Worker
{
    private const MARKER = 1;
    private int $count;

    public function __construct(private string $unused) {}

    public function reset(): void
    {
        $this->count = 0;
    }
}

// ✅
class Worker
{
    private int $count;

    public function __construct(string $name)
    {
        $this->count = strlen($name);
    }

    public function total(): int
    {
        return $this->count;
    }
}
```

```php
// ✅ Accepted: the field is read in the composed trait surface
trait Values
{
    private int $stored;

    public function value(): int
    {
        return $this->stored;
    }
}

class Record
{
    use Values;

    private int $value;

    public function stored(): int
    {
        return $this->value;
    }
}
```

Method attributes and parameter defaults can read private constants. For example, `run(int $limit = self::LIMIT)` uses `LIMIT` even if the body never mentions it.

The rule tracks reads through a `$this` alias. It also recognizes a local static factory with a declared return type of the same class. For example, `$store = self::instance()` followed by `isset($store->items[$key])` reads `items` when `instance()` returns `self`. A nested or anonymous class cannot read the outer class's private state. A read from an unrelated receiver, such as `$other->value` on a foreign type, does not protect the field.

Storage released by a later callback remains meaningful even without a value read.
For example, an emergency memory reserve can hold a generated string until a
shutdown callback assigns `null` before reporting an allocation failure. This
uses the storage lifetime; a scalar overwrite such as `$this->count = 0` remains
a write without a read.

Before deleting a field, check whether it holds references or reserves memory. A callback that frees a reserve by writing an empty string can still trigger this rule.

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Usage\NoUnusedPrivateState;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new NoUnusedPrivateState(),
    ]);
```

## Related rules

- [unused_methods](unused_methods.md) — the method-level counterpart: private and protected methods that are never called.
- [no_unused_parameters](no_unused_parameters.md) — flags inputs of a callable that are never read, the parameter-level sibling of unread state.
