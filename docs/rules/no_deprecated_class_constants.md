# no_deprecated_class_constants

📝 Reports direct reads of class constants marked `@deprecated` in PHPDoc.

💼🚫 This rule is not enabled by default. Add it to your `soda.php` config to enable it.

## Why

A library can keep an old name working while it moves callers to a new one.
Soda reports the read and includes the first line of the deprecation note when
available. Review that note before upgrading the dependency.

## Examples

```php
final class Payment
{
    /** @deprecated Use PAID. */
    public const COMPLETE = 'paid';
    public const PAID = 'paid';
}

// ❌ the old name is still available
$status = Payment::COMPLETE;

// ✅ the supported name
$status = Payment::PAID;
```

## Analysis boundaries

Soda checks named classes, interfaces, traits and enums in the analyzed files.
It resolves aliases, `self` and `parent` in classes, and `static` in final classes.
Soda resolves both `Legacy::OLD` and `Legacy::{"OLD"}`.
Constant names are case-sensitive. The tag applies to all names in the same
declaration. The leading `*` on a tag line is optional. A mention in the middle
of a sentence or a tag inside a fenced code example does not count.
Soda recognizes LF, CRLF and CR line endings. A PHPDoc matching error reports
`parse_error` for a project file and stops analysis for a dependency.

For missing owners, Soda parses Composer candidates without running their PHP code.
Only declarations matching the qualified name count. PSR-4 mappings in `autoload` and `autoload-dev`
that lead to the same file count once. Two distinct matching files remain ambiguous.
Soda respects the project's `config.vendor-dir` when locating installed packages.
Malformed JSON or invalid PSR-4 mappings stop the analysis and identify the metadata file.
In `composer.json`, use `{}` for an empty PSR-4 map. Soda also accepts the empty
list `[]` that Composer can write for this map in `installed.json`.

If Soda locates a dependency source through Composer but cannot read or parse it,
analysis stops with the file path and the reason. Missing declarations remain unresolved.
Soda skips unresolved or ambiguous owners,
dynamic names, `::class`, inherited constants accessed through a subclass,
and deprecations expressed only by attributes. Dependency files supply
declarations only. Findings point to the source line of each read.

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Usage\NoDeprecatedClassConstants;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new NoDeprecatedClassConstants,
    ]);
```

## Related rules

- [no_unused_imports](no_unused_imports.md) finds imports left behind after a migration.
