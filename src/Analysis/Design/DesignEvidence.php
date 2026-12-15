<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Design;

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
 *     declarations: list<string>, types: array<string, OwnerType>, decisions: list<Decision>, updates: list<Update>,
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
        [$declarations, $types] = $evidence->declarations($nodes);
        $decisions = [];
        $updates = [];
        $sequences = [];
        $invocations = [];
        foreach ((new NodeFinder)->find($nodes, static fn (Node $node): bool => $node instanceof Stmt\ClassMethod || $node instanceof Stmt\Function_) as $callable) {
            $identity = $evidence->identity($callable);
            [$questions, $changes] = $evidence->foreignState($callable, $identity);
            array_push($decisions, ...$questions);
            array_push($updates, ...$changes);
            array_push($sequences, ...$evidence->sequences($callable, $identity));
            array_push($invocations, ...$evidence->invocations($callable));
        }

        return ['declarations' => $declarations, 'types' => $types, 'decisions' => $decisions, 'updates' => $updates, 'sequences' => $sequences, 'invocations' => $invocations];
    }

    /**
     * Keep repeated names even when only one declaration can supply class behavior.
     *
     * @param list<Node> $nodes
     *
     * @return array{list<string>, array<string, OwnerType>}
     */
    private function declarations(array $nodes): array
    {
        $declarations = [];
        $types = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, Stmt\ClassLike::class) as $class) {
            if ($class->name === null) {
                continue;
            }

            $name = ($class->namespacedName ?? $class->name)->toString();
            $key = strtolower($name);
            $declarations[] = $key;
            if ($class instanceof Stmt\Class_) {
                $types[$key] ??= $this->type($class, $name);
            }
        }

        return [$declarations, $types];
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
     * Preserve lexical ownership so repeated calls in one method count only once.
     */
    private function identity(Stmt\ClassMethod|Stmt\Function_ $callable): string
    {
        $parent = $callable->getAttribute('parent');
        if ($parent instanceof Stmt\Class_ && ! $parent->isAnonymous()) {
            $name = isset($parent->namespacedName) ? $parent->namespacedName->toString() : $parent->name->toString();

            return $name.'::'.$callable->name->toString();
        }

        return isset($callable->namespacedName) ? $callable->namespacedName->toString() : $callable->name->toString().'@'.$callable->getStartLine();
    }

    /**
     * Attach file provenance while building an unambiguous project type index.
     *
     * @param array<string, array{ownerDesign?: OwnerFacts, ...}> $files
     *
     * @return array<string, OwnerType&array{file: string, ...}>
     */
    public static function types(array $files): array
    {
        $types = [];
        $names = [];
        foreach ($files as $file => $metrics) {
            $design = $metrics['ownerDesign'] ?? [];
            array_push($names, ...($design['declarations'] ?? []));
            foreach ($design['types'] ?? [] as $key => $type) {
                $types[$key] = [...$type, 'file' => $file];
            }
        }

        return array_intersect_key($types, array_filter(array_count_values($names), static fn (int $count): bool => $count === 1));
    }

    /**
     * Describe all evidence locations using stable source names and lines.
     */
    public static function locations(array $rows): string
    {
        return implode('; ', array_map(static fn (array $row): string => $row['name'].' at '.$row['file'].':'.$row['line'], $rows));
    }
}
