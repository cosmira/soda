# no_useless_concat

📝 Reports adjacent literals and simple `sprintf` suffixes on one line.

💼 This rule is enabled in the ✅ `standard` config.

## Why

One literal expresses the same bytes with less syntax than two literals joined
by a concatenation. Single and double quotes are both eligible, including mixed
quote styles and empty strings. When combining them, preserve decoded bytes,
escapes and interpolation behavior.

Multiline concatenations remain accepted because the split can clarify a long
message. For native `sprintf`, the suffix can be a literal or two literals
selected by a simple variable. Only literal formats using `%s`, `%d` and `%%`
with matching positional arguments qualify. Named or unpacked arguments and
same-file function overrides are skipped. Check for namespace overrides in other
files and side effects during string conversion before moving a conditional suffix.

Each finding uses the concatenation's source line, `value: 1`, and `threshold: 0`.
For `'a' . 'b' . 'c'`, the directly adjacent literal pair produces one finding;
the check does not fold expressions, propagate values or generate a source edit.

## Examples

```php
// ❌ two literals express one message
$message = 'Hello' . ' world';

// ✅ one literal says it directly
$message = 'Hello world';
```

```php
// ✅ accepted: multiline layout and dynamic operands
$query = 'SELECT name '
    . 'FROM users';
$message = 'Hello ' . $name;
$message = "Hello $name" . ' world';
```

```php
// ❌ the sentence is split across two expressions
$message = sprintf('Field %s requires a ', $field) . ($numeric ? 'number.' : 'string.');

// ✅ the format shows the whole sentence
$message = sprintf('Field %s requires a %s.', $field, $numeric ? 'number' : 'string');
```

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Complexity\NoUselessConcat;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new NoUselessConcat,
    ]);
```

## Related rules

- [no_repeated_string_literals](no_repeated_string_literals.md) — identifies repeated literals that may represent one named concept.
- [max_line_length](max_line_length.md) — keeps long messages readable without discarding meaningful multiline layout.
