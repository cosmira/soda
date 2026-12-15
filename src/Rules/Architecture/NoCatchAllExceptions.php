<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\Complexity\StatementLists;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * @phpstan-import-type CatchCall from \Cosmira\Soda\Analysis\Representation\RepresentationCallSyntax
 * @phpstan-import-type TerminalType from FileFacts
 * @phpstan-import-type TerminalCallable from FileFacts
 *
 * @phpstan-type Declarations array{types: array<string, TerminalType>, callables: array<string, TerminalCallable|null>}
 */
#[Rule(
    label: 'Catch-all exceptions:',
    advice: 'Return an explicit fallback value, propagate or translate the failure; avoid silently continuing after a broad catch.',
)]
final class NoCatchAllExceptions extends Check
{
    /**
     * Only the two global types cover entire exception families.
     */
    private const BROAD_TYPES = ['throwable', 'exception'];

    /**
     * Preserve declared cleanup contracts that deliberately retain an earlier failure.
     *
     * @param list<string> $contracts Exact qualified Class::method identities; masks and inherited overrides do not match.
     */
    public function __construct(private readonly array $contracts = []) {}

    /**
     * Report each matching PHP construct at its original source position.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        $contracts = array_fill_keys(array_map(strtolower(...), $this->contracts), true);
        $nodes = (new NodeFinder)->findInstanceOf($file->nodes, Stmt\Catch_::class);
        $outcomes = $file->metrics['terminalOutcomes'] ?? [];
        $deferred = $outcomes['catches'] ?? [];
        $returned = $outcomes['returnedCatches'] ?? [];

        foreach ($nodes as $node) {
            $hasReturnedFallback = array_key_exists($node->getStartFilePos(), $returned) && ! $this->hasEnclosingFinally($node);
            if (! $this->isCatchAll($node) || $this->hasExplicitOutcome($node->stmts) || $hasReturnedFallback || array_key_exists($node->getStartFilePos(), $deferred)) {
                continue;
            }

            $identity = CallableIdentity::enclosingMethod($node);
            $key = $identity !== null ? strtolower($identity) : null;
            if ($key !== null && array_key_exists($key, $contracts)) {
                continue;
            }

            yield $this->violation($file->path, $node->getStartLine());
        }
    }

    /**
     * An enclosing finally may replace the sibling return, but an outer callable cannot do so.
     */
    private function hasEnclosingFinally(Node $node): bool
    {
        $parent = $node->getAttribute('parent');
        while ($parent instanceof Node && ! $parent instanceof Node\FunctionLike) {
            if ($parent instanceof Stmt\TryCatch && $parent->finally instanceof Node) {
                return true;
            }

            $parent = $parent->getAttribute('parent');
        }

        return false;
    }

    /**
     * Exact static targets are checked only after all selected source declarations are known.
     */
    public function checkProject(ProjectFacts $project): iterable
    {
        $declarations = $this->projectDeclarations($project);
        $contracts = array_fill_keys(array_map(strtolower(...), $this->contracts), true);
        foreach ($project->files as $file => $facts) {
            $outcomes = $facts['terminalOutcomes'] ?? [];
            yield from $this->deferredCatches($file, $outcomes['catches'] ?? [], $declarations, $contracts);
        }
    }

    /**
     * Duplicate source identities cannot establish a terminal target.
     *
     * @return Declarations
     */
    private function projectDeclarations(ProjectFacts $project): array
    {
        $types = [];
        $callables = [];
        foreach ($project->files as $facts) {
            $outcomes = $facts['terminalOutcomes'] ?? [];
            foreach ($outcomes['types'] ?? [] as $name => $type) {
                $types[$name] = array_key_exists($name, $types) ? ['declared' => false, 'standalone' => false] : $type;
            }

            foreach ($outcomes['callables'] ?? [] as $name => $callable) {
                $callables[$name] = array_key_exists($name, $callables) ? null : $callable;
            }
        }

        return ['types' => $types, 'callables' => $callables];
    }

    /**
     * Deferred catches retain their source order and the same exact contract exclusions.
     *
     * @param array<int, CatchCall> $catches
     * @param Declarations          $declarations
     * @param array<string, true>   $contracts
     *
     * @return iterable<Violation>
     */
    private function deferredCatches(string $file, array $catches, array $declarations, array $contracts): iterable
    {
        ['types' => $types, 'callables' => $callables] = $declarations;
        foreach ($catches as $catch) {
            $identity = strtolower($catch['identity'] ?? '');
            if (array_intersect($catch['types'], self::BROAD_TYPES) === [] || array_key_exists($identity, $contracts) || $this->hasTerminalTarget($catch, $types, $callables)) {
                continue;
            }

            yield $this->violation($file, $catch['line']);
        }
    }

    /**
     * Only an own public static body can discharge an explicitly named source call.
     *
     * @param CatchCall                            $catch
     * @param array<string, TerminalType>          $types
     * @param array<string, TerminalCallable|null> $callables
     */
    private function hasTerminalTarget(array $catch, array $types, array $callables): bool
    {
        $type = $types[$catch['class']] ?? null;
        if ($type === null || ! $type['declared'] || ! $type['standalone']) {
            return false;
        }

        $callable = $callables[$catch['class'].'::'.$catch['method']] ?? null;
        if ($callable === null || ! $callable['terminal']) {
            return false;
        }

        return $callable['static'] && $callable['visibility'] === 'public'
            && $catch['arity'] >= $callable['required'] && $catch['arity'] <= $callable['maximum'];
    }

    /**
     * Preserve the diagnostic fields for both immediate and project-deferred catches.
     */
    private function violation(string $file, int $line): Violation
    {
        return new Violation(rule: $this->id(), file: $file, value: 1, threshold: 0, line: $line,
            message: 'A broad catch continues without returning a value or throwing. Make the failure outcome explicit.');
    }

    /**
     * Compare resolved names so a local Exception cannot shadow the global type.
     */
    private function isCatchAll(Stmt\Catch_ $catch): bool
    {
        foreach ($catch->types as $type) {
            if (in_array($type->toLowerString(), self::BROAD_TYPES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Recognize catch bodies that explicitly return, throw, or otherwise handle failure.
     *
     * @param Stmt[] $statements Statements in the current catch scope.
     */
    private function hasExplicitOutcome(array $statements): bool
    {
        foreach ($statements as $statement) {
            if ($this->hasUnresolvedExit($statement)) {
                return false;
            }

            if (StatementLists::isExit($statement)) {
                return true;
            }

            if ($statement instanceof Stmt\If_ && $this->hasOutcomeInEveryBranch($statement)) {
                return true;
            }

            if ($statement instanceof Stmt\TryCatch && $this->hasOutcomeInEveryCatch($statement)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A bare return or escaping jump can bypass the fallback. Nested functions own their exits.
     */
    private function hasUnresolvedExit(Node $node, int $depth = 0): bool
    {
        if ($node instanceof Node\FunctionLike) {
            return false;
        }

        $kind = $node->getType();
        if ($node instanceof Stmt\Return_) {
            return ! $node->expr instanceof Node;
        }

        if (in_array($kind, ['Stmt_Break', 'Stmt_Continue'], true)) {
            $jump = get_object_vars($node);

            return ($jump['num']->value ?? 1) > $depth;
        }

        $local = in_array($kind, ['Stmt_For', 'Stmt_Foreach', 'Stmt_While', 'Stmt_Do', 'Stmt_Switch'], true);
        foreach (get_object_vars($node) as $value) {
            foreach (is_array($value) ? $value : [$value] as $child) {
                if ($child instanceof Node && $this->hasUnresolvedExit($child, $depth + (int) $local)) {
                    return true;
                }
            }
        }

        return $kind === 'Stmt_Goto';
    }

    /**
     * Require an explicit outcome in every branch, including else.
     */
    private function hasOutcomeInEveryBranch(Stmt\If_ $statement): bool
    {
        if (! $statement->else instanceof Node || ! $this->hasExplicitOutcome($statement->stmts)) {
            return false;
        }

        foreach ($statement->elseifs as $branch) {
            if (! $this->hasExplicitOutcome($branch->stmts)) {
                return false;
            }
        }

        return $this->hasExplicitOutcome($statement->else->stmts);
    }

    /**
     * Every normal and recovery path must finish before a following statement.
     */
    private function hasOutcomeInEveryCatch(Stmt\TryCatch $statement): bool
    {
        if ($statement->finally instanceof Node || ! $this->hasExplicitOutcome($statement->stmts)) {
            return false;
        }

        foreach ($statement->catches as $catch) {
            if (! $this->hasExplicitOutcome($catch->stmts)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Return the stable identifier used in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_catch_all_exceptions';
    }

    /**
     * Link scalar static-call bindings to source terminal declarations after file analysis.
     *
     * @return list<string>
     */
    #[\Override]
    public function requiredAnalyses(): array
    {
        return ['terminalOutcomes'];
    }
}
