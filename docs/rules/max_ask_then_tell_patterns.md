# max_ask_then_tell_patterns

📝 Reports code that queries an object's state and then commands the same object based on the answer.

💼 This rule is enabled in the ✅ `standard` config.

## Why

Asking an object for a fact and then deciding what to do moves the object's policy into its caller. Every new caller repeats the decision, and the object cannot protect its own invariants. The rule reports a query on a receiver followed by a command on that same receiver. Tell the object what outcome you want instead of querying its state and deciding for it.

Soda follows class imports in static calls, static properties, factory calls and class names used as array keys.

Soda checks `if`, `elseif`, `while` and the final condition in a `for` loop.
It also checks standalone ternaries and short-circuit expressions (`&&`, `and`, `||`, `or`).
In `$user->isActive() || $user->activate()`, the query controls whether the command runs.
Returning the expression or assigning its result uses the value, so Soda skips it.
A `do` loop runs its body before testing the condition.

Soda skips parameters typed as loaded internal classes when the binding stays unchanged. It also recognizes properties from `(new ReflectionClass($object))->getProperties()` in a top-level loop, directly or through the preceding assignment. Comments and empty statements between the assignment and the loop preserve this recognition. It does not infer arbitrary collection element types.

The pattern is only reported when the question and the command target the same receiver; branching on one object to act on another is a different concern. Objects deciding on their own state (`$this->isStale()` then `$this->destroy()`) are accepted. The same applies to relative calls through `self::`, `static::` and `parent::`. Indexed services retain their keys, and factory results retain their method and selector arguments: querying a container does not query its service, and selecting two different services does not establish a shared receiver. Variable selectors must keep the same binding between the question and command; effectful selectors do not establish identity. Creating a first-class callable does not execute a query or a command.

Replacing the receiver, its property or its selected array element breaks
the match. For example, after a check on `$services[$key]`, assigning to
`$services["backup"]` may change the selected service because the key is
unknown. Two distinct literal keys remain independent.

At file scope, assigning to `$GLOBALS["user"]` replaces `$user`. A write through an unknown global key can replace any file variable. Nested functions have independent local variables. A closure can reuse a query when it captures both the result and the receiver by value. A parameter with the same name introduces a new binding.

## Examples

```php
// ❌ the caller owns the Customer's activation policy
final class Order
{
    public function finalize(): void
    {
        if ($this->customer->isActive()) {
            $this->customer->notify();
        }
    }
}

// ✅ the object applies its own policy
final class Order
{
    public function finalize(): void
    {
        $this->customer->notifyIfActive();
    }
}
```

```php
// ❌ query-then-command through a ternary
function settle(Account $account): void
{
    $account->isVerified() ? $account->debit(100) : $account->notifyUnverified();
}
```

```php
// ✅ accepted: the command targets a different object
if ($customer->isActive()) {
    $logger->info('active customer');
}
```

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Structure\NoAskThenTellPatterns;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new NoAskThenTellPatterns(),
    ]);
```

## Related rules

- [repeated_foreign_state_decision](repeated_foreign_state_decision.md) — flags a decision made repeatedly on state owned by another object.
- [fragmented_owner_behavior](fragmented_owner_behavior.md) — detects behavior scattered away from the owner of the state it uses.
- [no_trivial_delegating_classes](no_trivial_delegating_classes.md) — flags the opposite shape: wrappers that add no decision at all.
