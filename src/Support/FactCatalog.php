<?php

declare(strict_types=1);

namespace Cosmira\Soda\Support;

/**
 * @phpstan-type Fact array{type: 'number'|'string'|'dependencies', unit: string, description: string, source: string, analysis: ?string}
 */
final class FactCatalog
{
    /**
     * Prefix for the source locations printed by list:metrics.
     */
    private const ANALYSIS_NAMESPACE = 'Cosmira\\Soda\\Analysis\\';

    /**
     * Expression field types, units and collector requirements by scope.
     */
    private const SCHEMA = [
        'file' => [
            'loc' => [
                'type'        => 'number',
                'unit'        => 'logical lines',
                'description' => 'Logical PHP lines excluding blank/comment-only lines. Physical locations remain one-based source lines.',
                'source'      => self::ANALYSIS_NAMESPACE.'LogicalLineMap::count',
                'analysis'    => null,
            ],
            'classes' => [
                'type'        => 'number',
                'unit'        => 'declarations',
                'description' => 'Named classes and traits. Interfaces, enums and anonymous classes do not contribute to this legacy count.',
                'source'      => self::ANALYSIS_NAMESPACE.'StructureVisitor::metrics',
                'analysis'    => null,
            ],
            'path' => [
                'type'        => 'string',
                'unit'        => 'text',
                'description' => 'File path with forward slashes.',
                'source'      => self::ANALYSIS_NAMESPACE.'FileFacts::rows',
                'analysis'    => null,
            ],
        ],
        'class' => [
            'method_groups' => [
                'type'        => 'number',
                'unit'        => 'components',
                'description' => 'Observed connected components of non-static concrete instance methods excluding constructors. Local calls and shared literal fields create links.'
                    .' Consult cohesion_unknown; components do not count business responsibilities.',
                'source'      => self::ANALYSIS_NAMESPACE.'Architecture\\Cohesion::resolve',
                'analysis'    => 'cohesion',
            ],
            'cohesion_methods' => [
                'type'        => 'number',
                'unit'        => 'methods',
                'description' => 'Number of methods in the composed cohesion graph; includes known traits and parents, excludes constructors, static and abstract methods.',
                'source'      => self::ANALYSIS_NAMESPACE.'Architecture\\Cohesion::resolve',
                'analysis'    => 'cohesion',
            ],
            'cohesion_unknown' => [
                'type'        => 'number',
                'unit'        => 'unresolved relationships',
                'description' => 'Count of distinct unresolved relationship reasons. A positive value means observed disconnected groups do not prove actual separation.',
                'source'      => self::ANALYSIS_NAMESPACE.'Architecture\\Cohesion::resolve',
                'analysis'    => 'cohesion',
            ],
            'tcc_pairs' => [
                'type'        => 'number',
                'unit'        => 'method pairs',
                'description' => 'Pairs of public eligible methods sharing a literal field directly. Calls do not count; read together with tcc_possible_pairs and cohesion_unknown.',
                'source'      => self::ANALYSIS_NAMESPACE.'Architecture\\Cohesion::resolve',
                'analysis'    => 'cohesion',
            ],
            'tcc_possible_pairs' => [
                'type'        => 'number',
                'unit'        => 'method pairs',
                'description' => 'Public eligible method count n*(n-1)/2. TCC is tcc_pairs divided by this value; with zero possible pairs it is undefined, not perfect cohesion.',
                'source'      => self::ANALYSIS_NAMESPACE.'Architecture\\Cohesion::resolve',
                'analysis'    => 'cohesion',
            ],

            'loc' => [
                'type'        => 'number',
                'unit'        => 'logical lines',
                'description' => 'Logical lines in the type declaration, excluding blank/comment-only lines.',
                'source'      => self::ANALYSIS_NAMESPACE.'StructureVisitor::metrics',
                'analysis'    => null,
            ],
            'methods' => [
                'type'        => 'number',
                'unit'        => 'methods',
                'description' => 'Methods declared directly in this type.',
                'source'      => self::ANALYSIS_NAMESPACE.'StructureVisitor::metrics',
                'analysis'    => null,
            ],
            'properties' => [
                'type'        => 'number',
                'unit'        => 'properties',
                'description' => 'Effective property identities including known parents and traits in project checks.',
                'source'      => self::ANALYSIS_NAMESPACE.'ProjectFacts::resolveClasses',
                'analysis'    => null,
            ],
            'public_methods' => [
                'type'        => 'number',
                'unit'        => 'methods',
                'description' => 'Effective public method names including known parents, trait aliases and visibility adaptations.',
                'source'      => self::ANALYSIS_NAMESPACE.'ProjectFacts::resolveClasses',
                'analysis'    => null,
            ],
            'dependencies' => [
                'type'        => 'number',
                'unit'        => 'dependencies',
                'description' => 'Number of directly declared constructor parameters, including untyped, scalar and promoted parameters.',
                'source'      => self::ANALYSIS_NAMESPACE.'StructureVisitor::metrics',
                'analysis'    => null,
            ],
            'efferent_coupling' => [
                'type'        => 'number',
                'unit'        => 'types',
                'description' => 'Distinct referenced external types found in static PHP syntax; dynamic names cannot be resolved.',
                'source'      => self::ANALYSIS_NAMESPACE.'EfferentCouplingVisitor::couplingCountsByClass',
                'analysis'    => 'coupling',
            ],
            'traits' => [
                'type'        => 'number',
                'unit'        => 'traits',
                'description' => 'Direct trait uses counted for this type.',
                'source'      => self::ANALYSIS_NAMESPACE.'StructureVisitor::metrics',
                'analysis'    => null,
            ],
            'interfaces' => [
                'type'        => 'number',
                'unit'        => 'interfaces',
                'description' => 'Effective implemented interfaces including known parent interfaces and classes.',
                'source'      => self::ANALYSIS_NAMESPACE.'ProjectFacts::resolveClasses',
                'analysis'    => null,
            ],
            'namespace_depth' => [
                'type'        => 'number',
                'unit'        => 'segments',
                'description' => 'Number of namespace segments; the global namespace has depth zero.',
                'source'      => self::ANALYSIS_NAMESPACE.'StructureVisitor::metrics',
                'analysis'    => null,
            ],
            'path' => [
                'type'        => 'string',
                'unit'        => 'text',
                'description' => 'File path with forward slashes.',
                'source'      => self::ANALYSIS_NAMESPACE.'FileFacts::rows',
                'analysis'    => null,
            ],
            'name' => [
                'type'        => 'string',
                'unit'        => 'text',
                'description' => 'Qualified type or callable name.',
                'source'      => self::ANALYSIS_NAMESPACE.'FileFacts::rows',
                'analysis'    => null,
            ],
            'namespace' => [
                'type'        => 'string',
                'unit'        => 'text',
                'description' => 'Declared namespace; empty for the global namespace.',
                'source'      => self::ANALYSIS_NAMESPACE.'FileFacts::rows',
                'analysis'    => null,
            ],
            'depends_on' => [
                'type'        => 'dependencies',
                'unit'        => 'type names',
                'description' => 'Referenced static types, resolved using imports; includes attributes. Supports glob matching.',
                'source'      => self::ANALYSIS_NAMESPACE.'EfferentCouplingVisitor::dependenciesByClass',
                'analysis'    => 'coupling',
            ],
        ],
        'method' => [
            'cognitive_complexity' => [
                'type'        => 'number',
                'unit'        => 'points (Soda PHP cognitive v1)',
                'description' => 'Starts at zero; structural nesting, boolean runs and syntactic direct recursion. Named callable expression rows exclude nested callable bodies.'
                    .' MaxCognitiveComplexity additionally checks separately collected anonymous scopes. Mutual/dynamic recursion is not resolved; this is not Sonar score compatibility.',
                'source'      => self::ANALYSIS_NAMESPACE.'Complexity\\CognitiveComplexity::collect',
                'analysis'    => 'cognitive',
            ],
            'loc' => [
                'type'        => 'number',
                'unit'        => 'logical lines',
                'description' => 'Logical lines in the callable declaration, excluding blank/comment-only lines.',
                'source'      => self::ANALYSIS_NAMESPACE.'StructureVisitor::metrics',
                'analysis'    => null,
            ],
            'args' => [
                'type'        => 'number',
                'unit'        => 'parameters',
                'description' => 'Declared parameters, including promoted parameters; variadic parameters count as one.',
                'source'      => self::ANALYSIS_NAMESPACE.'StructureVisitor::metrics',
                'analysis'    => null,
            ],
            'complexity' => [
                'type'        => 'number',
                'unit'        => 'paths',
                'description' => 'Cyclomatic complexity starts at 1. Nested callable/class bodies are excluded from the owner.',
                'source'      => self::ANALYSIS_NAMESPACE.'ComplexityVisitor::complexity',
                'analysis'    => 'complexity',
            ],
            'nesting' => [
                'type'        => 'number',
                'unit'        => 'levels',
                'description' => 'Maximum control nesting attributed to this callable; nested callable scopes are separate.',
                'source'      => self::ANALYSIS_NAMESPACE.'CallableMetricsVisitor::nestingByMethod',
                'analysis'    => 'nesting',
            ],
            'returns' => [
                'type'        => 'number',
                'unit'        => 'statements',
                'description' => 'Return statements belonging to this callable, excluding nested functions and closures.',
                'source'      => self::ANALYSIS_NAMESPACE.'CallableMetricsVisitor::returnsByMethod',
                'analysis'    => 'returns',
            ],
            'try_catch' => [
                'type'        => 'number',
                'unit'        => 'constructs',
                'description' => 'Try/catch constructs belonging to this callable, excluding nested callable scopes.',
                'source'      => self::ANALYSIS_NAMESPACE.'CallableMetricsVisitor::tryCatchCountsByMethod',
                'analysis'    => 'tryCatch',
            ],
            'path' => [
                'type'        => 'string',
                'unit'        => 'text',
                'description' => 'File path with forward slashes.',
                'source'      => self::ANALYSIS_NAMESPACE.'FileFacts::rows',
                'analysis'    => null,
            ],
            'name' => [
                'type'        => 'string',
                'unit'        => 'text',
                'description' => 'Qualified type or callable name.',
                'source'      => self::ANALYSIS_NAMESPACE.'FileFacts::rows',
                'analysis'    => null,
            ],
            'namespace' => [
                'type'        => 'string',
                'unit'        => 'text',
                'description' => 'Declared namespace; empty for the global namespace.',
                'source'      => self::ANALYSIS_NAMESPACE.'FileFacts::rows',
                'analysis'    => null,
            ],
        ],
    ];

    /**
     * Describe every supported expression field from the same schema used by the compiler.
     *
     * @return array{file: array<string, Fact>, class: array<string, Fact>, method: array<string, Fact>}
     */
    public static function all(): array
    {
        return self::SCHEMA;
    }
}
