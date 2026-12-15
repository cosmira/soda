<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node;
use PhpParser\Node\Identifier;
use PhpParser\NodeFinder;

#[Rule(
    label: 'Boolean parameters:',
    advice: 'Use named methods when callers select distinct actions. Keep a single setter for boolean state.',
)]
final class NoBooleanParameters extends Check
{
    use BooleanParameterState;

    /**
     * Report each matching PHP construct at its original source position.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        $nodes = (new NodeFinder)->find($file->nodes, $this->isBooleanParameter(...));

        foreach ($nodes as $node) {
            yield new Violation(
                rule: $this->id(),
                file: $file->path,
                value: 1,
                threshold: 0,
                line: $node->getStartLine(),
                message: 'Check whether this boolean selects an action or carries data. Separate named methods can clarify distinct actions.',
            );
        }
    }

    /**
     * Determine whether boolean parameter applies to the supplied input.
     */
    private function isBooleanParameter(Node $parameter): bool
    {
        if (! $parameter instanceof Node\Param) {
            return false;
        }

        $booleanDefault = $parameter->default instanceof Node\Expr\ConstFetch
            && in_array(strtolower($parameter->default->name->toString()), ['true', 'false'], true);
        $booleanType = $parameter->type instanceof Node && $this->hasBooleanType($parameter->type);

        return ($booleanDefault || $booleanType) && ! $this->isState($parameter);
    }

    /**
     * Check the supplied input for boolean type.
     */
    private function hasBooleanType(Node $type): bool
    {
        if ($type instanceof Identifier) {
            return in_array(strtolower($type->name), ['bool', 'true', 'false'], true);
        }

        if ($type instanceof Node\NullableType) {
            return $this->hasBooleanType($type->type);
        }

        if ($type instanceof Node\UnionType) {
            foreach ($type->types as $member) {
                if ($this->hasBooleanType($member)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Return the stable identifier used in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_boolean_parameters';
    }
}
