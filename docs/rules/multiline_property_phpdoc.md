# multiline_property_phpdoc

📝 Requires properties — including promoted constructor parameters — to be documented with a multiline PHPDoc block that contains a written description before any tags.

This rule is **opt-in**.

## Why

Properties carry state whose meaning — units, invariants, lifecycle — is rarely obvious from the type declaration alone. A one-line `/** ... */` or a tag-only block restates the type without explaining the purpose. The rule reports each selected property that lacks a multiline PHPDoc (`/**` … `*/`, at least three lines) with a prose description before the first `@` tag. Promoted constructor parameters are treated as property declarations: they accept either their own docblock or a constructor PHPDoc whose `@param` entry names the parameter exactly.

Constructor `@param` types can start on the next line and span several lines.
They may contain array shapes, nested
generics, callable signatures or quoted keys. Only the outer parameter name
documents the promoted property: callable argument names, quoted dollar keys and
mentions in the tag description do not substitute for that exact target.

A tag inside a fenced code example does not document a promoted property.

A constructor description can also use `@phpstan-param` or `@psalm-param` to document the exact promoted property.

Descriptions are read as UTF-8. Invalid encoding produces a `parse_error` with the file path and the parser error message.

## Examples

```php
// ❌
public string $endpoint;

/** One line is not a description. */
public int $timeout;

// ✅
/**
 * The configured API endpoint requests are sent to.
 */
public string $endpoint;

/**
 * Seconds to wait before the request is abandoned.
 */
public int $timeout;
```

```php
// ❌ A promoted parameter is still a property.
public function __construct(
    private readonly string $endpoint,
) {}

// ✅ The constructor PHPDoc documents the promoted property.
/**
 * Create a client bound to one API endpoint.
 *
 * @param string $endpoint The configured API endpoint requests are sent to.
 */
public function __construct(
    private readonly string $endpoint,
) {}
```

## Options

| Argument | Type | Default | Description |
| --- | --- | --- | --- |
| `$visibilities` | `list<'public'\|'protected'\|'private'>` | `['public']` | Which member visibilities require documentation. Pass `['public', 'protected', 'private']` to cover all properties. Interface properties never exist, so they are not reported. |

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Documentation\MultilinePropertyPhpDoc;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new MultilinePropertyPhpDoc(['public']),
    ]);
```

## Related rules

- [multiline_method_phpdoc](multiline_method_phpdoc.md) — the same requirement for methods.
- [multiline_constant_phpdoc](multiline_constant_phpdoc.md) — the same requirement for constants.
