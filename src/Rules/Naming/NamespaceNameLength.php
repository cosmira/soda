<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Naming;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\NodeFinder;

#[Rule(
    label: 'Namespace name length:',
    advice: 'Use a short domain term for the capability and remove organizational words that add no distinction.',
    default: 32,
)]
final class NamespaceNameLength extends Check
{
    use ChecksNameLength;

    /**
     * Set inclusive byte-length bounds for declared names.
     *
     * @param int $min Minimum accepted identifier length.
     * @param int $max Maximum accepted identifier length.
     */
    public function __construct(private readonly int $min = 3, private readonly int $max = 32) {}

    /**
     * Check the selected category of names from the parsed syntax tree.
     *
     * @return iterable<Violation>
     */
    public function checkFile(FileFacts $file): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, Namespace_::class) as $node) {
            if (! $node->name instanceof Name) {
                continue;
            }

            foreach ($node->name->getParts() as $segment) {
                yield from $this->violationsForName($file->path, $segment, $node->getStartLine(), $this->min, $this->max);
            }
        }
    }

    /**
     * Identify this rule in reports.
     */
    public function id(): string
    {
        return 'namespace_name_length';
    }
}
