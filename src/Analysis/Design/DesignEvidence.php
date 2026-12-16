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
    use ForeignDecisionEvidence;
    use ForeignUpdateEvidence;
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
        $decisions = [];
        $updates = [];
        $sequences = [];
        $invocations = [];
        $declarations = (new NodeFinder)->find($nodes, static fn (Node $node): bool => $node instanceof Stmt\Class_ || $node instanceof Node\FunctionLike);
        foreach ($declarations as $declaration) {
            if ($declaration instanceof Stmt\Class_ && $declaration->name instanceof Node\Identifier) {
                $name = CallableIdentity::type($declaration);
                $types[strtolower($name)] ??= $evidence->type($declaration, $name);
            }

            if (! $declaration instanceof Stmt\ClassMethod && ! $declaration instanceof Stmt\Function_) {
                continue;
            }

            $identity = CallableIdentity::name($declaration);
            [$questions, $changes] = $evidence->foreignState($declaration, $identity);
            array_push($decisions, ...$questions);
            array_push($updates, ...$changes);
            array_push($sequences, ...$evidence->sequences($declaration, $identity));
            array_push($invocations, ...$evidence->invocations($declaration));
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
     * @param array<string, array{ownerDesign?: OwnerFacts|array{}, typeDeclarations?: list<string>, ...}> $files
     *
     * @return array<string, OwnerType&array{file: string, ...}>
     */
    public static function types(array $files): array
    {
        $types = [];
        $names = [];
        foreach ($files as $file => $metrics) {
            array_push($names, ...($metrics['typeDeclarations'] ?? []));
            $design = $metrics['ownerDesign'] ?? [];
            foreach ($design['types'] ?? [] as $key => $type) {
                $type['file'] = $file;
                $types[$key] = $type;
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
