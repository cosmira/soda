<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Naming;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\NodeFinder;

#[Rule(
    label: 'Variable name length:',
    advice: 'Choose a concise domain name: avoid both cryptic abbreviations and sentence-like identifiers.',
    default: 16,
)]
final class VariableNameLength extends Check
{
    use ChecksNameLength;

    /**
     * Superglobal names excluded from the length measurement.
     */
    private const SUPERGLOBALS = [
        'GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE',
        '_SESSION', '_REQUEST', '_ENV',
    ];

    /**
     * Set inclusive byte-length bounds for declared names.
     *
     * @param int $min Minimum accepted identifier length.
     * @param int $max Maximum accepted identifier length.
     */
    public function __construct(private readonly int $min = 2, private readonly int $max = 16) {}

    /**
     * Check the selected category of names from the parsed syntax tree.
     *
     * @return iterable<Violation>
     */
    public function checkFile(FileFacts $file): iterable
    {
        $seen = [];
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, Variable::class) as $node) {
            $parent = $node->getAttribute('parent');
            $isDynamicName = $parent instanceof Variable && $parent->name === $node;
            if (! is_string($node->name) || $isDynamicName || $node->name === 'this' || in_array($node->name, self::SUPERGLOBALS, true)) {
                continue;
            }

            $scope = $parent;
            while ($scope !== null && ! $scope instanceof FunctionLike) {
                $scope = $scope->getAttribute('parent');
            }

            $key = spl_object_id($scope ?? $file).':'.$node->name;
            if (array_key_exists($key, $seen)) {
                continue;
            }

            $seen[$key] = true;
            yield from $this->violationsForName($file->path, $node->name, $node->getStartLine(), $this->min, $this->max);
        }
    }

    /**
     * Identify this rule in reports.
     */
    public function id(): string
    {
        return 'variable_name_length';
    }
}
