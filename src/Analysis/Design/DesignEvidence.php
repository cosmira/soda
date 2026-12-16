<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Design;

use Cosmira\Soda\Analysis\CallableIdentity;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Collects bounded design evidence while the shared resolved AST is available.
 * Project checks retain only scalar rows, never source trees or parser instances.
 *
 * @phpstan-import-type Decision from ForeignDecisionEvidence
 * @phpstan-import-type Update from ForeignUpdateEvidence
 * @phpstan-import-type Sequence from ConfigurationEvidence
 * @phpstan-import-type Invocation from ConfigurationEvidence
 * @phpstan-import-type OwnerType from OwnerStateEvidence
 *
 * @phpstan-type OwnerFacts array{
 *     types: array<string, OwnerType>, decisions: list<Decision>, updates: list<Update>,
 *     sequences: list<Sequence>, invocations: list<Invocation>
 * }
 *
 * @internal
 */
final class DesignEvidence
{
    use ConfigurationEvidence;
    use ForeignDecisionEvidence;
    use ForeignUpdateEvidence;
    use OwnerAccessors;
    use OwnerRelations;
    use OwnerStateEvidence;

    /**
     * Record local concrete types and independent callable scenarios.
     *
     * @param list<Node> $nodes
     *
     * @return OwnerFacts
     */
    public static function collect(array $nodes): array
    {
        $evidence = new self;
        $types = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, Stmt\Class_::class) as $class) {
            if ($class->name === null) {
                continue;
            }

            $name = CallableIdentity::type($class);
            $types[strtolower($name)] ??= $evidence->type($class, $name);
        }

        $decisions = [];
        $updates = [];
        $sequences = [];
        $invocations = [];
        foreach ((new NodeFinder)->find($nodes, static fn (Node $node): bool => $node instanceof Stmt\ClassMethod || $node instanceof Stmt\Function_) as $callable) {
            $identity = CallableIdentity::name($callable);
            [$questions, $changes] = $evidence->foreignState($callable, $identity);
            array_push($decisions, ...$questions);
            array_push($updates, ...$changes);
            array_push($sequences, ...$evidence->sequences($callable, $identity));
            array_push($invocations, ...$evidence->invocations($callable));
        }

        return ['types' => $types, 'decisions' => $decisions, 'updates' => $updates, 'sequences' => $sequences, 'invocations' => $invocations];
    }

    /**
     * Decisions and updates must agree on which aliases still denote the same owner.
     *
     * @return array{list<Decision>, list<Update>}
     */
    private function foreignState(Stmt\ClassMethod|Stmt\Function_ $callable, string $identity): array
    {
        $statements = $callable->stmts ?? [];
        $assignments = $this->assignedVariables($statements);
        if ($assignments === null) {
            return [[], []];
        }

        $context = [
            'name'    => $identity, 'bindings' => $this->receiverBindings($callable, $assignments),
            'numeric' => $this->numericUpdateInputs($callable->params, $assignments),
        ];
        $decisions = [];
        $updates = [];
        foreach ($statements as $statement) {
            $context['bindings'] = $this->withReceiverAlias($statement, $context['bindings'], $assignments);
            foreach ($this->bodyNodes([$statement]) as $node) {
                $decision = $this->foreignDecision($node, $context['bindings'], $identity);
                if ($decision !== null) {
                    $decisions[] = $decision;
                }

                $call = $node instanceof Stmt\Expression ? $this->directCall($node) : null;
                $update = $this->foreignUpdate($call, $context);
                if ($update !== null) {
                    $updates[] = $update;
                }
            }
        }

        return [$decisions, $updates];
    }

    /**
     * Attach file provenance while building an unambiguous project type index.
     *
     * @param array<string, array{ownerDesign?: OwnerFacts, typeDeclarations?: list<string>, ...}> $files
     *
     * @return array<string, OwnerType&array{file: string, ...}>
     */
    public static function types(array $files): array
    {
        $types = [];
        $names = [];
        foreach ($files as $file => $metrics) {
            $design = $metrics['ownerDesign'] ?? [];
            array_push($names, ...($metrics['typeDeclarations'] ?? []));
            foreach ($design['types'] ?? [] as $key => $type) {
                $types[$key] = [...$type, 'file' => $file];
            }
        }

        return array_intersect_key($types, array_filter(array_count_values($names), static fn (int $count): bool => $count === 1));
    }

    /**
     * Keep each rule's discovery order in the report.
     *
     * @param array<array-key, array{name: string, file: string, line: int, ...}> $rows
     */
    public static function locations(array $rows): string
    {
        $locations = [];
        foreach ($rows as $row) {
            $locations[] = $row['name'].' at '.$row['file'].':'.$row['line'];
        }

        return implode('; ', $locations);
    }
}
