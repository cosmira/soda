# no_numeric_array_index

📝 Review repeated positional reads of an explicitly documented array tuple.

💼 This rule is enabled in the ✅ `standard` config.

## Why

A parameter annotated as a closed scalar shape such as `array{string, int}` is a positional tuple: its fields have meaning that only the numeric index reveals. When a callable reads several of these fixed positions, `$row[0].$row[1]` reads as noise and every reader must consult the docblock to know what the data is. The rule reports such callables and advises named fields — a shape like `array{name: string, age: int}` or a value object — when that clarifies meaning. Ordinary list access (`$items[0]`) and arrays without a documented tuple shape are accepted.

Soda accepts `@phpstan-` and `@psalm-` prefixes on tuple parameter and return tags. Soda reads tags at the start of a PHPDoc line and checks adjacent declarations for conflicts. Examples in prose do not declare a tuple. Shapes can span multiple PHPDoc lines. Multiple declarations for the same input or result leave the tuple ambiguous. A union with another non-null type remains ambiguous even when the union starts on the next line.

## Examples

```php
// ❌
/** @param array{string, int} $row */
function render(array $row): string
{
    return $row[0].$row[1];
}

// ✅
/** @param array{name: string, age: int} $row */
function render(array $row): string
{
    return $row['name'].(string) $row['age'];
}
```

```php
// ✅ Accepted: plain list access without a tuple contract
function first(array $row): string
{
    return $row[0];
}
```

```php
// ✅ Accepted: a single positional read does not establish a tuple pattern
/** @param array{string, int} $row */
function label(array $row): string
{
    return $row[0];
}
```

For parameters, the rule requires two distinct fixed positions read in straight-line scalar code. Writes, references, dynamic indexes, conditional evaluation, and passing the tuple to another function suppress the report.

The rule also checks a fresh local if the method starts by assigning it from a private method on `$this`. The private method must declare an array and document the tuple shape. Soda treats `?array`, `array|null` and `null|array` alike. The PHPDoc union can also put `null` on either side. The rule looks at the immediately following return or assignment, including property reads inside a nullable result check.

```php
// ❌
$target = $this->resolveTarget();

return $target === null
    ? null
    : new Preview($target[0]->text, $target[1]->revision);
```

In this example, `resolveTarget()` declares `@return array{Pattern, TextObject}|null`. Either operand order works for strict null checks. Only reads in the non-null branch count. Conflicting annotations for the same parameter or return value suppress the finding. A `list<Pattern>` return still permits ordinary indexed access.

## Configuration

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Usage\NoNumericArrayIndex;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new NoNumericArrayIndex(),
    ]);
```

## Related rules

- [only_list_arrays](only_list_arrays.md) — the sibling array-usage policy for nested and associative array access.
- [representation_churn](representation_churn.md) — flags repeated conversions between alternative representations of the same data, a common companion of tuple-style arrays.
