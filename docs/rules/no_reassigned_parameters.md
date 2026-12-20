# no_reassigned_parameters

📝 Rejects direct rebinding of by-value input parameters.

💼 This rule is enabled in the ✅ `standard` config.

## Why

A parameter is the documented name for the caller's input. Assigning to it (`$input = normalize($input)`, `$input ??= fallback()`, or incrementing it) makes the same name refer to two different values over time, which hides the original input and invites bugs when the function is edited.

The rule keeps input bindings stable: return the result directly when the transformation is the last step. Give the result its own name when another step needs it. A narrow leading normalization of the same input is accepted by default. Comments and empty statements do not interrupt consecutive entry normalizations. This includes a leading `$column ??= defaultColumn()` when the caller can omit the parameter and it defaults to `null`. Set `allowInputNormalization: false` to report that assignment too. By-reference parameters and object/array mutation (`$input->value = 1`, `$input[0] = 1`) are not rebinding and are not reported.

In a property setter, PHP supplies `$value` when the setter omits its parameter. The same rules apply to that input and to an explicitly named parameter.

Removing a parameter with `unset($input)` also loses the original binding. Soda reports the removal explicitly. Check for later reads. Keep an intentional release when it frees memory or breaks a reference cycle. Removing an array element with `unset($input['key'])` keeps the binding and passes this check. Inside a closure that captures `&$input`, assigning a new value changes the outer input. Calling `unset($input)` there only detaches the local name. A reference in `[&$input] = $items` or `foreach ($items as [&$input])` also redirects the local name. Later writes change the array element.

Inside that closure, `$input =& $other` or `global $input` redirects later writes
to a different binding. In `foreach ($items as &$input)`, writes in the loop
body target the current element. The original capture can still be active
after the loop when the iterable was empty.
A detached name stays local for the rest of that branch. Other branches and
later statements can still write through the capture.

A native function can replace an input through an output argument.
For example, `parse_str($query, $input)` replaces `$input` with the parsed array.
Use a separate variable such as `$fields` for the result. Soda checks `result`
in `parse_str`, `percent` in `similar_text` and `matches` in `preg_match`
and `preg_match_all`. The `count` argument in `str_replace`, `str_ireplace`,
`preg_replace`, `preg_filter`, `preg_replace_callback` and
`preg_replace_callback_array` receives the number of replacements.
Positional and named arguments both count.

Soda checks calls resolved to the global function, including imported aliases.
An unqualified call inside a namespace may refer to a local function.
An unpacked array does not identify a destination, but a named output after
the unpack is explicit.

## Examples

```php
// ❌ the parameter is rebound to a new value
function run(string $input): string
{
    $input = normalize($input);

    return $input;
}

// ✅ return the transformation directly
function run(string $input): string
{
    return normalize($input);
}
```

```php
// ❌
final class Cart
{
    public function total(int $amount): int
    {
        $amount += $this->surcharge();

        return $amount;
    }
}

// ✅
final class Cart
{
    /**
     * Include the checkout surcharge in the quoted price.
     */
    public function total(int $amount): int
    {
        return $amount + $this->surcharge();
    }
}
```

```php
// ✅ Accepted: by-reference output parameter is its contract
function fill(array &$output): void
{
    $output = ['ready' => true];
}
```

## Options

`NoReassignedParameters` accepts two constructor arguments:

| Argument | Type | Default | Description |
| --- | --- | --- | --- |
| `ignoredParameters` | `list<string>` | `[]` | Parameter names (without the `$` prefix) that are allowed to be rebound. Use this for intentional entry normalization. |
| `allowInputNormalization` | `bool` | `true` | When `true`, a leading normalization of the same input using known scalar operations is accepted. Set to `false` to report every write. |

A leading `str_replace()` call can use a replacement list only when the search argument is also a list. A scalar replacement works with either form. Each argument must bind to a distinct parameter, with positional arguments first. Lists must be flat string, integer or float literals with literal keys; unpacking, references and computed values are excluded. This allowance does not apply to other builtin options or later writes to the parameter.

```php
// ✅ Normalize the original input once at entry
function normalize(string $content): string
{
    $content = str_replace(["\r\n", "\r"], "\n", $content);

    return $content;
}
```

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Usage\NoReassignedParameters;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new NoReassignedParameters(
            ignoredParameters: ['path'],
            allowInputNormalization: true,
        ),
    ]);
```

## Related rules

- [no_temporary_return_variable](no_temporary_return_variable.md) — avoid a second name for a value that goes straight to the caller.

- [no_unused_parameters](no_unused_parameters.md) — the complementary signature rule: inputs that are never read at all.
- [useless_variable](useless_variable.md) — flags copies of other variables that add a name without adding meaning.
