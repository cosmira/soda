# no_mode_parameters

📝 Reports parameters whose value selects between distinct operations inside a callable.

💼 This rule is enabled in the ✅ `standard` config.

## Why

A caller reading `deliver($message, true)` has to open the method to learn what happens. Separate names such as `send($message)` and `enqueue($message)` make the choice visible at the call site.

Soda reports each parameter once and lists the lines where it selects distinct operations. It checks literal alternatives in `switch`, `match` and equality tests.

Check who makes the decision. A caller that knows whether to send or enqueue a message can use the matching method directly. A connection factory that reads a driver name from configuration should own that choice. Moving its dispatch to each caller would duplicate the decision. Soda sees different operations in both cases and leaves this distinction to the reviewer.

### Boolean flags

For a named function or method with a parameter declared as `bool`, Soda also checks a direct choice such as `$queued ? enqueue($message) : send($message)`. It follows a direct alias and accepts a negated test. Each side must call or return one identifiable operation. An `if` needs an `else` and one statement per branch.

A guard with one exit, two calls to `send()` with different arguments and a choice between callable references all pass this check. Soda skips this direct flag check for closures and arrow functions because their caller may define the signature.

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

A branch that only throws a constructed exception validates the selector; it does not add a working operation. Calls evaluated before the throw or inside the exception's constructor arguments still count, as do exception factory calls. Returning a constructed object remains an operation.

```php
// ✅ One supported operation with input validation
return match ($protocol) {
    'pusher' => makePusherRouter(),
    default => throw new InvalidArgumentException('Unsupported protocol'),
};
```

A mode warning requires the original input to still select the operations. An exhaustive overwrite under an independent condition discards that input origin. Branches ending in `return`, `throw` or `exit` do not supply an input origin to later statements. Variable conditions retain possible input dependence unless every continuing arm ends with the same integer or string assignment.

## Configuration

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
