# prefer_combined_guards

📝 Reports consecutive guard clauses that exit with the same statement.

💼 This rule is optional and is not enabled in the `standard` config.

## Why

The same exit can have different reasons. Keep separate early returns when each check explains a distinct decision. For example, an account suspension and an expired subscription may both deny access. The standard configuration accepts both guards.

Enable this rule if your team prefers to combine adjacent checks for one decision. Use `||` for alternative reasons to exit. Using `&&` would require both reasons to hold. Check the combined expression against [max_boolean_conditions](max_boolean_conditions.md) and keep the original evaluation order.

The rule reports each adjacent pair of `if` statements without `else` whose body is exactly one `return`, `throw`, `break`, or `continue`, and whose exits match: the same kind, and the same printed value, label, or break level.

An omitted jump level means one, so `continue` matches `continue 1` and `break` matches `break 1`. Different levels or different kinds of jump remain separate.

Trailing comments and empty statements do not count as additional work. Both guards must belong to the same statement list.

Exits are compared by printed expression, ignoring surrounding formatting. The rule skips assignments inside return and throw expressions. Bodies with more than one statement, `elseif` chains, and non-adjacent guards are outside the policy.

## Examples

```php
// ❌ the same exit is written twice
public function check(Build $build): void
{
    if ($build->failed) {
        return;
    }

    if ($build->cancelled) {
        return;
    }

    $this->deploy($build);
}

// ✅ one guard answers one question
/**
 * Deploy only builds that can still proceed.
 */
public function check(Build $build): void
{
    if ($build->failed || $build->cancelled) {
        return;
    }

    $this->deploy($build);
}
```

```php
// ❌ the same exception is thrown twice
function guard(int $value): void
{
    if ($value < 0) {
        throw new InvalidArgumentException('Unsupported value.');
    }

    if ($value > 100) {
        throw new InvalidArgumentException('Unsupported value.');
    }
}

// ✅ one throw behind one condition
function guard(int $value): void
{
    if ($value < 0 || $value > 100) {
        throw new InvalidArgumentException('Unsupported value.');
    }
}
```

## Configuration

Since 2.2, a new standard configuration omits this rule. An existing `soda.php` that lists `new PreferCombinedGuards()` still runs it. Remove that entry and its import to adopt the new default. To opt in, add the following check to your existing list. The constructor takes no arguments.

```php
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Complexity\PreferCombinedGuards;

return Soda::configure()
    ->withPaths(['src/'])
    ->with([
        new PreferCombinedGuards(),
    ]);
```

## Related rules

- [no_identical_branches](no_identical_branches.md) — reports the same duplication inside ternary and match branches.
- [no_complex_control_conditions](no_complex_control_conditions.md) — caps how much the combined condition may carry.
- [prefer_continue](prefer_continue.md) — applies the same guard shape to loop iterations.
