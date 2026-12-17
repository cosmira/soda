# no_mode_parameters

📝 Reports parameters whose value selects between distinct operations inside a callable.

💼 This rule is enabled in the ✅ `standard` config.

## Why

A caller reading `deliver($message, true)` has to open the method to learn what happens. Separate names such as `send($message)` and `enqueue($message)` make the choice visible at the call site.

Inside a namespace, `FLAG` can refer to a local constant while `\FLAG` always refers to the global one. Soda keeps these lookups separate without evaluating either constant.

Soda reports each parameter once and lists the lines where it selects distinct operations. It checks literal alternatives in `switch`, `match` and equality tests. A two-way `if/else` or ternary can use `==`, `===`, `!=` or `!==` with the literal on either side. For example, `$mode !== "new" ? update() : create()` selects two operations. In an `elseif` chain, only equality tests on the same variable establish separate alternatives.

A `null` check alone often supplies a default for an optional input. For example, `null !== $tag ? $definition->getTag($tag) : $definition->getTags()` passes. A branch that performs several operations, such as binding and validating an input, still warrants review. A `match` with a `null` arm still counts when two other values select different operations.

Choosing between two callable references or partial applications selects data.
For example, `$queued ? enqueue(?) : send(?)` creates a callable without invoking either operation.

A `for` initializer and the first condition of a `for` or `while` loop can replace a flag even when the body never runs. The update runs after the body and can carry a copy into the next iteration.

A foreach key or value, a caught exception and a destructured variable can replace a flag. An earlier copy can still select an operation. After a loop, Soda also considers the path where the iterable was empty.

Check who makes the decision. A caller that knows whether to send or enqueue a message can use the matching method directly. A connection factory that reads a driver name from configuration should own that choice. Moving its dispatch to each caller would duplicate the decision. Soda sees different operations in both cases and leaves this distinction to the reviewer.

### Who owns the signature?

A stream may have to implement `seek($offset, $whence)`. Its callers expect the same method for absolute and relative positions. If the interface fixes those two parameters, Soda leaves them alone. A third parameter such as `$flush` still gets checked.

Soda compares positions, so renaming an inherited parameter cannot turn it into a new flag. It follows known parent classes, interfaces and trait aliases across the analyzed files. It also reads declarations it can locate through installed Composer metadata. Missing declarations cannot prove a contract. PHP fixes the inputs to magic methods such as `__call` and to [registered stream hooks](max_arguments.md).

In Laravel Prompts, `$this->on('key', fn ($key) => ...)` stores a listener. The event dispatcher supplies the key later. Soda recognizes both `->on()` and `?->on()` with these two arguments in methods under `Laravel\Prompts`. A literal method name such as `$this->{"on"}('key', fn ($key) => handle($key))` also works. Named arguments work in either order, as in `on(callback: fn ($key) => handle($key), event: 'key')`. Soda still checks additional callback parameters. A router can use the same method name to call a handler with an explicit choice, so Soda still checks ordinary `on()` calls.

### Boolean flags

For a named function or method with a parameter declared as `bool`, Soda also checks a direct choice such as `$queued ? enqueue($message) : send($message)`. It follows direct aliases and negation, including `$now = ! $queued`. Negating a string tests whether it is truthy and does not turn it into a declared flag. A variadic parameter such as `bool ...$flags` receives an array. Testing whether that array is empty does not select on one boolean flag. Each side must call or return one identifiable operation. An `if` needs an `else` and one executable statement per branch. A trailing comment after either operation does not change the choice.

A handler that returns from a `catch` cannot carry the old flag into later statements. If it continues, the operation that failed may have left the original flag in place. A `break` ends a loop or switch and keeps the value assigned before it.

Two different method names on a nullable receiver still express a choice. For example, `$later ? $service?->enqueue() : $service?->send()` selects two actions when the service exists. Changing only `->` to `?->` does not identify a different action. A literal method name such as `$service->{"send"}()` identifies the same action as `$service->send()`. Computed names are skipped.

A guard with one exit, two calls to `send()` with different arguments and a choice between callable references all pass this check. Soda skips this direct flag check for closures and arrow functions because their caller may define the signature.

### Parameterized tests

PHPUnit supplies scenario data to a parameterized test. Keep the scenarios together when they verify the same contract. Soda recognizes public test methods with the PHPUnit attributes `DataProvider`, `DataProviderExternal`, `TestWith`, or `TestWithJson`. The method name must start with `test` or carry the PHPUnit `Test` attribute. Imports and aliases work. A custom attribute with the same short name does not qualify.

```php
#[\PHPUnit\Framework\Attributes\DataProvider('routes')]
public function testDelivery(bool $queued): void
{
    $receipt = $queued ? $this->queue() : $this->send();

    $this->assertSame('accepted', $receipt->status);
}
```

Only the direct boolean flag check is skipped. Explicit dispatch on literal values still counts. For example, a test that polls one operation for completion and checks a cookie for another may deserve two scenarios. Soda still checks helper methods and nested functions independently. It does not skip a whole directory or infer a provider from a docblock.

A Laravel Prompts key listener can use positional or named arguments. A positional argument after a named one cannot establish the key listener contract.

## Examples

```php
// ❌ The caller must remember what true means
function deliver(Message $message, bool $queued): Receipt
{
    return $queued ? $message->enqueue() : $message->send();
}

$receipt = deliver($message, true);

// ✅ The caller already knows which operation it needs
$receipt = $message->enqueue();
```

```php
// ✅ Accepted: the selector picks data, not distinct operations
return match ($locale) {
    'en' => 'Hello',
    'fr' => 'Bonjour',
};
```

Throwing an exception for an unsupported value only validates the selector. Formatting its message with `\sprintf()` adds no operation. Choosing which exception to throw with `throw match (...)` or a ternary also explains a failure. Calls inside the format arguments, calls before the throw and a factory called in one arm of an ordinary dispatch still count. Returning a constructed object remains an operation.

```php
// ✅ One supported operation with input validation
return match ($protocol) {
    'pusher' => makePusherRouter(),
    default => throw new InvalidArgumentException('Unsupported protocol'),
};
```

Soda follows a direct copy of the input. Decrementing a recursion limit or adding an offset computes a new value. The original copy can still select an operation.

A branch that returns, throws or exits cannot supply a value to the next statement. When only one path continues, Soda uses the value from that path. If multiple paths continue, a variable condition can still influence the choice. Assigning the same integer or string at the end of every continuing path removes that influence.

## Configuration

The standard configuration includes this rule. It has no constructor arguments or numeric threshold. To exclude generated adapters from this check alone, edit its entry in the list created by `soda init`.

```php
(new NoModeParameters())->exclude([__DIR__.'/src/Generated', '*GeneratedAdapter.php']),
```

The other rules still check these files. An excluded interface in the analyzed source set can still establish a required signature. For integrations, use `Runner::check()` with the full file list. In 2.3, the rule reports collected candidates in `checkProject()` after resolving the signatures. Calling only `checkFile()` on a file with collected mode facts skips this step. If you maintain an explicit list, add `new NoModeParameters()` once. To run this check alone, use the following configuration.

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Architecture\NoModeParameters;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new NoModeParameters(),
    ]);
```

## Related rules

- [no_boolean_parameters](no_boolean_parameters.md) — checks boolean declarations and defaults even without a branch. It allows direct initialization of readonly state.
- [no_repeated_type_dispatch](no_repeated_type_dispatch.md) — flags the same dispatch pattern repeated across methods rather than inside one.
