<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Naming;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\LaravelMigrationConvention;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;

#[Rule(
    label: 'Method name length:',
    advice: 'Name one clear action; if the name needs several clauses, split the method’s responsibilities.',
    default: 32,
)]
final class MethodNameLength extends Check
{
    use ChecksNameLength;

    /**
     * Set inclusive byte-length bounds for declared names.
     *
     * @param int $min Minimum accepted identifier length.
     * @param int $max Maximum accepted identifier length.
     */
    public function __construct(private readonly int $min = 2, private readonly int $max = 32) {}

    /**
     * Check the selected category of names from the parsed syntax tree.
     *
     * @return iterable<Violation>
     */
    public function checkFile(FileFacts $file): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, ClassMethod::class) as $node) {
            $isMigrationHook = LaravelMigrationConvention::isHook($node);
            if (! $isMigrationHook) {
                yield from $this->violationsForName($file->path, $node->name->toString(), $node->getStartLine(), $this->min, $this->max);
            }
        }
    }

    /**
     * Identify this rule in reports.
     */
    public function id(): string
    {
        return 'method_name_length';
    }
}
