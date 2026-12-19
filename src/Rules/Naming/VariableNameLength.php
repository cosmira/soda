<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Naming;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node;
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
            $name = $node->name;
            $parent = $this->parent($node);
            $isDynamicName = $parent instanceof Variable && $parent->name === $node;
            if (! is_string($name) || $isDynamicName || $name === 'this' || in_array($name, self::SUPERGLOBALS, true)) {
                continue;
            }

            $key = spl_object_id($this->scope($parent) ?? $file).':'.$name;
            if (array_key_exists($key, $seen)) {
                continue;
            }

            $seen[$key] = true;
            yield from $this->violationsForName($file->path, $name, $node->getStartLine(), $this->min, $this->max);
        }
    }

    /**
     * Nested callables have their own first occurrence for each variable.
     */
    private function scope(?Node $parent): ?FunctionLike
    {
        $scope = $parent;
        while ($scope instanceof Node) {
            if ($scope instanceof FunctionLike) {
                return $scope;
            }

            $scope = $this->parent($scope);
        }

        return null;
    }

    /**
     * FileFacts links child nodes and leaves roots detached.
     */
    private function parent(Node $node): ?Node
    {
        $attributes = $node->getAttributes();

        return ($attributes['parent'] ?? null) instanceof Node ? $attributes['parent'] : null;
    }

    /**
     * Identify this rule in reports.
     */
    public function id(): string
    {
        return 'variable_name_length';
    }
}
