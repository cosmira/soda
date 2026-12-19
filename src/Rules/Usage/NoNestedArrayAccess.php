<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\NodeFinder;

/**
 * Forbids chained array access beyond a single level (e.g. `$a['b']['c']`).
 *
 * @example soda.php: `new NoNestedArrayAccess()` or `new NoNestedArrayAccess(maxDepth: 1)`
 */
#[Rule(label: 'Nested array accesses:', advice: 'Use flat structures or named objects instead of nested array access.', default: 0)]
final class NoNestedArrayAccess extends Check
{
    /**
     * Diagnostic text reported for every access deeper than the limit.
     */
    private const MESSAGE = 'Nested array access is forbidden. Use flat structures or DTO/objects instead.';

    /**
     * Freeze the nesting depth a chained array access may reach.
     *
     * @param int $maxDepth Maximum supported array-access nesting before reporting a finding.
     */
    public function __construct(
        private readonly int $maxDepth = 1,
    ) {}

    /**
     * Evaluate this rule using the already collected file facts.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, ArrayDimFetch::class) as $fetch) {
            if ($fetch->getAttribute('parent') instanceof ArrayDimFetch) {
                continue;
            }

            $shouldReport = $this->isTooDeep($fetch, $this->maxDepth) && $fetch->getStartLine() > 0;
            if ($shouldReport) {
                yield new Violation(rule: $this->id(), file: $file->path, value: 1, threshold: 0, line: $fetch->getStartLine(), message: self::MESSAGE);
            }
        }
    }

    /**
     * A lookup can supply either the array or its key. Stop at the first excess level.
     */
    private function isTooDeep(ArrayDimFetch $node, int $remaining): bool
    {
        return $remaining <= 0
            || ($node->var instanceof ArrayDimFetch && $this->isTooDeep($node->var, $remaining - 1))
            || ($node->dim instanceof ArrayDimFetch && $this->isTooDeep($node->dim, $remaining - 1));
    }

    /**
     * Return the stable rule identifier used in configuration and reports.
     */
    #[\Override]
    public function id(): string
    {
        return 'no_nested_array_access';
    }
}
