# no_trivial_factories

📝 Reports methods whose only work is constructing an object and forwarding all parameters unchanged.

💼 This rule is enabled in the ✅ `standard` config.

## Why

A factory that only forwards arguments adds another name for an existing
constructor. Consider direct construction when the method adds no creation logic
or published extension contract. Preserve argument names and type contracts.

A call such as `static::{"PRODUCT"}()` preserves the same override point as `static::product()`. Inside an instance method, `$this::product()` also selects the implementation on the runtime class. A reference such as `$this::product(...)` creates a callable without invoking it.

## Examples

```php
// ❌ the method adds nothing to the constructor call
final class ReceiptFactory
{
    public function create(int $amount, string $currency): Receipt
    {
        return new Receipt($amount, $currency);
    }
}

$receipt = $factory->create(1000, 'EUR');
```

```php
// ✅ the caller constructs the object directly
final class Checkout
{
    public function complete(Cart $cart): Receipt
    {
        $receipt = new Receipt($cart->amount(), $cart->currency());
        $this->repository->save($receipt);

        return $receipt;
    }
}
```

```php
// ✅ accepted: the method transforms input before construction
final class ReceiptFactory
{
    public function create(int $amount, string $currency): Receipt
    {
        return new Receipt($amount * 100, strtoupper($currency));
    }
}
```

## Scope and exceptions

Local copies preserve the original parameter value even after reassignment.
A write to a superglobal such as `$_SESSION` changes external state. A read
from an unbound local can emit a warning. Neither is transparent forwarding.
A trailing comment does not change the result.

Observed virtual dispatch preserves a creation hook: another method calls the
factory through `$this` or `static`, and a descendant can replace its behavior.
Creating a callable or partially applying a method does not count as a call.
When a variable selects the method, its assignment must reach the call.
A trait's methods can also be replaced by its consuming class, including calls
through `self`. Inlining construction would bypass that dispatch. These hooks
are recognized from declarations and call sites, without relying on factory names.

An actual call through an unchanged native class parameter can also establish a
creation hook across analyzed files. The initial call must resolve to an open
public instance method; its arguments must preserve the receiver binding. Callable
references, partial applications, untyped receivers and a factory name alone
do not establish this contract.

Final classes and final methods in ordinary classes close this extension point.
Ordinary private instance methods and fixed `self::` calls in classes do not
establish virtual dispatch. The same limits apply when a variable selects
a method. Soda checks each matching declaration separately. Late-static lookup can select a descendant's
same-named method even when the original declaration is private.

A unique parent, interface or trait in the analyzed files can establish a
contract even without an autoload mapping. Duplicate declarations in other
files cannot establish one. A nullsafe call on a non-nullable factory input
dispatches just like an ordinary call.

Package-local parent and trait declarations are located through the closest
`composer.json` PSR-4 mappings, including development mappings. An installed
`vendor` directory is optional. Installed dependency metadata still supplies
external contracts. Invalid Composer JSON or malformed PSR-4 mappings stop
analysis with the file path and reason. A valid manifest without a matching
namespace leaves the parent unresolved. Only declarations with the expected qualified name are used;
autoload scripts and source files are parsed as data and never executed.

An enclosing Composer manifest can also supply source roots when its `replace`
map explicitly names the closest nested package. This preserves hooks shared by
bundled components; an unrelated outer project or a mere `require` entry does
not establish that source relationship. Selector assignments after a call do not
invalidate the earlier dispatch; multiple preceding assignments remain ambiguous.

## Options

- `contracts` (default `[]`): list of qualified `Class::method` names whose published factory API must remain available; matching methods are exempt regardless of case. Framework-recognized creation hooks are exempt automatically.

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Structure\NoTrivialFactories;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new NoTrivialFactories(),
    ]);
```

## Related rules

- [no_trivial_delegating_classes](no_trivial_delegating_classes.md) — flags whole classes that only forward operations to a single dependency.
- [max_arguments](max_arguments.md) — bounds the parameter lists that transparent factories mirror.

