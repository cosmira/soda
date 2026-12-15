# When does a boolean hide a decision?

Symfony's Elasticsearch log handler calls `$this->wait(false)` after a write and `$this->wait(true)` during destruction. The [private method](https://github.com/symfony/symfony/blob/1e9adf0fe02f837412c479f1806f9e3fc054bf2f/src/Symfony/Bridge/Monolog/Handler/ElasticsearchLogstashHandler.php#L138-L165) uses that value to choose a stream timeout. The two calls become easier to compare when the parameter name is visible.

```php
$this->wait(blocking: false);
$this->wait(blocking: true);
```

The [CSS selector parser](https://github.com/symfony/symfony/blob/1e9adf0fe02f837412c479f1806f9e3fc054bf2f/src/Symfony/Component/CssSelector/Parser/Parser.php#L307) has a stronger example. Two identical literals describe different parts of the parser context.

```php
$this->parseSimpleSelector($stream, true, true);
$this->parseSimpleSelector($stream, insideNegation: true, isArgument: true);
```

These are alternative spellings. Splitting the recursive parser into four entry points would still leave it responsible for the same grammar.

## Scope

We used tracked PHP files under `src/`, excluding directories called `Tests`, `tests`, `Fixtures` or `fixtures`. Test support shipped as source can still appear. The first run used Soda `fe0bb95`. We replayed the files with findings after refining the two checks. Counts measure diagnostics, not confirmed defects.

| Source | Files | Boolean parameters before → after | Loops before → after | Redundant nullsafe | Forwarding arrows | Prefer continue |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| [Laravel](https://github.com/laravel/framework/tree/14ff93840fd4352f90bcab2a5601c797b82de233) | 1,762 | 561 → 537 | 3 → 3 | 1 | 0 | 29 |
| [Symfony](https://github.com/symfony/symfony/tree/1e9adf0fe02f837412c479f1806f9e3fc054bf2f) | 6,824 | 1,731 → 1,665 | 15 → 10 | 43 | 0 | 132 |
| [Orchid](https://github.com/orchidsoftware/platform/tree/c599baa5e4f9f31b53deaea51d58e73b2834a2c3) | 215 | 60 → 45 | 1 → 1 | 0 | 0 | 0 |

The optional [boolean parameter check](../rules/no_boolean_parameters.md) now accepts setters like [Orchid's canSee](https://github.com/orchidsoftware/platform/blob/c599baa5e4f9f31b53deaea51d58e73b2834a2c3/src/Screen/Concerns/CanSee.php#L32-L37). The method stores the caller's choice and returns the component. A call to another method such as `return $this->set('visible', $value);` stays outside this exception because the target may interpret the input.

## Positional arguments

A separate experiment looked for positional `true` and `false` arguments to `$this` calls with a literal method name. We matched argument positions against private methods declared in the same class or trait with a non-variadic native `bool` parameter. We skipped first-class callable creation. This syntactic scan does not resolve inherited methods, external receivers, unpacked arguments or runtime dispatch.

Symfony yielded 194 argument positions across 179 source lines. Grouping by file, method name and parameter name gave 102 groups. Both literals occurred in 31 groups. Laravel and Orchid yielded no matches under these restrictions.

Keep this experiment outside the rule catalog. Review adjacent booleans and opposite choices together. Named arguments can clarify local calls, but a general requirement could introduce dependencies on parameter names across package boundaries.

## Why keep some single-pass loops?

[Symfony Finder](https://github.com/symfony/symfony/blob/1e9adf0fe02f837412c479f1806f9e3fc054bf2f/src/Symfony/Component/Finder/Finder.php#L747-L754) stops as soon as it sees a result. [Symfony's glob loader](https://github.com/symfony/symfony/blob/1e9adf0fe02f837412c479f1806f9e3fc054bf2f/src/Symfony/Component/Routing/Loader/Configurator/Traits/GlobResourceTrait.php#L30) starts iteration to populate a resource. The [loop check](../rules/no_non_iterating_loops.md) accepts a lone boolean return or plain break in a foreach.

Two Laravel cases illustrate why remaining findings still need review.

- [Arr::first](https://github.com/laravel/framework/blob/14ff93840fd4352f90bcab2a5601c797b82de233/src/Illuminate/Collections/Arr.php#L310-L324) already handles arrays separately. Keep the loop for arbitrary iterables. Index zero need not exist.
- [SqlServerConnection::transaction](https://github.com/laravel/framework/blob/14ff93840fd4352f90bcab2a5601c797b82de233/src/Illuminate/Database/SqlServerConnection.php#L38-L66) delegates retries for the sqlsrv driver. On the other path the first attempt returns or throws. Check the intended retry contract before editing the loop.

## Method counts and cohesion

For a separate size comparison we counted declared methods on each PHP-Parser class-like node, including traits, interfaces and anonymous classes. These counts describe the sample and do not simulate Soda's class filters.

| Project | More than 20 methods | More than 30 | More than 40 |
| --- | ---: | ---: | ---: |
| Laravel | 156 | 100 | 69 |
| Symfony | 145 | 57 | 33 |
| Orchid | 6 | 1 | 0 |

On Soda's own source at `fe0bb95`, running `MaxMethodsPerClass(20)` found six declarations. The [research check](MaxDisconnectedMethodGroups.php) with its default settings identified seven types. The two sets had no files in common. For example, the graph separates paths, exclusions and checks in `SodaConfig`. All three belong to the same configuration API.

Keep the current threshold. A lower limit would expand the review queue without establishing which methods should move. See [the graph's limits](../RESEARCH_METRICS.md) before interpreting disconnected groups.
