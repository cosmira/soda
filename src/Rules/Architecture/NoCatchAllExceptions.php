<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\ClassFactsExtractor;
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
     * The same cleanup exemptions apply to immediate and project-deferred catches.
     *
     * @var array<string, true>
     */
    private readonly array $contracts;

    /**
     * Only the two global types cover entire exception families.
     */
    private const BROAD_TYPES = ['throwable', 'exception'];

    /**
     * Preserve declared cleanup contracts that deliberately retain an earlier failure.
     *
     * @param list<string> $contracts Exact qualified Class::method identities; masks and inherited overrides do not match.
     */
    public function __construct(array $contracts = [])
    {
        $this->contracts = array_fill_keys(array_map(strtolower(...), $contracts), true);
    }

    /**
     * Report each matching PHP construct at its original source position.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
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
            if ($key !== null && array_key_exists($key, $this->contracts)) {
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
        $child = $node;
        while (! $child instanceof Node\FunctionLike) {
            $attributes = $child->getAttributes();
            if (! (($attributes['parent'] ?? null) instanceof Node)) {
                break;
            }

            $parent = $attributes['parent'];
            if ($parent instanceof Stmt\TryCatch && $parent->finally instanceof Node && $parent->finally !== $child) {
                return true;
            }

            $child = $parent;
        }

        return false;
    }

    /**
     * Exact static targets are checked only after all selected source declarations are known.
     */
    public function checkProject(ProjectFacts $project): iterable
    {
        $declarations = $this->projectDeclarations($project);
        foreach ($project->files as $file => $facts) {
            $outcomes = $facts['terminalOutcomes'] ?? [];
            yield from $this->deferredCatches($file, $outcomes['catches'] ?? [], $declarations);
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
     *
     * @return iterable<Violation>
     */
    private function deferredCatches(string $file, array $catches, array $declarations): iterable
    {
        ['types' => $types, 'callables' => $callables] = $declarations;
        foreach ($catches as $catch) {
            $identity = strtolower($catch['identity'] ?? '');
            if (array_intersect($catch['types'], self::BROAD_TYPES) === [] || array_key_exists($identity, $this->contracts) || $this->hasTerminalTarget($catch, $types, $callables)) {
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
            && $catch['arity'] >= $callable['required']
            && ($callable['maximum'] === null || $catch['arity'] <= $callable['maximum']);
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
            if (in_array(ClassFactsExtractor::resolvedName($type)->toLowerString(), self::BROAD_TYPES, true)) {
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

        if ($node instanceof Stmt\TryCatch && $this->doesExitProcess($node)) {
            return false;
        }

        $kind = $node->getType();
        if ($kind === 'Stmt_Return') {
            return ! ((get_object_vars($node)['expr'] ?? null) instanceof Node);
        }

        if (in_array($kind, ['Stmt_Break', 'Stmt_Continue'], true)) {
            $fields = get_object_vars($node);
            if (($fields['num'] ?? null) instanceof Node) {
                $values = get_object_vars($fields['num']);
                if (is_int($values['value'] ?? null)) {
                    return $values['value'] > $depth;
                }
            }

            return $depth === 0;
        }

        $local = in_array($kind, ['Stmt_For', 'Stmt_Foreach', 'Stmt_While', 'Stmt_Do', 'Stmt_Switch'], true);
        foreach ($this->reachableChildren($node) as $child) {
            if ($this->hasUnresolvedExit($child, $depth + (int) $local)) {
                return true;
            }
        }

        return $kind === 'Stmt_Goto';
    }

    /**
     * A direct exit or die bypasses both catch and finally. A throw does not.
     */
    private function doesExitProcess(Stmt\TryCatch $node): bool
    {
        $first = StatementLists::executable($node->stmts)[0] ?? null;
        if ($first instanceof Stmt\For_) {
            return $this->doesExitInForHeader($first);
        }

        if ($first === null || ! in_array($first->getType(), ['Stmt_Expression', 'Stmt_Return', 'Stmt_Foreach', 'Stmt_If', 'Stmt_While', 'Stmt_Switch'], true)) {
            return false;
        }

        foreach ($this->reachableChildren($first) as $operand) {
            if (in_array($operand->getType(), ['Expr_Exit', 'Expr_FuncCall'], true) && StatementLists::isExit($operand)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Initializers and conditions run in order; an unknown expression can throw before exit.
     */
    private function doesExitInForHeader(Stmt\For_ $loop): bool
    {
        foreach ([...$loop->init, ...$loop->cond] as $expression) {
            $kind = $expression->getType();
            if (in_array($kind, ['Scalar_Int', 'Scalar_Float', 'Scalar_String'], true)) {
                continue;
            }

            return in_array($kind, ['Expr_Exit', 'Expr_FuncCall'], true) && StatementLists::isExit($expression);
        }

        return false;
    }

    /**
     * An exit ends its own statement list. Sibling branches still run on other paths.
     *
     * @return iterable<Node>
     */
    private function reachableChildren(Node $node): iterable
    {
        if ($node instanceof Stmt\TryCatch && $node->finally instanceof Node && StatementLists::doesEndWithExit($node->finally->stmts)) {
            yield $node->finally;

            return;
        }

        $keys = array_fill_keys($node->getSubNodeNames(), null);
        $fields = array_replace($keys, array_intersect_key(get_object_vars($node), $keys));
        $groups = array_map(
            static fn (mixed $value): array => array_filter(is_array($value) ? $value : [$value], static fn (mixed $child): bool => $child instanceof Node),
            $fields,
        );

        foreach ($groups as $key => $children) {
            foreach ($children as $child) {
                yield $child;

                if ($key === 'stmts' && StatementLists::isExit($child)) {
                    break;
                }
            }
        }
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
