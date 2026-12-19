<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use Cosmira\Soda\Analysis\Architecture\Cohesion;
use Cosmira\Soda\Analysis\Complexity\CognitiveComplexity;
use Cosmira\Soda\Analysis\Composition\ClassBehaviorFacts;
use Cosmira\Soda\Analysis\Design\DesignEvidence;
use Cosmira\Soda\Analysis\Frameworks\LaravelMiddlewareContracts;
use Cosmira\Soda\Analysis\Representation\RepresentationFacts;
use Cosmira\Soda\Analysis\Usage\ForwardedConstruction;
use Cosmira\Soda\Analysis\Usage\ParameterInputFacts;
use Cosmira\Soda\Analysis\Usage\UnusedMethodDeclarations;
use PhpParser\Node;
use PhpParser\NodeFinder;

/**
 * Collect optional design facts after names and ordinary structural metrics are resolved.
 *
 * @phpstan-import-type FileMetrics from FileFacts
 * @phpstan-import-type Collected from RepresentationFacts
 * @phpstan-import-type TerminalOutcomes from FileFacts
 */
trait CollectsDesignFacts
{
    use ForwardedConstruction;

    /**
     * PHP-Parser leaves a global fallback for unqualified calls. Unconditional declarations
     * in this file take precedence even when the call precedes the declaration.
     *
     * @param list<Node>          $nodes
     * @param array<string, bool> $functions
     */
    private static function resolveLocalCalls(array $nodes, array $functions): void
    {
        foreach ((new NodeFinder)->findInstanceOf($nodes, Node\Expr\FuncCall::class) as $call) {
            /** @var Node\Name|null $local */
            $local = $call->name->getAttribute('namespacedName');
            $unconditional = $local === null ? null : ($functions[$local->toLowerString()] ?? null);
            if ($local === null || $unconditional === null) {
                continue;
            }

            if (! $unconditional) {
                $call->setAttribute('sodaConditionalFunction', true);

                continue;
            }

            $local->setAttribute('parent', $call);
            $call->name = $local;
        }
    }

    /**
     * Collect optional design measurements without changing legacy structural counts.
     *
     * @param FileMetrics       $metrics
     * @param list<Node>        $nodes
     * @param list<string>|null $required
     *
     * @throws ParserException
     *
     * @phpstan-return FileMetrics
     */
    private static function designMetrics(array $metrics, array $nodes, ?array $required): array
    {
        $measured = self::isRequired($required, 'cognitive') ? self::cognitiveMetrics($metrics, $nodes) : $metrics;

        if (self::isRequired($required, 'parameterContracts', 'parameterInputs', 'modeSelections', 'factoryConstruction')) {
            $measured['parameterContracts'] = InheritedParameterContracts::collect($nodes);
        }

        $measured = self::parameterMetrics($measured, $nodes, $required);

        $measured['ownerDesign'] = self::isRequired($required, 'ownerDesign') ? DesignEvidence::collect($nodes) : [];

        $measured['classBehavior'] = self::isRequired($required, 'classBehavior') ? ClassBehaviorFacts::collect($nodes) : [];

        $measured['privateState'] = self::isRequired($required, 'privateState') ? PrivateStateFacts::collect($nodes) : [];

        $measured['interfaceUsage'] = self::isRequired($required, 'interfaceUsage') ? InterfaceFacts::collect($nodes) : [];

        $measured['methodUsage'] = self::isRequired($required, 'methodUsage') ? UnusedMethodDeclarations::collect($nodes) : [];

        $measured['cohesion'] = self::isRequired($required, 'cohesion') ? (new Cohesion)->collect($nodes) : [];

        return self::representationMetrics(self::factoryMetrics($measured, $nodes, $required), $nodes, $required);
    }

    /**
     * Inherited signatures protect only positions in the declared contract.
     *
     * @param FileMetrics       $measured
     * @param list<Node>        $nodes
     * @param list<string>|null $required
     *
     * @return FileMetrics
     */
    private static function parameterMetrics(array $measured, array $nodes, ?array $required): array
    {
        $inputs = self::isRequired($required, 'parameterInputs');
        $modes = self::isRequired($required, 'modeSelections');
        $arguments = self::isRequired($required, 'argumentContracts');
        if (! $inputs && ! $modes && ! $arguments) {
            return $measured;
        }

        $streams = NativeStreamContract::signatures($nodes);
        if ($arguments) {
            $measured['argumentContracts'] = $streams;
        }

        if ($inputs) {
            $measured['parameterInputs'] = ParameterInputFacts::unused($nodes, $streams);
            $measured['registeredMiddleware'] = LaravelMiddlewareContracts::collect($nodes);
        }

        if ($modes) {
            $measured['modeDeclarations'] = (new Cohesion)->methodOrigins($nodes, $streams);
            $measured['modeSelections'] = ParameterInputFacts::modeSelections($nodes);
        }

        return $measured;
    }

    /**
     * Construction diagnostics wait for incoming calls from the complete project.
     *
     * @param FileMetrics       $metrics
     * @param list<Node>        $nodes
     * @param list<string>|null $required
     *
     * @return FileMetrics
     */
    private static function factoryMetrics(array $metrics, array $nodes, ?array $required): array
    {
        if (self::isRequired($required, 'factoryConstruction')) {
            $metrics['factoryConstruction'] = self::factoryConstruction($nodes);
        }

        return $metrics;
    }

    /**
     * Keep representation flow opt-in while collecting its compact syntax facts.
     *
     * @param FileMetrics       $metrics
     * @param list<Node>        $nodes
     * @param list<string>|null $required
     *
     * @return FileMetrics
     */
    private static function representationMetrics(array $metrics, array $nodes, ?array $required): array
    {
        $representation = self::isRequired($required, 'representationFlow');
        $outcomes = self::isRequired($required, 'terminalOutcomes');
        if ($representation || $outcomes) {
            $facts = RepresentationFacts::collect($nodes);
            if ($representation) {
                $metrics['representationFlow'] = $facts;
            }

            if ($outcomes) {
                $metrics['terminalOutcomes'] = self::terminalOutcomes($facts);
            }
        }

        return $metrics;
    }

    /**
     * Standard checks retain only declaration outcomes and call sites, not the research IR.
     *
     * @param Collected $facts
     *
     * @return TerminalOutcomes
     */
    private static function terminalOutcomes(array $facts): array
    {
        $types = [];
        foreach ($facts['types'] as $name => $type) {
            $types[$name] = ['declared' => $type['declared'], 'standalone' => $type['standalone']];
        }

        $callables = [];
        foreach ($facts['callables'] as $name => $callable) {
            $parameters = $callable['parameters'];
            $last = end($parameters);
            $required = 0;
            foreach ($parameters as $index => $parameter) {
                if ($parameter['default'] !== null || $parameter['variadic']) {
                    continue;
                }

                $required = $index + 1;
            }

            $callables[$name] = ['class' => $callable['class'], 'terminal' => $callable['terminal'],
                'static'                 => $callable['static'], 'visibility' => $callable['visibility'],
                'required'               => $required, 'maximum' => ($last['variadic'] ?? false) ? null : count($parameters)];
        }

        return ['types' => $types, 'callables' => $callables, 'catches' => $facts['catchCalls'], 'returnedCatches' => $facts['returnedCatches']];
    }

    /**
     * Store named measurements once and keep anonymous scopes outside legacy rule rows.
     *
     * @param FileMetrics $metrics
     * @param list<Node>  $nodes
     *
     * @phpstan-return FileMetrics
     */
    private static function cognitiveMetrics(array $metrics, array $nodes): array
    {
        $methods = $metrics['methods'];
        $extras = [];
        foreach ((new CognitiveComplexity)->collect($nodes) as $name => $cognitive) {
            if (array_key_exists($name, $methods)) {
                $methods[$name] += $cognitive;

                continue;
            }

            $extras[$name] = $cognitive;
        }

        $metrics['methods'] = $methods;
        $metrics['cognitiveExtras'] = $extras;

        return $metrics;
    }

    /**
     * Null requests every analysis; an explicit list selects both visitors and derived facts.
     *
     * @param list<string>|null $required
     */
    private static function isRequired(?array $required, string ...$analyses): bool
    {
        return $required === null || array_intersect($required, $analyses) !== [];
    }
}
