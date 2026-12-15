<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Complexity;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\NodeFinder;

#[Rule(
    label: 'Redundant nullsafe property reads:',
    advice: 'Use ordinary property access when ?? already supplies the fallback.',
)]
final class NoRedundantNullsafe extends Check
{
    /**
     * Identify the rule in configuration and reports.
     */
    public function id(): string
    {
        return 'no_redundant_nullsafe';
    }

    /**
     * Redundant nullsafe property reads.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, Expr\BinaryOp\Coalesce::class) as $coalesce) {
            $read = $coalesce->left;
            if (! $read instanceof Expr\NullsafePropertyFetch || ! $read->name instanceof Identifier) {
                continue;
            }

            $receiver = $read->var instanceof Expr\Variable && is_string($read->var->name) ? '$'.$read->var->name : '';

            yield new Violation(
                rule: $this->id(), file: $file->path, value: 1, threshold: 0,
                line: $read->name->getStartLine(),
                message: sprintf('Use %s->%s here. The ?? fallback already handles a null receiver.', $receiver, $read->name),
            );
        }
    }
}
