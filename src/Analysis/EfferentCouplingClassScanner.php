<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Interface_;

/**
 * Enters/leaves named type declarations for Ce tracking.
 *
 * @internal
 */
final readonly class EfferentCouplingClassScanner
{
    /**
     * Compose the dependency graph and the name resolver backing this scanner.
     *
     * @param EfferentCouplingGraph      $graph Dependency graph receiving references collected from source declarations.
     * @param EfferentCouplingReferences $types Declared type and inheritance facts used to resolve local contracts.
     */
    public function __construct(
        private EfferentCouplingGraph $graph,
        private EfferentCouplingReferences $types,
    ) {}

    /**
     * Enter using the current analysis state.
     */
    public function enter(ClassLike $node): void
    {
        if (AnonymousClassBoundary::isAnonymousClass($node)) {
            $this->captureDeclaredSupertypes($node);

            return;
        }

        $name = $node->namespacedName ?? null;
        if (! $name instanceof Name) {
            return;
        }

        $this->graph->pushFrame($name->toString(), $this->resolveExtends($node));
        $this->captureDeclaredSupertypes($node);
    }

    /**
     * Capture declared supertypes while visiting the syntax tree.
     */
    private function captureDeclaredSupertypes(ClassLike $node): void
    {
        $parents = match (true) {
            $node instanceof Class_     => [$node->extends, ...$node->implements],
            $node instanceof Interface_ => $node->extends,
            $node instanceof Enum_      => $node->implements,
            default                     => [],
        };

        foreach ($parents as $parent) {
            $this->types->recordName($parent);
        }
    }

    /**
     * Record trait names after the resolver has visited their use statements.
     */
    private function captureTraitAdoptions(ClassLike $node): void
    {
        foreach ($node->getTraitUses() as $use) {
            foreach ($use->traits as $traitName) {
                $this->types->recordName($traitName);
            }
        }
    }

    /**
     * Resolve the parent class name, returning null for declarations without one.
     *
     * @psalm-return non-empty-string|null
     */
    private function resolveExtends(ClassLike $node): ?string
    {
        $hasNoParent = ! $node instanceof Class_ || ! $node->extends instanceof Name;
        if ($hasNoParent) {
            return null;
        }

        return $this->types->className($node->extends);
    }

    /**
     * Leave using the current analysis state.
     */
    public function leave(Node $node): void
    {
        if (! $node instanceof ClassLike) {
            return;
        }

        if (AnonymousClassBoundary::isAnonymousClass($node)) {
            $this->captureTraitAdoptions($node);

            return;
        }

        if (($node->namespacedName ?? null) instanceof Name) {
            $this->captureTraitAdoptions($node);
            $this->graph->popFrame();
        }
    }
}
