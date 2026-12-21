# Changelog

## Unreleased

## 3.0.148 - 2026-12-21

- Add the optional `MaxDeclaredPublicMethods` rule. It counts public methods declared in each class or trait, including overrides.
- **Breaking change**. Remove `measureClassBodiesIn()` from 3.0.147. Use `MaxClassLength`, `MaxMethodsPerClass` and `MaxDeclaredPublicMethods` for declaration limits. Apply path exclusions to the corresponding effective rules where needed.

## 3.0.147 - 2026-12-21

- Add `measureClassBodiesIn()` to apply class size limits to declared code for selected paths.

## 3.0.145 - 2026-12-18

- Keep separate metrics and constructor policies for conditional declarations with the same name.
- Respect unconditional returns and throws in finally when checking broad catches.
- Track references in destructuring assignments and foreach loops inside closures.
- Count repeated NUL bytes as binary data and ignore form feed whitespace.

## 3.0.144 - 2026-12-18

- Preserve variadic parameters required by inherited contracts even after extra optional parameters.

## 3.0.143 - 2026-12-18

- Bound dependency copies and nested array descriptors in representation research. Report truncated analysis when copies exceed the work budget.

## 3.0.142 - 2026-12-18

- Match exclusion paths, filename masks and basenames consistently with either directory separator.

## 3.0.141 - 2026-12-18

- Recognize local conditions in assigned ternaries and keep shared condition fingerprints compact.

## 3.0.140 - 2026-12-18

- Prevent exponential growth of repeated unresolved references when multiple traits share a dependency.

## 3.0.139 - 2026-12-18

- Detect retry attempts that read an earlier caught exception through compact() or get_defined_vars().

## 3.0.138 - 2026-12-18

- Handle declared and promoted properties on PHP-Parser 5.0, which predates property hooks.

## 3.0.137 - 2026-12-18

- Recognize implicit setter inputs in parameter reassignment, local assignment runs and null coalescing suggestions.

## 3.0.136 - 2026-12-18

- Check list rebuilds inside property hooks and accept expression roots without losing intervening writes.

## 3.0.135 - 2026-12-18

- Read syntax fields once per node and skip merging unchanged parameter bindings during mode analysis.

## 3.0.134 - 2026-12-18

- Recognize private state reads through an object used as a class in static access, factory calls and construction.

## 3.0.133 - 2026-12-18

- Resolve imported class names when comparing ask-then-tell receivers on preserved PHP-Parser nodes.

## 3.0.132 - 2026-12-18

- Track mode parameters through for and while conditions, body assignments and loop updates in execution order.

## 3.0.131 - 2026-12-17

- Track parameter reads in PHP loop execution order, including loop updates, skipped bodies and jumps through nested statements.

## 3.0.130 - 2026-12-17

- Count numbered acronyms in local variable and parameter names without dropping digits or non-ASCII bytes.

## 3.0.129 - 2026-12-17

- Resolve private methods in the caller’s scope for calls on descendant objects. Look up named methods directly instead of scanning the entire class on each call.

## 3.0.128 - 2026-12-17

- Resolve quoted method names through local aliases without hiding unused methods. Recognize imported callback functions when PHP-Parser preserves original names.

## 3.0.127 - 2026-12-17

- Exclude callable references, partial applications and unrelated selector assignments from observed factory calls.

## 3.0.126 - 2026-12-17

- Report trivial factories called through computed instance method names when the class or method is final or the method is private.

## 3.0.125 - 2026-12-17

- Ignore PHPDoc array shape keys when checking unused imports, while preserving references in field types and class constants.

## 3.0.124 - 2026-12-17

- Index configured contracts once per rule and avoid rescanning project signatures for every file in NoUnusedParameters.

## 3.0.123 - 2026-12-17

- Resolve imported names consistently in dispatch, forwarding, compound conditions and PHPUnit data sets when PHP-Parser preserves original nodes.

## 3.0.122 - 2026-12-17

- Clear stale root parents before collecting metrics from transformed syntax trees.

## 3.0.121 - 2026-12-17

- Ignore unreachable returns and jumps inside nested branches of broad exception handlers.

## 3.0.120 - 2026-12-17

- Track detached closure references within each branch independently.

## 3.0.119 - 2026-12-17

- Distinguish writes through captured parameters from local reference rebinding in closures.

## 3.0.118 - 2026-12-17

- Distinguish PHP 8.4 exit and die calls from callable creation in control flow and parameter analysis.

## 3.0.117 - 2026-12-17

- Recognize standalone match and ternary expressions whose alternatives all throw or exit.

## 3.0.116 - 2026-12-17

- Identify the configuration file on validation errors and preserve the original exception.
- Reject nonzero rule thresholds that would round to zero.

## 3.0.115 - 2026-12-17

- Track catch fallbacks and retries in one pass, including syntax trees without parent links.

## 3.0.114 - 2026-12-17

- Resolve PHPDoc class constant owners and ignore member names when tracking imports.

## 3.0.113 - 2026-12-17

- Recognize quoted property names in boolean state assignments and constructor wiring.

## 3.0.112 - 2026-12-17

- Reject invalid method_exists argument lists when inferring which parameters a computed call needs.

## 3.0.111 - 2026-12-17

- Report coalescing assignments to required parameters even when a null default precedes a required argument.

## 3.0.110 - 2026-12-17

- Stop representation analysis at the first unresolved argument or default expression, including ignored constructor arguments.

## 3.0.109 - 2026-12-17

- Stop representation analysis at named calls that omit a defaulted parameter before a required one.

## 3.0.108 - 2026-12-17

- Check each elseif chain once and preserve source order for nested alternatives even without parent attributes.

## 3.0.107 - 2026-12-17

- Prevent false module cycles through nested anonymous classes and retain dependencies of named classes declared inside them.

## 3.0.106 - 2026-12-17

- Preserve interface references in PHPDoc callable signatures with optional or unnamed variadic parameters, including nested callbacks in @method.

## 3.0.105 - 2026-12-17

- Exclude attributes, parameter defaults and nested class declarations from the enclosing function’s boolean conditions.
- Track control flow in named functions declared inside anonymous class methods.

## 3.0.104 - 2026-12-17

- Count do-while loops in method and function complexity, including rule expressions.
- Measure complexity during the shared syntax traversal and drop the direct dependency on sebastian/complexity.

## 3.0.103 - 2026-12-17

- Include typed class constants and property setter parameters in coupling, dependency restrictions, module boundaries and cycle detection.

## 3.0.102 - 2026-12-17

- Count statements in nested blocks without counting the braces or jump labels.
- Reuse the dependency lists for coupling metrics and add edges without copying the growing set.

## 3.0.101 - 2026-12-17

- Follow imports in architecture, collection and string checks when PHP-Parser preserves original names.
- Ignore unreachable statements after branch exits unless a later label can restore control flow.

## 3.0.100 - 2026-12-17

- Recognize replacement counts as output arguments when checking reassigned, unused and mode parameters.

## 3.0.99 - 2026-12-17

- Skip unmeasured conditions when checking structural facts directly with MaxBooleanConditions.
- Use the required class map from project facts when counting directory roles.

## 3.0.98 - 2026-12-17

- Recognize unconditional exits in finally blocks across loop, guard and exception checks.
- Collect nested statement lists in one pass and avoid copying a block to inspect its last statement.

## 3.0.97 - 2026-12-17

- Preserve integer precision in rule expressions. Reject non-ASCII digits and out-of-range integers before analysis.
- Report the line and byte column of a string containing an unpaired Unicode surrogate.

## 3.0.96 - 2026-12-17

- Follow function aliases when checking parameter reads, output arguments and local variable references in trees that preserve original names.

## 3.0.95 - 2026-12-17

- Resolve self and parent field types in their declaring class for delegation depth and unused parameter checks, including inherited and imported trait fields.

## 3.0.94 - 2026-12-17

- Resolve aliases in method signatures, override attributes, call receivers and catch analysis when PHP-Parser preserves original names.

## 3.0.93 - 2026-12-17

- Respect resolved names in inheritance, trait adaptations, property types and stream wrapper registrations when PHP-Parser preserves original nodes.

## 3.0.92 - 2026-12-17

- Resolve function aliases consistently in cognitive complexity and representation analysis when PHP-Parser preserves original names.

## 3.0.91 - 2026-12-17

- Index direct descendants once so unused parameter checks only search relevant overrides.

## 3.0.90 - 2026-12-17

- Report unused parameters on inherited methods and trait bodies. Preserve positions required by interfaces or abstract traits introduced by descendants.

## 3.0.89 - 2026-12-17

- Skip list rebuild warnings for loops bounded to at most one pass by literal conditions or array items. Recognize falsy literals in intentional single-pass do-while blocks.

## 3.0.88 - 2026-12-17

- Repair missing or stale parent links for direct file checks without modifying the supplied syntax tree.

## 3.0.87 - 2026-12-17

- Count repeated strings in promoted property hooks while excluding parameter defaults. Respect the array key policy on syntax trees without parent links.

## 3.0.86 - 2026-12-17

- Recognize output arguments of preg_match, preg_match_all, similar_text and parse_str when checking parameter reads, reassignments and mode selections.

## 3.0.85 - 2026-12-17

- Check argument expressions before counting parameter reads through compact, func_get_arg, include and eval.

## 3.0.84 - 2026-12-17

- Recognize constructor property promotion through PHP 8.4 hooks without explicit visibility.
- Stop treating constructors that initialize fields and wrappers with property hooks as transparent forwarding.

## 3.0.83 - 2026-12-17

- Treat an explicit first-level break like a plain break when checking a lazy iterable for its first item.
- Separate jumps reaching a do-while condition from those leaving the loop.

## 3.0.82 - 2026-12-17

- Follow switch label evaluation, fallthrough and nested jumps when checking for unused parameters.

## 3.0.81 - 2026-12-17

- Ignore email addresses when looking for imported names in PHPDoc. Preserve annotations and inline links.

## 3.0.80 - 2026-12-17

- Compare nullable model signatures consistently in DuplicateMethods and group repeated name positions before calculating similarity.

## 3.0.79 - 2026-12-17

- Preserve factory parameter contracts when an array reads the receiver or class name. Keep treating references and destructuring targets as possible writes.

## 3.0.78 - 2026-12-17

- Skip leaf nodes when scanning conditions while retaining assignments inside computed variable names.
- Reject malformed argument contract keys in project facts with the file and offending key.

## 3.0.77 - 2026-12-17

- Report chained assignments once and detect assignments in conditions when checks receive PHP-Parser trees without parent attributes.

## 3.0.76 - 2026-12-17

- Avoid suggesting ??= for static properties when computing the class name can run user code twice.

## 3.0.75 - 2026-12-17

- Preserve PHP stream hook parameters across inherited methods and trait aliases. Recognize literal class names and static::class in final wrappers. Keep checking extra arguments and non-public or static helpers.

## 3.0.74 - 2026-12-17

- Compare property attributes and promoted references before suggesting a shared concern. Group related methods in declaration order without rescanning the whole class for each group.

## 3.0.73 - 2026-12-17

- Stop dependency analysis when Composer metadata confuses JSON objects and lists. Accept empty PSR-4 maps written by Composer in installed.json.

## 3.0.72 - 2026-12-17

- Resolve numbered continues across nested loops and switches when checking for repeated list copies and loops that exit on the first pass.
- Recognize an explicit first jump level as equivalent to the default in adjacent guards.

## 3.0.71 - 2026-12-17

- Avoid traversing shared interfaces and traits once per inheritance path when checking parameters, names, private state and effective class metrics.

## 3.0.70 - 2026-12-17

- Resolve repeated abstract trait requirements against a single implementation across use groups. Avoid rescanning previously imported methods.
- Read required analysis fields directly so incomplete records no longer produce invented diagnostic details.

## 3.0.69 - 2026-12-17

- Preserve shared task parameters when `compact()` only reads unrelated local variables.

## 3.0.68 - 2026-12-17

- Detect repeated list copies even when another function or closure has a variable with the same name. Skip shared global bindings.

## 3.0.67 - 2026-12-17

- Keep local interfaces referenced by PHPDoc exception types, assertions, output types and closure bindings.

## 3.0.66 - 2026-12-17

- Avoid repeated array copies when collecting method relationships, field writes, trait methods and interface dependencies.

## 3.0.65 - 2026-12-17

- Check only the final expression of a comma-separated `for` test when counting boolean operands, checking grouping and finding assignments.
- Detect repeated list copies before a trailing `continue` and when appending lists returned by methods on `$this` in final classes.

## 3.0.64 - 2026-12-17

- Add the optional `no_list_rebuild_in_loop` rule for repeated copies of local lists.
- Avoid repeatedly copying growing lists while collecting commands, method calls and analysis traces.

## 3.0.63 - 2026-12-17

- Track calls through local aliases, including reference and null-coalescing assignments. Report unrelated unused methods when all alias calls are explicit.

## 3.0.62 - 2026-12-16

- Track queries and commands at file scope, including changes to variables through `$GLOBALS`.

## 3.0.61 - 2026-12-16

- Skip coalescing assignment suggestions for dynamic variable and static property names.
- Detect conditional commands in disjunctions, elseif branches and pre-test loops. Ignore case-only method differences and the test in shorthand ternaries.

## 3.0.60 - 2026-12-16

- Resolve traits and deprecated constants by qualified name when Composer finds several files. Include the source path in import conflict diagnostics.
- Treat conflicting external contracts as unresolved across Composer paths and within one file. Report parse failures even after an earlier match.
- Detect deprecated class constants when the PHPDoc tag starts a line without a leading asterisk.

## 3.0.59 - 2026-12-16

- Distinguish nested variables from outer bindings in event registrations and declarations before early exits. Reject positional arguments after named arguments in listener registrations.
- Report the correct line and byte column in rule expressions with CR or mixed line endings. Preserve parser failures as the cause of configuration errors.
- Reject invalid argument bindings and incompatible replacement lists in leading parameter normalization. Stop representation analysis on positional arguments after named arguments.

## 3.0.58 - 2026-12-16

- Ignore TODO and FIXME inside Unicode identifiers and spaced PHP member access while reporting later markers on the same line.

## 3.0.57 - 2026-12-16

- Recognize quoted calls that terminate broad catches and trace quoted method and property names in representation reports.

## 3.0.56 - 2026-12-16

- Recognize quoted method and property names when checking factory overrides and unused parameters.

## 3.0.55 - 2026-12-16

- Preserve observable writes through shared variable bindings and detect unnecessary return variables across commented empty statements.

## 3.0.54 - 2026-12-16

- Recognize signed numeric literals in returned catch outcomes and representation paths. Keep reporting overwritten fallback values.

## 3.0.53 - 2026-12-16

- Keep explicit constructor calls and unproven argument binding on classes without constructors out of confirmed representation paths.

## 3.0.52 - 2026-12-16

- Preserve conditional interface declarations, report each unused location and avoid empty-contract advice for ambiguous parents.

## 3.0.51 - 2026-12-16

- Check class, method and namespace name lengths even when a name matches a built-in variable.

## 3.0.50 - 2026-12-16

- Keep abstract class allocations out of confirmed representation paths while retaining static method calls.
- Identify missing constructor facts when the representation index is inconsistent.

## 3.0.49 - 2026-12-16

- Report unresolved `new self()` outside a class without triggering a PHP 8.5 null array key deprecation during representation analysis.

## 3.0.48 - 2026-12-16

- Distinguish namespace-local constants from global constants in repeated conditions and mode parameters.

## 3.0.47 - 2026-12-16

- Stop counting calls on closure locals as uses of methods on uncaptured outer parameters.
- Recognize quoted parent constructor calls when checking argument limits on forwarding constructors.

## 3.0.46 - 2026-12-16

- Preserve literal paths and metric scopes in command errors when input contains console formatting tags.
- Preserve the original parser exception alongside the line and byte column of invalid rule expressions.
- Fail immediately when a nesting tracker closes a scope or control structure that was never opened.
- Recognize literal method names when checking Laravel event listeners and Prompts key handlers.

## 3.0.45 - 2026-12-16

- Resolve local functions consistently in direct and project checks for unused parameters.
- Keep checking stream hook parameters when a local function shadows the PHP registration call.
- Recognize ten more PHP stream hooks and the `stream_register_wrapper` alias when checking parameter contracts.
- Calculate cognitive complexity for long boolean chains without repeatedly copying lists of operators and operands.

## 3.0.44 - 2026-12-16

- Accept a catch fallback passed to a named constructor argument in an immediate return.
- Recognize literal method names in instance, nullsafe and static calls when detecting mode parameters.

## 3.0.43 - 2026-12-16

- Distinguish native `extract()` calls from namespaced functions when checking retry loops.
- Speed up structural metrics for large files by indexing logical lines and updating declaration maps in place.
- Stop substituting stale local values into compound conditions after loop setup or a do-while body.
- Preserve positional parameters used by nullsafe factory, task and collaborator calls.
- Ignore tuple annotations quoted in PHPDoc prose when checking numeric array indexes.

## 3.0.42 - 2026-12-16

- Report the original trait method once when an alias repeats the same type dispatch.
- Respect named arguments in Laravel event registrations and keep checking additional parameters of Prompts key listeners.
- Keep the declared factory return type when a PHPDoc description mentions `@return`.
- Preserve trait import order for naming and parameter checks when parser nodes have non-sequential or string keys.

## 3.0.41 - 2026-12-16

- Recheck both report destinations before writing so links created during analysis cannot redirect a report onto a source file or the other report.

## 3.0.40 - 2026-12-16

- Collect repeated string literals, identical branches and compound conditions without repeatedly copying their locations.
- Avoid copying growing groups when reporting repeated decisions, updates, configuration sequences, copied concerns and fragmented operations.
- Detect duplicate methods that rename fields or relations in nullsafe calls while preserving differences in control flow.

## 3.0.39 - 2026-12-16

- Distinguish same-line methods in traits, enums and anonymous classes when reporting repeated decisions, state updates and configuration sequences.

## 3.0.38 - 2026-12-16

- Include the declaring class in cognitive complexity findings. Built-in integer thresholds now reject fractional measurements instead of truncating them.

## 3.0.37 - 2026-12-16

- Speed up cohesion analysis by indexing methods by field and updating graph edges in place.

## 3.0.36 - 2026-12-16

- Stop composing methods from ambiguous types, including conditional class and interface declarations.
  Keep each file’s own cohesion graph when names collide.

## 3.0.35 - 2026-12-16

- Recognize quoted property and method names in delegation chains and pass-through classes.

## 3.0.34 - 2026-12-16

- Traverse module and constructor dependencies iteratively so deep graphs no longer exhaust the PHP call stack.

## 3.0.33 - 2026-12-16

- Recognize nullable tuple returns in either union order in PHP and PHPDoc.
  Keep positional reads visible when a comment follows the calculation.

## 3.0.32 - 2026-12-16

- Treat quoted property names like ordinary identifiers in return assignments
  and check each nested array key only once.

## 3.0.31 - 2026-12-16

- Ignore comments in otherwise empty constructors when checking fragmented
  owner behavior and tracking promoted dependencies for unused parameters.

## 3.0.30 - 2026-12-16

- Keep checking private helper order after trailing comments. Index declarations
  once and detect cycles within each exclusive call sequence in linear time.

## 3.0.29 - 2026-12-16

- Exclude calls with extra arguments from fragmented owner behavior reports.

## 3.0.28 - 2026-12-16

- Preserve parent parameters captured by a variadic override that reads them.
- Count implicitly required parameters in overrides and shared task calls
  when checking for unused parameters.

## 3.0.27 - 2026-12-16

- Collect parameter facts in one pass per method and clarify inherited contract
  types. Cover interface parameter names on enums.

## 3.0.26 - 2026-12-16

- Preserve overridable factory hooks called through an assigned interpolated
  method name such as `"create{$driver}Driver"`.

## 3.0.25 - 2026-12-16

- Report PCRE failures when checking standalone comment directives and strict
  PHPDoc array shapes. Keep failed matches out of rule diagnostics.
- Stop scanning PHPDoc words after finding the first meaningful word.

## 3.0.24 - 2026-12-16

- Report a parse error when PCRE fails during comment analysis so failed
  scans cannot silently discard maintenance markers or commented-out code.

## 3.0.23 - 2026-12-16

- Skip substring search advice when a conditional namespace function in the
  same file may override strpos or mb_strpos. Resolve these overrides once
  per file for search, prefix, suffix and formatting checks.

## 3.0.22 - 2026-12-16

- Ignore commented empty statements between a broad catch and its fallback
  return while still reporting intervening work.

## 3.0.21 - 2026-12-16

- Avoid ask-then-tell false positives for nullable native parameters and
  reflection properties returned by quoted getProperties calls.

## 3.0.20 - 2026-12-16

- Recognize quoted property and method names in ask-then-tell checks. Track
  replacements and reference arguments across both ways of spelling a property.

## 3.0.19 - 2026-12-16

- Ignore commented empty statements when comparing duplicate methods and
  repeated owner concerns, including nested blocks.
- Compare each distinct set of names once per duplicate group while preserving
  the order and location of every copy.

## 3.0.18 - 2026-12-16

- Recognize local interfaces used in promoted property PHPDoc and in generic
  arguments of matching parent, implementation and trait declarations.

## 3.0.17 - 2026-12-16

- Parse constructor parameter tags once for promoted properties and recognize
  types starting on the line after `@param`.

## 3.0.16 - 2026-12-16

- Prevent quality and research reports from overwriting PHP files loaded
  during analysis or formatting. Both destinations are checked before writing.
- Reject invalid metric scopes passed through the console API without a type error.

## 3.0.15 - 2026-12-16

- Exclude helpers shared with PHP 8.4 property hooks from call-order checks.
- Mark cohesion results as incomplete for promoted properties with hooks, just
  as for properties declared in the class body.

## 3.0.14 - 2026-12-16

- Count calls from PHP 8.4 property hooks when checking for unused methods.

## 3.0.13 - 2026-12-16

- Keep invalid and incomplete constructor initialization out of confirmed
  representation churn candidates. Check declared property types and readonly
  writes, including promotion. Recognize compatible nullable and union members
  in arguments, return values and properties.

## 3.0.12 - 2026-12-16

- Only treat constructor assignments from declared parameters as simple
  wiring in the trivial delegation check. Preserve the spelling of composed
  method names in diagnostics.

## 3.0.11 - 2026-12-16

- Match boolean method prefixes and generic type suffixes at word boundaries.
  For example, `download()` no longer passes as a `do` predicate and `Profile`
  no longer matches a configured `File` suffix. Both rules reject empty
  entries in their prefix or suffix options.

## 3.0.10 - 2026-12-16

- Display repeated strings that contain invalid UTF-8 as hexadecimal bytes
  so different binary values produce distinct diagnostics.

## 3.0.9 - 2026-12-16

- Preserve inferred Laravel event parameters with nullable dispatchers and
  nullsafe calls. Recognize nullsafe key listeners in Laravel Prompts.

## 3.0.8 - 2026-12-16

- Recognize callbacks with boolean and floating-point array keys in the unused
  method check. A non-string literal in the method slot no longer hides unused
  methods.

## 3.0.7 - 2026-12-16

- Keep known array key types through array_reverse() in the representation
  churn research report, including calls that renumber integer keys.

## 3.0.6 - 2026-12-16

- Prevent quality and research reports from overwriting discovered sources
  excluded on the command line or under vendor directories.

## 3.0.5 - 2026-12-16

- Count each external PHP type once regardless of case. Module boundaries and
  forbidden dependencies report the first spelling without duplicate findings.

## 3.0.4 - 2026-12-16

- Account for nullsafe calls when checking whether a private method has a
  single caller. Unrelated external method calls no longer hide ordering issues.

## 3.0.3 - 2026-12-16

- Separate static and instance property reads in the unused private state check.
  A literal asterisk no longer hides unused members.

## 3.0.2 - 2026-12-16

- Resolve literal property and constant names in braces. A read of one private
  member no longer hides unused members. The optional deprecated constant
  check now catches the same reads as direct constant access.

## 3.0.1 - 2026-12-16

- Reject dangling report symlinks before loading configuration so one report cannot overwrite the other.

## 3.0.0 - 2026-12-16

- Add four standard checks for [unused imports](docs/rules/no_unused_imports.md),
  [loops that cannot repeat](docs/rules/no_non_iterating_loops.md),
  [redundant nullsafe access](docs/rules/no_redundant_nullsafe.md) and
  [forwarding callbacks](docs/rules/prefer_first_class_callable.md).
- Make reflection, three multiline PHPDoc checks and enum suggestions opt-in.
  Class and method names now have a minimum length of two characters.
- Add an optional check for [deprecated class constants](docs/rules/no_deprecated_class_constants.md).
- Protect source files and loaded configuration from report overwrites.
- Resolve nullable receivers and avoid selecting duplicate declarations by file order.
- See the [upgrade guide](docs/MIGRATION.md#upgrade-from-23-to-30) for configuration examples.
- Check named argument compatibility with the optional
  [no_renamed_parameters](docs/rules/no_renamed_parameters.md) rule.
- The built-in checks now use the same parameter names as `Check`.
  Replace `checkFile(facts: ...)` with `checkFile(file: ...)` and
  `checkProject(facts: ...)` with `checkProject(project: ...)`.
  Positional calls are unchanged.

## 2.3.0 - 2026-12-14

- Check who supplies a [mode parameter](docs/rules/no_mode_parameters.md).
  Preserve the positions required by inherited signatures, trait aliases,
  PHP hooks and Laravel Prompts key listeners. Check extra flags and direct
  choices through negated boolean aliases. Integrations that invoke checks
  directly should run both analysis stages through `Runner::check()`.
- Distinguish a PHPUnit data provider from a helper API and a computed
  recursion limit from the input that initialized it.
- Explain when [similar methods](docs/rules/duplicate_methods.md) can share
  a private method and when their owners need different behavior.
  Duplicate detection remains optional.
- Distinguish [reflection](docs/rules/no_reflection.md) for metadata from
  construction without initialization. Report an [unset parameter](docs/rules/no_reassigned_parameters.md)
  separately from a reassignment and respect detached references in closures.
- Recognize [locale queries](docs/rules/no_process_configuration_mutation.md)
  with named arguments and literal fallback lists.

The 110 standard and 20 optional checks keep their thresholds and severity
levels. PHP 8.2 remains supported. See the [comparison with 2.2.0](docs/research/standard-2.3/README.md).

## 2.2.0 - 2026-12-14

- Make [prefer_combined_guards](docs/rules/prefer_combined_guards.md) optional.
  Separate early returns can express different reasons for the same result.
  Remove `new PreferCombinedGuards()` and its import from explicit rule lists
  to adopt the new default.
- Keep [prefer_combined_conditions](docs/rules/prefer_combined_conditions.md)
  enabled and skip nested conditions that contain assignments.
- Extend [no_mode_parameters](docs/rules/no_mode_parameters.md) to direct
  boolean choices between distinct calls in named functions and methods.
- Distinguish callable references from calls, locale reads from writes and
  native reflection classes from similarly named application classes.
  Recognize additional reads of private state and preserve original inputs
  in fallback suggestions.

The standard set includes 110 of 130 checks. PHP 8.2 remains supported.
Thresholds, severities and runtime dependencies stay the same.
See the [audit of all 111 previous defaults](docs/research/standard-rules/README.md).

## 2.1.0 - 2026-12-14

- Add [duplicate_methods](docs/rules/duplicate_methods.md) as an opt-in check.
  It groups copied decision logic across methods and reports every location,
  the lowest pairwise similarity and the names that changed. The defaults
  require 90% similarity, 15 syntax nodes and two declarations.
- Extend [no_numeric_array_index](docs/rules/no_numeric_array_index.md)
  to local tuple results from private methods. Projects using the standard
  rules may see new findings on positional reads of documented tuples.
- Enable the duplicate check in Soda's own configuration and share the
  implementations of trait precedence and name length checks.

PHP 8.2 remains supported. The standard rule list and runtime dependencies
are unchanged.

## 2.0.0 - 2026-11-17

- Narrow `Check::requiredAnalyses()` to `array` and default it to `[]`: no
  additional collectors. Remove empty built-in overrides and the runner's implicit
  `null`-means-all behavior. Custom nullable overrides must be updated.
- Add `no_nullable_collections` to the standard configuration, generated configs
  and Soda's own quality check. Report nullable collection return types only when
  closed callable bodies prove non-null collection results.
- Recognize native arrays/iterables and known Laravel Collection, Eloquent
  Collection and LazyCollection constructors. Preserve genuine nullable outcomes,
  unknown calls, generators and overridable extension points. No automatic rewrite
  or project-code execution is performed.
- Keep the source class budget unchanged by folding a single-consumer lexical
  scope record into its owner.

PHP 8.2 remains supported and no dependencies are added. See
[migration](docs/MIGRATION.md#explicit-analysis-requirements) for the extension
contract change. Existing explicit rule lists can add `NoNullableCollections`.

## 1.6.0 - 2026-11-16

- Add `no_redundant_array_keys` to the standard configuration. Report literal
  integer keys that repeat the implicit zero-based list sequence, including
  mixtures of implicit and explicit keys. Preserve arrays with gaps, duplicate or
  reordered keys, computed keys, and unpacking. No automatic rewrite is performed.
- Discover concrete built-in checks automatically and read presentation metadata
  from `Reporting\Rule` class attributes. Remove `resources/catalog.php`.
- Keep the standard rule instances in `resources/standard.php`, copied verbatim
  by `soda init`. Preserve the previous rule settings and execution order; add
  the new array-key check. Existing explicitly enumerated configurations retain
  their selected rules.
- List `max_variable_name_words` and `no_nested_array_access` as opt-in checks.

`RuleCatalog::definitions()` no longer returns constructor `arguments`. Use
`RuleCatalog::standard()` for configured instances or instantiate rules directly.
Discovery output is sorted by identifier. PHP 8.2 remains the minimum supported
version; no dependencies are added. See [migration](docs/MIGRATION.md).

## 1.4.2 - 2026-11-16

- Require both `namespace` and `exports` in `ModuleBoundaries`. There are no
  implicit public namespaces; `except` still defaults to an empty list.
- Verify that per-rule factory exclusions preserve checks on production files
  and leave other rules active for factory files.

This changes the constructor introduced in 1.4.0: callers that omitted `exports`
must now supply it explicitly. Pass `[]` to keep all sibling module types private.
Project-specific public namespaces and factory exclusions belong in `soda.php`.

## 1.4.1 - 2026-11-16

- Export `Attributes` alongside `Events` and `Facades` by default in
  `ModuleBoundaries`. Explicit export lists still select exactly those namespaces.
- Keep private type references inside attribute arguments subject to module
  boundaries, and document per-rule exclusions for test-data factories.

## 1.4.0 - 2026-11-16

- Add the optional `module_boundaries` rule. Require an explicit root namespace
  and expose only `Events` and `Facades` between sibling modules by default.
- Support separate rule instances for multiple module roots, custom exports,
  and temporary access to selected modules with `except`.
- Check dependencies declared by classes, traits, interfaces, and enums.
- Enforce rule category boundaries in Soda itself and move shared variable
  mutation analysis into `Analysis\Usage`.

The standard rule set is unchanged. Existing configurations keep their selected
checks. PHP 8.2 remains the minimum supported version.

## 1.3.0 - 2026-11-09

- Add the optional `forbidden_method_visibility` rule. Select files or classes
  and forbid any combination of public, protected, and private method declarations.
- Keep the standard rule set unchanged. Existing configurations retain their
  selected checks.
- Remove the single-caller AST traversal wrapper and use PHP-Parser directly,
  keeping the project within its existing class budget.
- Fix directory matching for the filesystem root and prevent empty prefixes
  from matching the current directory.

## 1.2.1 - 2026-10-30

- Keep research candidates, unknown paths, and coverage out of console output.
  Export the full research report with the existing `--research-json` option.
- Preserve quality violations, exit status, and JSON report schemas.

## 1.2.0 - 2026-10-29

- Support `phpunit/php-file-iterator` 5, 6, and 7, and `sebastian/complexity`
  4, 5, and 6. Existing projects can install Soda alongside newer PHPUnit dependencies.
- Resolve dependencies for the actual PHP runtime instead of forcing PHP 8.2
  during development and CI. PHP 8.2 remains the minimum supported version.
- Require phplrt 4.2.4 or later and regenerate the rule parser for that runtime.
- Support PHPUnit 11.5, 12, and 13 and newer Infection releases for development.
- Reorganize the README and documentation around installation, configuration,
  rule lookup, and CI. Test the rule index and behavior-preserving code examples.
- Add a tested Vale writing profile and a separate documentation-style workflow.
  Validate Composer metadata and reject outdated direct runtime dependencies in CI.
- Read documentation examples with Windows and Unix line endings.

Existing `soda.php` configurations keep their selected rules. No new quality
rules or report schema changes are introduced in this release.

## 1.1.2 — 2026-10-22

- Fix a fatal `Undefined constant GLOB_BRACE` crash on PHP builds whose glob
  lacks brace expansion, such as musl-based images.
- Report findings as `json`, `junit` or `teamcity` with
  `soda quality --report-type=`; pass `--report-file=` to write the report to a
  file instead of stdout. TeamCity service messages and a JUnit XML file both
  surface every violation as a failed test in the TeamCity Tests tab. Exit
  status, human output and the JSON schema stay unchanged.

- Reduce false positives for inherited and trait parameter contracts, factory
  dispatch, documented type consumers, native hooks and observable writes.
- Preserve receiver identity, input snapshots and prior effects when suggesting
  early exits, and recognize shared catch fallbacks and terminal calls.
- Run Infection with its maximum worker setting locally and in CI.
- Fix Windows test fixtures, documentation lint and current Rector findings.

## 1.1.1 — 2026-10-15

- Accept fluent predicates, nested argument calls and natural while conditions.
  Require parentheses only for mixed logical families without explicit grouping.
- Report redundant else/elseif only after proven unconditional exits. Preserve
  meaningful mutually exclusive operations and earlier non-exiting branches.
- Limit `prefer_continue` to nested executable control flow; accept flat positive
  branches and keep callback scopes, complete exits and finalizers separate.
- Preserve return variables carrying a relevant local type assertion, and avoid
  changing observable bindings inside try/finally.
- Keep `max_return_statements` available as an explicit rule with its literal
  return count; remove it from the standard gate (now 108 checks).
- Correct documentation rewrites to preserve truthiness, preceding work and loop
  reevaluation. Add parsed regression cases and executable documentation examples.

Existing explicit configurations retain their selected rules. Rules and IDs stay
compatible; this release narrows findings without new options or dependencies.

## 1.1.0 — 2026-10-15

- Detect mandatory constructor dependency cycles within a module, with concrete
  type edges and source locations, while preserving optional construction breaks.
- Recognize repeated object setup returned from factories and suggest expressive
  construction or a fluent API on the owner, with evidence across consumers.
- Add five standard checks: `no_redundant_boolean_comparisons`,
  `no_redundant_boolean_returns`, `no_useless_return`, `no_useless_concat`, and
  `prefer_combined_conditions`. The standard configuration now contains 109 checks.
- Extend `no_unneeded_ternary` to partial boolean branches while preserving
  boolean conversion, short-circuiting and branch evaluation order.
- Support per-rule `exclude([...])` paths and masks, file masks in command
  exclusions, and masked package configuration boundaries.
- Preserve declared cleanup exception contracts and stable owner cache writes.
- Keep bodyless interface and abstract methods out of statement-list checks.
- Remove five single-use implementation classes without adding dependencies or
  increasing the project's class budget.
- Document rule boundaries, upstream tools and research references, with parsed
  snippet tests and cross-file architectural scenarios.

The standard configuration can report new findings after upgrading. Existing
explicit rule lists continue to run only the selected checks. PHP 8.2 remains
the minimum supported version.

## 1.0.1 — 2026-10-14

- Add fluent `exclude([...])` configuration for the `quality` command, combined
  with CLI exclusions for default and explicit analysis paths.
- Keep similarly named sibling directories when excluding a directory.
- Handle interface and abstract methods without bodies in
  `NoDeclarationsBeforeEarlyExit` and `PreferCombinedGuards` without crashing.

## 1.0.0 — 2026-10-14

First stable release of Soda, published as `cosmira/soda` under the MIT license.
Requires PHP 8.2 or higher.

- Check PHP code with a standard rule set and no initial configuration.
- Configure named checks and constructor options in one `soda.php` file;
  generate a starting configuration with `soda init`.
- Inspect rules, defaults and analysis facts through `list:rules` and `list:metrics`.
- Check size, complexity, naming, PHPDoc, parameter usage, private state,
  composition, dependencies and owner behavior.
- Preserve known inheritance, trait, callback and framework contracts when
  evaluating rule findings.
- Return actionable source locations, measured values and thresholds, with
  JSON schema 4 reports and nonzero exit status for failed checks.
- Extend Soda through named PHP checks, expression checks and reusable rule sets.
- Collect cognitive complexity and cohesion measurements with documented limits.
- Report experimental representation-churn findings separately from violations;
  research output does not fail the quality gate.
- Use PSR-4 autoloading and support Illuminate 11, 12 and 13 on compatible PHP versions.

## Migrating from development versions

Update the Composer package name from `bunnivo/soda` to `cosmira/soda` and the PHP
namespace prefix from `Bunnivo\Soda\` to `Cosmira\Soda\`. Plugin wrappers and
Breathing metrics have been removed. Existing explicit rule lists continue to
run only the selected checks. See the [migration guide](docs/MIGRATION.md) for
namespace and extension-contract changes.
