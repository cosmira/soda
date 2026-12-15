<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use PhpParser\Node;
use PhpParser\Node\Expr\New_;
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
        $isAnonymousClass = $node->getAttribute('parent') instanceof New_;
        if ($isAnonymousClass) {
            $this->captureDeclaredSupertypes($node);

            return;
        }

        $name = ($node->namespacedName ?? null)?->toString();
        $hasNoName = $name === null || $name === '';

        if ($hasNoName) {
            return;
        }

        $this->graph->pushFrame($name, $this->resolveExtends($node));
        $this->captureDeclaredSupertypes($node);
    }

    /**
     * Capture declared supertypes while visiting the syntax tree.
     */
    private function captureDeclaredSupertypes(ClassLike $node): void
    {
        if ($node instanceof Class_) {
            $this->captureClassExtendsAndInterfaces($node);
        }

        if ($node instanceof Interface_) {
            foreach ($node->extends as $parent) {
                $this->types->recordName($parent);
            }
        }

        if ($node instanceof Enum_) {
            foreach ($node->implements as $interface) {
                $this->types->recordName($interface);
            }
        }

        $this->captureTraitAdoptions($node);
    }

    /**
     * Capture class extends and interfaces while visiting the syntax tree.
     */
    private function captureClassExtendsAndInterfaces(Class_ $node): void
    {
        $this->types->recordName($node->extends);

        foreach ($node->implements as $interfaceName) {
            $this->types->recordName($interfaceName);
        }
    }

    /**
     * Capture trait adoptions while visiting the syntax tree.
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
        $isUnsupportedType = ! $node instanceof ClassLike;
        if ($isUnsupportedType) {
            return;
        }

        $isAnonymousClass = $node->getAttribute('parent') instanceof New_;

        if ($isAnonymousClass) {
            return;
        }

        $name = ($node->namespacedName ?? null)?->toString();
        $hasNoName = $name === null || $name === '';

        if ($hasNoName) {
            return;
        }

        $this->graph->popFrame();
    }
}
