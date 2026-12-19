# no_catch_all_exceptions

📝 Make broad `catch (Throwable)` / `catch (Exception)` blocks end with an explicit outcome: return a value, throw, or terminate the process.

💼 This rule is enabled in the ✅ `standard` config.

## Why

A broad catch that neither returns a value, throws, nor terminates the process silently continues as if nothing failed. Callers cannot distinguish success from a swallowed failure, and invariant violations turn into corrupted downstream state. The rule reports catch blocks for `Throwable` or `Exception` (specific exception types are allowed) whose body has no explicit outcome, and advises returning an explicit fallback value, propagating, or translating the failure instead of silently continuing.

Soda resolves imports and compares fully qualified class names case-insensitively. A local `Domain\Exception` is specific. A union containing an alias of the global `Exception` still catches every exception.

Native `exit` and `die` end the process, including calls such as `exit(status: 1)`.
Creating a callable with `exit(...)` leaves the catch running.
A ternary or `match` can also end the catch when every alternative throws or exits.
Creating a closure that might exit later does not terminate the catch. Unreachable
statements after an unconditional outcome do not replace that outcome.
This also applies inside a branch or loop. Soda still checks sibling branches
and any following `finally` block.
An exit in a `for` initializer or condition bypasses `finally` when every preceding
expression in the header is an inert number or string literal. An earlier call
can throw before the exit runs.

A nested `try` also qualifies when its normal path and every catch return a value,
throw, or terminate the process. An unconditional throw in its `finally`
block also supplies an explicit outcome. A jump that leaves the handler can bypass a later fallback.
Soda counts loops and switches inside the handler when checking numbered jumps.
For example, `break 2` leaves a single local loop and skips the fallback, but
exiting a switch inside that loop still reaches the fallback after the loop.
Soda treats `goto` conservatively.

A sole static call can also supply an outcome when the selected source declares
one exact public static method whose body cannot return normally. A native `never`
contract or an unconditional native exit or throw supplies that proof. PHPDoc
alone, generator bodies, dynamic dispatch and ambiguous declarations do not.
A yield in a nested callable does not make the enclosing method a generator.
A variadic method can terminate a catch when the call supplies its required
positional arguments. The variadic parameter accepts zero or more additional values.
A class name also becomes ambiguous when another analyzed file declares an
interface, trait or enum with the same fully qualified name, ignoring case.

An empty or comment-only catch can also continue directly to a value-returning
statement in the same statement list. Returning the same expression inside that
empty handler would have the same outcome. A bare return, an intervening
statement or an enclosing `finally` does not supply this proof. The separate
empty-catch policy still applies to syntactically empty handlers.

A named function or method can also retry a finite selector list: its first
statement casts an input to an array and loops over it, returning each attempted
result from a single try. Trailing comments after the attempt or handler do not add another operation. An empty catch advances to the next selector; the
immediately following statement must throw that same catch local after exhaustion.
References, intervening work, additional handlers, an enclosing finally and
exposure of the catch local leave this bounded path unproved. Closure bodies
remain outside this retry proof. A native `extract()` call can overwrite the catch
variable. A resolved function such as `Library\extract()` cannot change the
caller’s local variables this way.

A later attempt can read the previous failure
through `get_defined_vars()` or `compact("error")` when the catch binds `$error`.
When the catch overwrites a fixed parameter, `func_get_args()` or `func_get_arg()` can also read that failure.
Only values in a nested list passed to `compact()` select local names.

A catch may also define its fallback in one ordinary local assignment and use
that unchanged local in the next executable return statement. A commented
empty statement between the catch and the return does not count as work.
The return may carry
the local directly, in a native array value, or in an explicitly named new
object's positional or named arguments, such as `new Outcome(value: $result)`. A `new self(...)` return inside a named class can carry the same fallback.
Other arguments must be local values, literals or native arrays. Intervening statements, conditional definitions, calls or nested
allocations in the return expression, references, colliding array keys and an
enclosing `finally` leave this path unproved. A fallback that is then discarded
does not supply an outcome.

Signed numeric keys preserve the fallback in `[-1 => $result]`. In
`[-1 => $result, "-1" => null]`, PHP replaces the same entry and loses the fallback.

A quoted call such as `Terminator::{"STOP"}($error)` can also end a catch. The expression `Terminator::{"STOP"}(...)` only creates a callable.

## Examples

```php
// ❌ Logs and continues — the caller cannot tell success from failure
try {
    $this->reserve($invoice);

    return 'reserved:'.$invoice;
} catch (Throwable $error) {
    report($error);
}

// ✅ Explicit fallback value
try {
    $this->reserve($invoice);

    return 'reserved:'.$invoice;
} catch (Throwable $error) {
    report($error);

    return null;
}
```

```php
// ❌ Empty catch
try {
    work();
} catch (Exception $error) {
}

// ✅ Cleanup, then rethrow or translate
try {
    work();
} catch (Exception $error) {
    cleanup();

    throw new ServiceException('Work failed', 0, $error);
}
```

```php
// ✅ Accepted: every branch of the conditional outcome is explicit
try {
    work();
} catch (Throwable $error) {
    if (recoverable($error)) {
        return null;
    }

    throw $error;
}
```

```php
// ✅ Accepted: a specific exception type may log and continue
try {
    work();
} catch (RuntimeException $error) {
    report($error);
}
```

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Architecture\NoCatchAllExceptions;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new NoCatchAllExceptions(),
    ]);
```

## Related rules

- [max_empty_catch_blocks](max_empty_catch_blocks.md) — caps the number of empty catch bodies per callable.
- [no_redundant_rethrow](no_redundant_rethrow.md) — flags catch blocks that only rethrow what they caught.
- [no_error_suppression](no_error_suppression.md) — flags the `@` operator, the other common way of hiding failures.

### Exact cleanup contracts

Some cleanup methods deliberately preserve an earlier application failure even
when cancellation or error reporting fails. Declare these boundaries explicitly:

```php
new NoCatchAllExceptions(contracts: [
    'App\\Clients\\ServiceClient::endCallbackScope',
    'App\\Clients\\ServiceClient::attemptCleanup',
]);
```

Contracts match the exact declaring class and method, case-insensitively like PHP
method identities. Wildcards are not supported. Neighboring methods, methods in
other classes, overridden methods in subclasses, and nested anonymous-class
methods remain checked. The empty default contract list preserves normal checks.
Only this rule is affected; other checks still analyze the method.
