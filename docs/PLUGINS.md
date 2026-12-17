# Custom checks and rule sets

Configure named classes; the configuration file needs no expression syntax:

```php
return \Cosmira\Soda\Config\Soda::configure()
    ->withPaths(['src/'])
    ->with([new \Cosmira\Soda\Rules\Complexity\MaxCyclomaticComplexity(10)]);
```

Use `rule(MyCheck::class)` when the class can be instantiated without arguments. For required constructor arguments, pass an instance to `with()` as shown above.

Every rule extends `Cosmira\Soda\Contracts\Check`. Implement `id()` and the stages
you need: `checkFile(FileFacts)` or `checkProject(ProjectFacts)`. Both stages
otherwise return an empty iterable. `requiredAnalyses(): array` returns `[]` by
default: shared PHP syntax and structural facts are always available. Override it
only to request additional collector groups. Returning `null` is not supported.

Soda keeps every finding in iteration order, even when a generator repeats a key.
Exceptions from a check stop analysis. Only failures while collecting source facts
are reported as `parse_error`.

A PHP rule can inspect the ready AST without reopening or parsing the file:

```php
namespace App\Soda\Rules;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Contracts\Check;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;

final class NoVarDump extends Check
{
    public function id(): string { return 'no_var_dump'; }

    public function checkFile(FileFacts $file): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, FuncCall::class) as $call) {
            if ($call->name instanceof Name && $call->name->toLowerString() === 'var_dump') {
                yield new Violation(
                    rule: $this->id(), file: $file->path, value: 1, threshold: 0,
                    line: $call->getStartLine(), message: 'Remove the debugging call.',
                );
            }
        }
    }
}
```

Register `new NoVarDump()` in `with([...])`. A project rule receives scalar
metrics in `$project->files`, keyed by path, after known inheritance and trait
composition are resolved. Project facts contain no source or AST. Treat the
shared file AST as read-only and do not retain it between calls.
When constructing `FileFacts` directly, read nodes from `$file->nodes`. Soda copies
trees with missing or stale parent links to repair them without changing your
input. This does not resolve names or collect metrics.

If your plugin runs PHP-Parser's `NameResolver` with `replaceNodes` disabled,
Soda reads the resolved names of parent classes, interfaces, imported traits
and named properties from the node attributes. Trait aliases and precedence
rules use the same names in both resolver modes.

The same applies to catch types, attributes, collection types and function
calls. With `use function sleep as pause;`, `NoBlockingSleep` reports
`pause(1)`. With `use function Other\pause as sleep;`, it leaves `sleep(1)`
alone.

Parameter and local variable checks also follow function imports. For example,
after `use function parse_str as parse;`, the call `parse($query, $result)`
writes to `$result`. Creating a callable with `parse(...)` writes nothing.

Rule sets are ordinary arrays of `Check` instances. No plugin class or interface
is needed. Use the catalog for the standard set or a selected section:

```php
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Config\Soda;

return Soda::configure()
    ->withPaths(['src/'])
    ->with(RuleCatalog::standard());
```

`RuleCatalog::standard()` preserves the standard readonly-data and boolean-prefix
policies. `RuleCatalog::checks('complexity')` selects the standard rules in that section
using the explicit standard instances. Section names match `list:rules`.
For a reusable custom set, return an array from a PHP file and pass it directly
to `with(require __DIR__.'/team-rules.php')`. Multiple `with()` calls append rules
in order and keep the exact instances supplied; they do not replace rules by ID.

Standard rules and their constructor arguments come from `resources/standard.php`. Built-in constructor options and metric thresholds remain on the rule
instances. Numeric violation allowances are not supported.

For expression-based checks, see [Rule expressions](RULE_EXPRESSIONS.md).
