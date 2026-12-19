# no_process_configuration_mutation

📝 Do not mutate ini settings, working directory, locale, or timezone from analyzed code; configure the runtime through `php.ini` or deployment configuration.

💼 This rule is enabled in the ✅ `standard` config.

## Why

Calls to `ini_set`, `chdir`, `setlocale` and `date_default_timezone_set` can change settings for every caller in the process. Configure those settings at the application boundary.

Use `setlocale(LC_TIME, '0')` to read the current locale. Pass the string even when your file enables strict types. Soda also recognizes a single array entry containing `'0'` with any key, a plain list starting with `'0'` and a named argument such as `setlocale(...$category, locales: '0')`. Appending unpacked fallback values after an initial `'0'` keeps that first candidate. Soda reports explicit keys in arrays with multiple entries, an unpacked first list item and an unpacked category followed by positional values because they can obscure which locale comes first. Passing an empty string selects the environment locale and can change it. Taking a callable such as `chdir(...)` does not run it.

## Examples

```php
// ❌ Every helper in the process now formats numbers differently
final class MonetaryLocalePolicy
{
    public function activate(): string
    {
        setlocale(LC_NUMERIC, 'C');

        return 'locale-ready';
    }
}
```

```php
// ❌ The same hidden mutation for precision, cwd, and timezone
final class PrecisionPolicyManager
{
    public function apply(): string
    {
        ini_set('precision', '14');

        return 'precision-ready';
    }
}
```

```php
// ✅ Choose a timezone for this report without changing the process default
function reportTime(DateTimeZone $timezone): DateTimeImmutable
{
    return new DateTimeImmutable(timezone: $timezone);
}
```

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Architecture\NoProcessConfigurationMutation;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new NoProcessConfigurationMutation(),
    ]);
```

## Related rules

- [no_runtime_hooks](no_runtime_hooks.md) — flags the other process-wide side effect installed inside application code.
- [no_environment_reads](no_environment_reads.md) — requires environment reads to happen once at the boundary and be injected as typed configuration.
- [no_global_state](no_global_state.md) — flags the general pattern of reaching outside the local context.
