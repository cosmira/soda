<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;

#[Rule(
    label: 'Redundant array keys:',
    advice: 'Remove explicit keys when PHP already assigns the same 0, 1, 2 sequence.',
)]
final class NoRedundantArrayKeys extends Check
{
    /**
     * Identify redundant list-key diagnostics in reports.
     */
    #[\Override]
    public function id(): string
    {
        return 'no_redundant_array_keys';
    }

    /**
     * Report one finding per array whose explicit keys can all be omitted.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, Array_::class) as $array) {
            if (! $this->hasRedundantKeys($array)) {
                continue;
            }

            yield new Violation(
                rule: $this->id(), file: $file->path, value: 1, threshold: 0,
                line: $array->getStartLine(),
                message: 'Remove explicit sequential array keys; PHP assigns the same 0, 1, 2 sequence implicitly.',
            );
        }
    }

    /**
     * Unpacking and nonliteral keys prevent proving that implicit indexing preserves the array.
     */
    private function hasRedundantKeys(Array_ $array): bool
    {
        $hasExplicitKeys = false;
        foreach (array_values($array->items) as $index => $item) {
            if ($item->unpack) {
                return false;
            }

            if ($item->key === null) {
                continue;
            }

            $key = $item->key;
            $matchesIndex = match (true) {
                $key instanceof Int_    => $key->value === $index,
                $key instanceof String_ => $key->value === (string) $index,
                default                 => false,
            };
            if (! $matchesIndex) {
                return false;
            }

            $hasExplicitKeys = true;
        }

        return $hasExplicitKeys;
    }
}
