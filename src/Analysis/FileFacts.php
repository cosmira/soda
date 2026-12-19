<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use Cosmira\Soda\Analysis\Naming\CompoundVariableNameOccurrence;
use Cosmira\Soda\Analysis\Usage\ParameterInputFacts;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\NodeVisitor\ParentConnectingVisitor;

/**
 * Class/trait measurements and their declared relationships share one row.
 * Relationship fields are optional while base metrics are being collected.
 *
 * @phpstan-import-type TraitGroup from \Cosmira\Soda\Analysis\Composition\BehaviorComposition
 * @phpstan-import-type BehaviorTypes from \Cosmira\Soda\Analysis\Composition\BehaviorComposition
 * @phpstan-import-type FactoryFacts from \Cosmira\Soda\Rules\Structure\ForwardedConstruction
 * @phpstan-import-type InterfaceUsage from InterfaceFacts
 * @phpstan-import-type ParameterTypes from InheritedParameterContracts
 * @phpstan-import-type ModeSelection from ParameterInputFacts
 * @phpstan-import-type ParameterInput from ParameterInputFacts
 * @phpstan-import-type Collected from \Cosmira\Soda\Analysis\Representation\RepresentationFacts
 * @phpstan-import-type CatchCall from \Cosmira\Soda\Analysis\Representation\RepresentationCallSyntax
 *
 * @phpstan-type TerminalType array{declared: bool, standalone: bool}
 * @phpstan-type TerminalCallable array{class: ?string, terminal: bool, static: bool, visibility: string, required: int, maximum: int}
 * @phpstan-type TerminalOutcomes array{
 *     types: array<string, TerminalType>, callables: array<string, TerminalCallable>,
 *     catches: array<int, CatchCall>, returnedCatches: array<int, true>
 * }
 * @phpstan-type ConstructorInput array{target: string, parameter: string, line: int}
 * @phpstan-type ClassFacts array{
 *   construction: list<ConstructorInput>|null,
 *   method_groups?: int, cohesion_methods?: int, cohesion_unknown?: int, tcc_pairs?: int, tcc_possible_pairs?: int,
 *   kind: 'class'|'trait', line: int, loc: int, methods: int, properties: int,
 *   public_methods: int, dependencies: int, efferent_coupling: int,
 *   traits: int, interfaces: int, namespace: string, namespace_depth: int,
 *   depends_on?: list<string>, parent?: string,
 *   concrete_method_names?: list<string>, abstract_method_names?: list<string>, trait_method_aliases?: array<string, string>,
 *   public_method_names?: list<string>, property_keys?: list<string>,
 *   trait_groups?: list<TraitGroup>, trait_names?: list<string>, interface_names?: list<string>,
 *   public_trait_aliases?: list<string>, hidden_trait_methods?: list<string>
 * }
 * @phpstan-type MethodFacts array{
 *   line: int, loc: int, args: int, readonlyDataFields?: int, name?: string, cognitive_complexity?: int,
 *   cognitive_contributions?: list<array{line: int, increment: int, reason: string}>,
 *   complexity?: int, nesting?: int, nesting_line?: int|null,
 *   returns?: int, try_catch?: int,
 *   boolean_conditions?: list<array{line: int, count: int}>
 * }
 * @phpstan-type NamingMethod array{
 *   name: string, methodName: string, class: string|null,
 *   firstParamType: string|null, returnType: string|null, line: int,
 *   isPublic: bool, hasOverrideAttribute: bool, declarationStart?: int,
 *   hasUnresolvedNameContract?: bool, hasNativeNameContract?: bool, occupiedMethods?: list<string>
 * }
 * @phpstan-type NamingDeclaration array{name: string, start: int, private: bool, abstract: bool}
 * @phpstan-type NamingType array{
 *   name: string, kind: 'class'|'trait'|'interface', line: int,
 *   inherits: list<string>, methods: list<string>,
 *   methodDeclarations?: array<string, NamingDeclaration>,
 *   unconditional?: bool, ambiguous?: bool, traits?: list<string>, traitsResolved?: bool
 * }
 * @phpstan-type NamingFacts array{
 *   classes: list<array{class: string, line: int}>,
 *   methods: list<NamingMethod>, types: list<NamingType>, existingTypes?: list<string>
 * }
 * @phpstan-type LocatedCallable array{line: int, method: string|null, class: string|null}
 * @phpstan-type AskThenTell array{
 *   line: int, method: string|null, class: string|null,
 *   receiver: string, question: string, command: string
 * }
 *
 * @phpstan-import-type OwnerFacts from \Cosmira\Soda\Analysis\Design\DesignEvidence
 * @phpstan-import-type CognitiveRow from \Cosmira\Soda\Analysis\Complexity\CognitiveComplexity
 * @phpstan-import-type ComplexCondition from \Cosmira\Soda\Analysis\Complexity\ComplexControlConditionVisitor
 * @phpstan-import-type ElseBranch from \Cosmira\Soda\Analysis\Complexity\ElseBranchVisitor
 * @phpstan-import-type Declaration from \Cosmira\Soda\Analysis\Usage\UnusedMethodDeclarations
 * @phpstan-import-type Forwarders from \Cosmira\Soda\Analysis\Usage\MemberReferences
 * @phpstan-import-type PrivateState from PrivateStateFacts
 *
 * @phpstan-type FileMetrics array{
 *   constantOwners?: array<string, array<string, string>>,
 *   constantReads?: list<array{class: string, name: string, line: int}>,
 *   forwardingArrows?: Forwarders,
 *   typeDependencies?: array<string, list<string>>,
 *   staticAccessors?: list<array{class: string|null, method: string, line: int}>,
 *   representationFlow?: Collected,
 *   terminalOutcomes?: TerminalOutcomes,
 *   registeredMiddleware?: array<string, true>,
 *   parameterInputs?: list<ParameterInput>, parameterContracts?: ParameterTypes,
 *   modeSelections?: list<ModeSelection>, modeDeclarations?: array<string, array>,
 *   argumentContracts?: array<string, int>,
 *   methodFingerprints?: list<array{key: string, names: list<string>, size: int, usesOwner: bool, class: string, method: string, line: int}>,
 *   ownerDesign?: OwnerFacts|array{},
 *   classBehavior?: BehaviorTypes, factoryConstruction?: FactoryFacts,
 *   privateState?: array<string, PrivateState>,
 *   interfaceUsage?: InterfaceUsage|array{},
 *   methodUsage?: list<Declaration>,
 *   cohesion?: BehaviorTypes,
 *   namespaceFunctions?: array<string, bool>,
 *   typeDeclarations?: list<string>, file_loc: int, classes_count: int, cognitiveExtras?: array<string, CognitiveRow>,
 *   classes: array<string, ClassFacts>, methods: array<string, MethodFacts>,
 *   namespaces: array<string, int>, interfaceParents: array<string, list<string>>,
 *   naming?: NamingFacts|array{}, compoundVariableNames?: list<CompoundVariableNameOccurrence>,
 *   emptyCatches?: list<LocatedCallable>, elseBranches?: list<ElseBranch>,
 *   complexControlConditions?: list<ComplexCondition>,
 *   askThenTell?: list<AskThenTell>,
 *   todoFixme?: list<array{line: int, kind: string, text: string}>,
 *   commentedCode?: list<array{line: int, text: string}>
 * }
 * @phpstan-type ExpressionRow array{
 *   name?: string, line?: int|null, nesting_line?: int|null, args?: int, readonlyDataFields?: int,
 *   public_methods?: int, public_method_names?: list<string>,
 *   cognitive_contributions?: list<array{line: int, increment: int, reason: string}>,
 *   ...<string, int|string|null|list<string>|list<array{line: int, count: int}>>
 * }
 *
 * Optional fields describe collection stages: structure precedes optional
 * measurements, comments are collected after AST facts, and project storage
 * drops compound variable occurrences. An unrequested analysis yields an empty
 * list (or documented zero/base method metric), never an invented measurement.
 */
final readonly class FileFacts
{
    /**
     * Lexical checks follow parent links without modifying the caller’s syntax tree.
     *
     * @var list<Node>
     */
    public array $nodes;

    /**
     * Keep the source and AST only for the lifetime of the current file's checks.
     *
     * @param list<Node>  $nodes
     * @param FileMetrics $metrics
     * @param string      $path    Source file path associated with these collected facts.
     * @param string      $source  PHP source text used to collect these file facts.
     */
    public function __construct(
        public string $path,
        public string $source,
        array $nodes,
        public array $metrics,
    ) {
        if (self::hasParents($nodes)) {
            $this->nodes = $nodes;

            return;
        }

        $traverser = new NodeTraverser(new CloningVisitor, new ParentConnectingVisitor);
        $this->nodes = array_values($traverser->traverse($nodes));
        foreach ($this->nodes as $root) {
            $root->setAttribute('parent', null);
        }
    }

    /**
     * A transformed tree can mix linked declarations and freshly parsed statements.
     *
     * @param array<array-key, mixed> $nodes
     */
    private static function hasParents(array $nodes, ?Node $owner = null): bool
    {
        foreach ($nodes as $node) {
            if (! $node instanceof Node) {
                continue;
            }

            if ($node->getAttribute('parent') !== $owner) {
                return false;
            }

            $fields = get_object_vars($node);
            foreach ($node->getSubNodeNames() as $field) {
                $child = $fields[$field] ?? self::nullSubNode($node, $fields, $field);
                if ($child instanceof Node) {
                    $child = [$child];
                }

                if (is_array($child) && ! self::hasParents($child, $node)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Optional syntax children are explicit nulls; a missing field is a broken node.
     *
     * @param array<array-key, mixed> $fields
     */
    private static function nullSubNode(Node $node, array $fields, string $field): null
    {
        if (! array_key_exists($field, $fields)) {
            throw new \LogicException(sprintf('Missing AST field %s::%s.', $node->getType(), $field));
        }

        return null;
    }

    /**
     * Expose expression rows without duplicating the stored method/class facts.
     *
     * @return iterable<ExpressionRow>
     */
    public function rows(string $scope): iterable
    {
        if ($scope === 'file') {
            yield [
                'path'    => str_replace('\\', '/', $this->path),
                'loc'     => $this->metrics['file_loc'],
                'classes' => $this->metrics['classes_count'],
            ];

            return;
        }

        $key = $scope === 'class' ? 'classes' : 'methods';
        foreach ($this->metrics[$key] as $name => $row) {
            unset($row['construction'], $row['trait_groups'], $row['trait_method_aliases'], $row['abstract_method_names']);
            [$owner] = explode('::', $name);
            $separator = strrpos($owner, '\\');
            yield [
                ...$row,
                'path'      => str_replace('\\', '/', $this->path),
                'name'      => $row['name'] ?? $name,
                'namespace' => $row['namespace'] ?? ($separator === false ? '' : substr($owner, 0, $separator)),
            ];
        }
    }
}
