<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use function ltrim;

use PhpParser\Node;
use PhpParser\Node\ComplexType;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\UnionType;

/**
 * Records type references (params, returns, properties) into {@see EfferentCouplingGraph}.
 *
 * @internal
 */
final readonly class EfferentCouplingReferences
{
    /**
     * Bind the recorder to the graph that accumulates coupling edges.
     *
     * @param EfferentCouplingGraph $graph Dependency graph receiving references collected from source declarations.
     */
    public function __construct(
        private EfferentCouplingGraph $graph,
    ) {}

    /**
     * PHP-Parser represents built-in types as identifiers and class references as names.
     */
    public function recordType(Node|ComplexType|null $type): void
    {
        $member = $type instanceof NullableType ? $type->type : $type;
        if ($member instanceof Name) {
            $this->recordName($member);

            return;
        }

        if ($member instanceof UnionType || $member instanceof IntersectionType) {
            foreach ($member->types as $inner) {
                $this->recordType($inner);
            }
        }
    }

    /**
     * Register referenced class name using the current analysis state.
     */
    public function recordName(?Name $name): void
    {
        if (! $name instanceof Name) {
            return;
        }

        $lower = $name->toLowerString();
        $isOwnerAlias = $lower === 'self' || $lower === 'static';

        if ($isOwnerAlias) {
            return;
        }

        if ($lower === 'parent') {
            $parentClass = $this->graph->currentParent();

            if ($parentClass !== null) {
                $this->graph->addEdge($parentClass);
            }

            return;
        }

        $fqcn = $this->className($name);

        if ($fqcn !== null) {
            $this->graph->addEdge($fqcn);
        }
    }

    /**
     * Register class operand from expression using the current analysis state.
     */
    public function recordClassOperand(Node $expr): void
    {
        if ($expr instanceof Name) {
            $this->recordName($expr);
        }
    }

    /**
     * Normalize a class reference by removing its leading namespace separator.
     *
     * @psalm-return non-empty-string|null
     */
    public function className(Name $name): ?string
    {
        $s = ltrim(ClassFactsExtractor::resolvedName($name)->toString(), '\\');

        return $s !== '' ? $s : null;
    }
}
