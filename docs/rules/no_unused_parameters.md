# no_unused_parameters

📝 Reports function and method parameters that are never used.

💼 This rule is enabled in the ✅ `standard` config.

## Why

An unused input is dead weight left by a changed implementation, or an undocumented contract. Readers must reason about a value that never matters, and callers provide arguments that do nothing. The rule reports unused parameters and advises removing them when the signature is owned locally.

In `send($channel, $message)`, removing an unused `$channel` makes the first positional argument become the message. Soda flags this risk even when the next parameter is variadic.

Laravel infers the event from the first class type in `Event::listen(fn (Received $event) => flush())`. Soda preserves the first non-variadic parameter of a single listener closure when its type names an event class. This includes `?Received` and `Received|Sent`. Soda also recognizes a dispatcher parameter and the `$app['events']` binding on a Laravel application parameter. Nullable types such as `?Dispatcher` and `Dispatcher|null` work with both `->listen()` and `?->listen()`. A literal method name such as `$bus->{"listen"}(fn (Received $event) => flush())` follows the same contract. The single closure can be positional or named `events:`.

Soda follows a dispatcher captured by value through closures and arrow functions. A parameter with the same name or an assignment before capture starts a new binding. Writing to a local copy of the dispatcher inside a closure leaves the outer registration intact. Capturing it by reference can change which dispatcher receives the listener. When the event is passed separately, registration does not depend on the closure signature.

Soda also preserves positions required by a local override and empty overridable instance hooks on abstract classes. For hooks used only by external subclasses of a concrete class, list the method in `contracts`.

Inheriting a method unchanged does not make its unused parameters mandatory.
If a subclass implements a new interface using the inherited method, Soda
preserves the positions required by that interface and checks the rest.
A trait method can participate in an override under its original name or a
visible alias. A private alias creates no obligation for a subclass.

A variadic parameter covers all positional arguments from its declaration onward.
If an interface declares `run(...$args)`, an implementation like `run($first = null, ...$rest)` must keep `...$rest` even when it uses only `$first`.
In `run($first, ...$rest)`, `func_get_arg(2)` reads an argument from `$rest`.
Replacing the local array does not change the original arguments returned by `func_get_args()`.

PHP requires every position through the last parameter without a default,
excluding variadics. In the deprecated signature `run($first = null, $second)`,
both positions are required. Soda applies this to overrides and shared task calls.

An override that reads a later position also uses the corresponding variadic input on its parent.
Conversely, an override that reads `...$args` uses every parent position it captures.

Positions required by an implemented interface or parent method are preserved. Callback positions before the last used slot, promoted constructor properties, and explicitly configured external contracts are also preserved. This includes [registered stream hooks](max_arguments.md) and array-callback signatures. A parameter overwritten before its first read counts as unused because the incoming value never reaches a read.

If Soda locates a dependency source through Composer but cannot read or parse it,
analysis stops with the file path and the reason. Missing or conflicting dependency declarations remain unresolved. Soda checks every candidate file for the qualified name before relying on its signature.

Loop bindings, caught exceptions and destructuring can overwrite a parameter before its first read. Writing through a reference counts as output. After unset or rebinding to another reference, writes no longer reach the caller.
A static property assignment reads a variable class name before evaluating the assigned value.

A `for` loop runs its initializer and first condition before it can skip the body.
The body reads the input before the update expression runs. A `continue`
reaches the update, while a `break` skips it. A `do` loop tests its condition
after the body. A `foreach` over an empty array skips its body. An explicit
array element guarantees entry, while a spread alone can be empty.

Creating a callable does not read the argument or variable table. For example,
`compact("input", ?)` leaves the input unused, while `compact($input, ?)`
reads the supplied argument immediately.

PHP's fixed magic-method positions are also preserved; `__invoke` and ordinary
constructors retain their own signatures. Reads through `func_get_args()`,
`func_get_arg()`, `compact()` and included code count within their owning callable.
PHP evaluates the arguments first. In `func_get_arg($input = 0)`, the call sees the new value of the first parameter. In `func_get_arg($input)`, evaluating the index reads the original input.

Only native calls have this effect. A function named `App\compact` cannot read its caller’s locals by name, even when called without a namespace prefix in its own file.
Passing a parameter as a [native output argument](no_reassigned_parameters.md)
does not read its incoming value. In `parse_str($query, $input)`, a later
`return $input;` reads the result. In `parse_str($input, $input)`, the first
argument still reads the original value. A failed regular expression can
leave `$matches` unchanged, so a later read can still use the incoming value.
The same applies to `$count` in `preg_replace_callback_array` when a pattern
fails to compile. In `str_replace("a", "b", $text, $count)`, a later
`return $count;` reads the replacement count.
Writing through a reference parameter also counts as useful output.

Switch labels run in order until one matches. Falling through to another
case skips its label, including any assignments in that label. A break
preserves the value that reaches the end of the switch through finally.

An exit in a `try` block, switch case or match arm does not hide reads in
alternative paths or `finally`. Match conditions short-circuit within an arm;
`default` is selected after the explicit conditions even when written first.

Abstract trait methods also require compatible parameter positions, including
private methods and constructors. Trait aliases retain their own abstract
requirements. A concrete implementation in an intermediate trait fulfills that
requirement before later composition; an ordinary concrete trait method does
not fix the signature of a class override. Additional positions remain eligible
for diagnostics.

When two traits import the same method from a common trait, an override
still has to accept the original parameters. Soda checks any extra parameters
on the override for unused inputs.

Anonymous classes retain declared parent and interface contracts. Their identities
are scoped to the source file, and additional parameters beyond the inherited
signature remain eligible for diagnostics.

Inherited signatures from loaded PHP internal classes and interfaces (such as
`ArrayAccess`) are also preserved. Only internal metadata is inspected; application
autoloaders are never invoked and loaded application classes do not supply contracts.

When an ancestor or imported trait cannot be resolved from available source,
public and protected methods may still implement an unknown signature. These
positions are preserved rather than treating missing dependency information as a
violation. Private methods retain their owned inputs;
complete known contracts still preserve only their declared positions.

Observed positional calls can also establish a protocol for a factory's declared
receiver family. Both `->` and `?->` supply the same positions when the receiver exists.
The rule follows a top-level `$this` factory binding with a native
or single PHPDoc return class, open incoming arguments, and computed construction.
It preserves only observed public positions on real descendants and selected trait
methods. This records possible signature ownership, not proof that every descendant
is constructed or that its body reads the argument.

Copying a receiver into an array or using the class name as an array key
preserves the binding. Storing a reference or assigning to the receiver through
destructuring can replace it.

Concrete factories, finite or aliased class selections, receiver reassignment,
reference escapes, and writes through local symbol tables do not establish this
family protocol. Calling `extract($values)` can overwrite a receiver regardless of
function name casing. Creating a callable with `extract(...)` leaves it intact.
Nested callable scopes stay separate. Named and unpacked calls,
first-class callable references, union return types, and namespace-prefix formatter
chains alone are not used to infer positional contracts. Native `method_exists`
guards are accepted only when their namespace fallback is not shadowed by an
analyzed function declaration. Factory declarations are currently read on the
same class; arbitrary collaborator factories are not inferred.

A computed call on `$this` can establish the same positional protocol for selected
public or protected methods. Native concatenation and interpolation must contain
literal text and an open segment. The name can be computed directly at the call. It can also come from an earlier
assignment in the same statement list or a `for` initializer before a call in
the loop body. The successful body of an unshadowed native `method_exists`
guard can also establish the name. The guard must supply both
`object_or_class` and `method` exactly once, by position or by name.

Literal bounds do not require assumptions about embedded formatter APIs. Selected caller and callee trait
origins are respected. Closed literal or aliased selector inputs, overwritten names,
foreign receivers, and nested callable bindings do not donate these positions.
Nonlocal jumps invalidate binding protocols. Other computed expression operators,
such as casts and conditional selections, are left unclassified.

A computed call through a native instance field can also establish a public
receiver protocol. The selected public constructor must store its original typed
input, or read a pure zero-argument getter on an original typed dependency. That
getter must return the same storage slot written by a selected public setter from
its original native input. A variadic parameter supplies an array of values, so it
cannot establish a single receiver. Soda considers every public setter that writes to the slot, in any
declaration order. Only receivers accepted by at least one of those setters
share argument positions, even when the field accepts a broader type.

A comment in an otherwise empty constructor does not change how Soda
tracks a promoted dependency through a getter. Empty statements and comments
before a constructor or setter assignment also preserve the wiring proof.

Soda resolves `self` and `parent` field types in the declaring class, including
fields imported from traits. This determines which implementations can receive the call.

Private field ownership follows the selected method's lexical scope, including
inherited methods and traits. Additional writes, unknown reference escapes,
intercepted/static/redeclared storage, finite factories and constructor effects
outside plain input wiring are not used to infer this protocol. Nested callback
receivers remain separate; a lexical arrow can be rebound before invocation.

A successful native `method_exists($receiver, $selector)` on the exact collaborator
skips the right operand of both `||` and `or` for declared target methods. This
requires the invocation in that `if` body's successful branch, an unchanged selector
and receiver, and an unshadowed native guard. Other OR operands, earlier escapes,
and unrelated guards do not establish this path. Readonly backing fields accept
open constructor injection; later public setters cannot replace initialized storage.
Ordinary native backing fields still retain their compatible input families.

For a dynamically selected implementation, the factory’s declared return class bounds the receiver family. Without a native return type, Soda also recognizes a single class named in `@return`, `@phpstan-return` or `@psalm-return`.
A return type such as `namespace\Handler` refers to the current namespace even when an import uses the alias `Handler`.
Only tags at the start of a PHPDoc line outside a fenced code example count. Mentioning `@return` in the description does not introduce another type.
Multiple return tags, unions and intersections do not identify a single receiver family.
If the regular expression engine fails while reading an external factory contract, analysis stops and reports the dependency path and the error.

When tracing factory calls, Soda treats `$this->{"MAKE"}()` like `$this->make()`. Property names remain case-sensitive.

## Examples

```php
// ❌
function operation($input, $mode): int
{
    return $mode === 'count' ? 1 : 0; // $input is never read
}

// ✅
function operation($input, $mode): int
{
    return $mode === 'count' ? strlen($input) : 0;
}
```

```php
// ❌
function handle(Request $request, string $guard): Response
{
    return new Response($request->all()); // $guard is never read
}

// ✅
function handle(Request $request): Response
{
    return new Response($request->all());
}
```

```php
// ✅ Preserved: the position is required by the interface contract
interface Contract
{
    public function run($input);
}

class Worker implements Contract
{
    public function run($input) {}
}
```

## Options

| Argument | Type | Default | Description |
| --- | --- | --- | --- |
| `contracts` | `list<string>` | `[]` | Exact qualified method or function names (e.g. `App\Worker::run`) whose signatures are fixed by external consumers. Unused parameters on these callables are never reported. |

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Usage\NoUnusedParameters;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new NoUnusedParameters(contracts: [
            'App\Contracts\Handler::handle',
        ]),
    ]);
```

## Shared task arguments

A separate finite protocol recognizes a lexical by-value `foreach` over an inline string list or an unmodified non-public instance property default. The loop must be a direct method statement after a supported continuing prefix. It must contain exactly one positional `$this->{$task}(...)` invocation. The selected caller, property slot, and every listed method must resolve to source declarations.

A call to `compact("line")` in a logging method leaves the task list intact.
A call to `compact("this")` can expose the object and allow changes to that list.
Soda checks nested arrays of names and treats computed names as possible access to `$this`.

Only positions up to the last argument the loop supplies and the target reads are preserved. Every position in that prefix must also be read by some selected task. Trailing unused parameters and ordinary fixed-method calls remain eligible. A parent's private target stays bound to its lexical scope when a child reuses its name.

For example, a loop passes two arguments to each task. One task reads both.
Another declares `install($username, $name, $suffix = "")` and returns
`$name.$suffix`. Removing `$username` would shift `$name` into the wrong
position. Reading the default `$suffix` has no effect on that decision.
If the method only reads `$suffix`, both supplied parameters remain eligible
for diagnostics.

The following conditions do not establish this protocol:

- Sparse read sets, keyed lists, keys as selectors, or references.
- Duplicated or locally aliased argument variables, or receiver escapes.
- Mutable or redeclared lists, ambiguous declarations, or unavailable bodies.
- Eager terminal operands or indirect invocations in the prefix.
- Variable-table receiver exposure, unsupported preceding control flow, or nested callable receivers.

## Related rules

- [unused_methods](unused_methods.md) — the method-level counterpart: private and protected methods that are never called.
- [no_reassigned_parameters](no_reassigned_parameters.md) — flags inputs that are read but rebound instead of being kept stable.
