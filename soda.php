<?php

declare(strict_types=1);

use Cosmira\Soda\Analyzer;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Architecture\ModuleBoundaries;
use Cosmira\Soda\Rules\Architecture\NoDependencyCycles;
use Cosmira\Soda\Rules\Complexity\MaxCyclomaticComplexity;
use Cosmira\Soda\Rules\Design\DuplicateMethods;
use Cosmira\Soda\Rules\Documentation\MultilineConstantPhpDoc;
use Cosmira\Soda\Rules\Documentation\MultilineMethodPhpDoc;
use Cosmira\Soda\Rules\Documentation\MultilinePropertyPhpDoc;
use Cosmira\Soda\Rules\Documentation\NoVacuousDocblocks;
use Cosmira\Soda\Rules\Naming\BooleanMethodPrefix;
use Cosmira\Soda\Rules\Naming\ClassNameLength;
use Cosmira\Soda\Rules\Naming\MaxVariableNameWords;
use Cosmira\Soda\Rules\Naming\MethodNameLength;
use Cosmira\Soda\Rules\Naming\NoDumpsterSuffixes;
use Cosmira\Soda\Rules\Naming\VariableNameLength;
use Cosmira\Soda\Rules\Structure\MaxArguments;
use Cosmira\Soda\Rules\Structure\MaxClassesPerNamespace;
use Cosmira\Soda\Rules\Structure\MaxClassLength;
use Cosmira\Soda\Rules\Structure\MaxFileLoc;
use Cosmira\Soda\Rules\Structure\MaxLineLength;
use Cosmira\Soda\Rules\Structure\MaxMethodLength;
use Cosmira\Soda\Rules\Structure\MaxNamespaceDepth;
use Cosmira\Soda\Rules\Structure\MaxPropertiesPerClass;
use Cosmira\Soda\Rules\Structure\NoTrivialFactories;
use Cosmira\Soda\Rules\Usage\NoDeprecatedClassConstants;
use Cosmira\Soda\Rules\Usage\NoRenamedParameters;

$checks = [];
foreach (RuleCatalog::standard() as $check) {
    $checks[$check->id()] = $check;
}

// Review composed owner size and repeated PHP-Parser dispatch separately.
unset($checks['max_effective_class_length'], $checks['max_effective_methods_per_class'], $checks['no_repeated_type_dispatch']);

// Only the complexity traversal needs a local visitor to skip nested scopes.
$checks['no_anonymous_classes']->exclude([__DIR__.'/src/Analysis/ComplexityVisitor.php']);

// CLI output, application environment and executable PHP configuration.
$checks['no_direct_filesystem_mutation']->exclude([__DIR__.'/src/Commands/QualityCommand.php']);
$checks['no_environment_reads']->exclude([__DIR__.'/src/Application.php']);
$checks['no_runtime_includes']->exclude([
    __DIR__.'/src/Config/ConfigLoader.php',
    __DIR__.'/src/Support/FactCatalog.php',
    __DIR__.'/src/Support/RuleExpression.php',
]);

// Rule metadata and contracts supplied by PHP or already loaded classes.
$checks['no_reflection']->exclude([
    __DIR__.'/src/Analysis/InheritedParameterContracts.php',
    __DIR__.'/src/Analysis/Structure/TellDontAskScopes.php',
    __DIR__.'/src/Config/RuleCatalog.php',
    __DIR__.'/src/Rules/Architecture/NoEmptyLocalInterfaces.php',
    __DIR__.'/src/Rules/Usage/NoRenamedParameters.php',
    __DIR__.'/src/Rules/Usage/NoUnusedParameters.php',
]);

$properties = new MaxPropertiesPerClass(10);
foreach ([
    new MaxFileLoc(2000),
    new MaxLineLength(240),
    new MaxMethodLength(300),
    new MaxClassLength(2000),
    new MaxArguments(5, $properties),
    $properties,
    new NoDeprecatedClassConstants(),
    new NoRenamedParameters(),
    new ModuleBoundaries('Cosmira\\Soda\\Rules', exports: []),
    new NoDependencyCycles([
        'Cosmira\Soda\Analysis',
        'Cosmira\Soda\Commands',
        'Cosmira\Soda\Config',
        'Cosmira\Soda\Reporting',
        'Cosmira\Soda\Rules',
        'Cosmira\Soda\Support',
    ]),
    new NoTrivialFactories(contracts: [
        // Published entry points retained for callers of the existing fluent API.
        Analyzer::class.'::paths',
        Soda::class.'::configure',
    ]),
    new MultilineMethodPhpDoc(['public', 'protected', 'private']),
    new MultilinePropertyPhpDoc(['public', 'protected', 'private']),
    new MultilineConstantPhpDoc(['public', 'protected', 'private']),
    new NoVacuousDocblocks(),
    new NoDumpsterSuffixes(),
    new MaxNamespaceDepth(5),
    new MaxClassesPerNamespace(40),
    new DuplicateMethods(),
    new MaxCyclomaticComplexity(10),
    new VariableNameLength(min: 1, max: 32),
    new MaxVariableNameWords(maxWords: 3),
    new MethodNameLength(min: 2, max: 64),
    new ClassNameLength(min: 2, max: 64),
    new BooleanMethodPrefix(
        ignore: ['runningUnitTests'],
        prefix: ['check'],
    ),
] as $check) {
    $checks[$check->id()] = $check;
}

return Soda::configure()
    ->withPaths(['src/'])
    ->with(array_values($checks));
