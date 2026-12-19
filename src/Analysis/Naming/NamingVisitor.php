<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Naming;

use function array_values;

use Cosmira\Soda\Analysis\ClassFactsExtractor;
use Cosmira\Soda\Analysis\Composition\TraitUseFacts;
use Cosmira\Soda\Analysis\FactVisitor;
use Cosmira\Soda\Analysis\FileFacts;

use function in_array;

use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Trait_;

/**
 * Collects class and method names with param/return types for AvoidRedundantNaming rule.
 *
 * @internal
 *
 * @phpstan-import-type NamingFacts from FileFacts
 * @phpstan-import-type NamingMethod from FileFacts
 * @phpstan-import-type NamingType from FileFacts
 */
final class NamingVisitor extends FactVisitor
{
    use TraitUseFacts;

    /**
     * Parent edges distinguish direct declarations from conditional control bodies.
     */
    private const PARENT_ATTRIBUTE = 'parent';

    /**
     * Magic methods whose names are fixed by the engine, never by taste.
     */
    private const MAGIC_METHODS = [
        '__construct', '__destruct', '__call', '__callstatic', '__get', '__set',
        '__isset', '__unset', '__sleep', '__wakeup', '__serialize', '__unserialize',
        '__tostring', '__invoke', '__set_state', '__clone', '__debuginfo',
    ];

    /**
     * Named classes and traits in source order, including conditional duplicates.
     *
     * @var list<array{class: string, line: int}>
     */
    private array $classes = [];

    /**
     * Functions and methods share declaration order for diagnostics.
     *
     * @var list<NamingMethod>
     */
    private array $methods = [];

    /**
     * Type declarations indexed for inherited naming-contract resolution.
     *
     * @var array<string, NamingType>
     */
    private array $types = [];

    /**
     * Collect facts before traversing the children of this syntax node.
     */
    #[\Override]
    protected function doEnterNode(Node $node): void
    {
        if ($this->isNamingType($node)) {
            $this->enterType($node);

            return;
        }

        $method = match (true) {
            $node instanceof ClassMethod => $this->method($node),
            $node instanceof Function_   => NamingMethodFacts::fromFunction($node),
            default                      => null,
        };
        if ($method !== null) {
            $this->methods[] = $method;
        }
    }

    /**
     * Restore analysis state after traversing the children of this syntax node.
     */
    #[\Override]
    protected function doLeaveNode(Node $node): void
    {
        if ($this->isNamingType($node)) {
            $this->leaveType($node);
        }
    }

    /**
     * Only these declarations participate in the naming inheritance graph.
     *
     * @phpstan-assert-if-true Class_|Trait_|Interface_ $node
     */
    private function isNamingType(mixed $node): bool
    {
        return $node instanceof Class_ || $node instanceof Trait_ || $node instanceof Interface_;
    }

    /**
     * Enter type using the current analysis state.
     */
    private function enterType(Class_|Trait_|Interface_ $node): void
    {
        $name = ($node->namespacedName ?? null)?->toString();
        if ($name === null) {
            return;
        }

        $methods = $this->methodDeclarations($node);
        $this->types[$name] = [
            'name'               => $name,
            'kind'               => $this->kindOf($node),
            'line'               => $node->getStartLine(),
            'inherits'           => $this->inheritsOf($node),
            'methods'            => array_column($methods, 'name'),
            'methodDeclarations' => $methods,
            'unconditional'      => $node->getAttribute(self::PARENT_ATTRIBUTE) === null || $node->getAttribute(self::PARENT_ATTRIBUTE) instanceof Node\Stmt\Namespace_,
            'ambiguous'          => array_key_exists($name, $this->types),
            'traits'             => [],
            'traitsResolved'     => true,
        ];
        if (! $node instanceof Interface_) {
            $this->classes[] = ['class' => $name, 'line' => $node->getStartLine()];
        }
    }

    /**
     * Direct declarations supply method ownership even when a nested anonymous scope is being visited.
     *
     * @return array<string, array{name: string, start: int, private: bool, abstract: bool}>
     */
    private function methodDeclarations(Class_|Trait_|Interface_ $node): array
    {
        $methods = [];
        foreach ($node->getMethods() as $method) {
            $name = $method->name->toLowerString();
            if (! in_array($name, self::MAGIC_METHODS, true)) {
                $methods[$name] = ['name'             => $method->name->toString(), 'start' => $method->getStartFilePos(),
                    'private'                         => $method->isPrivate(), 'abstract' => $method->stmts === null];
            }
        }

        return $methods;
    }

    /**
     * Trait imports have resolved names after their children were traversed; adaptations remain unknown.
     */
    private function leaveType(Class_|Trait_|Interface_ $node): void
    {
        $name = ($node->namespacedName ?? null)?->toString();
        if ($name === null || ! array_key_exists($name, $this->types)) {
            return;
        }

        $traits = [];
        $resolved = true;
        foreach ($node->getTraitUses() as $use) {
            foreach ($use->traits as $trait) {
                $traits[] = ClassFactsExtractor::resolvedName($trait)->toString();
            }

            $resolved = $resolved && $use->adaptations === [];
        }

        $type = $this->types[$name];
        $type['traits'] = $traits;
        $type['traitsResolved'] = $resolved;
        $type['traitGroups'] = self::traitUses($node);
        $this->types[$name] = $type;
    }

    /**
     * Interface signatures and magic methods have externally fixed names.
     *
     * @return NamingMethod|null
     */
    private function method(ClassMethod $node): ?array
    {
        $owner = $node->getAttribute(self::PARENT_ATTRIBUTE);
        if ($owner instanceof Interface_ || in_array($node->name->toLowerString(), self::MAGIC_METHODS, true)) {
            return null;
        }

        $class = $this->isNamingType($owner) ? ($owner->namespacedName ?? $owner->name)?->toString() : null;
        $method = NamingMethodFacts::fromClassMethod($node, $class);
        $method['declarationStart'] = $node->getStartFilePos();

        return $method;
    }

    /**
     * Return the collected class, function, and method naming facts.
     *
     * @return NamingFacts
     */
    public function facts(): array
    {
        return ['classes' => $this->classes, 'methods' => $this->methods, 'types' => array_values($this->types)];
    }

    /**
     * Classify a class-like declaration for the naming facts model.
     *
     * @return 'class'|'trait'|'interface'
     */
    private function kindOf(Class_|Trait_|Interface_ $node): string
    {
        return match (true) {
            $node instanceof Interface_ => 'interface',
            $node instanceof Trait_     => 'trait',
            default                     => 'class',
        };
    }

    /**
     * Collect parent and interface names from a class-like declaration.
     *
     * @return list<string>
     */
    private function inheritsOf(Class_|Trait_|Interface_ $node): array
    {
        $parents = match (true) {
            $node instanceof Interface_ => $node->extends,
            $node instanceof Class_     => $node->implements,
            default                     => [],
        };
        if ($node instanceof Class_ && $node->extends instanceof Node\Name) {
            array_unshift($parents, $node->extends);
        }

        return array_map(static fn (Node\Name $name): string => ClassFactsExtractor::resolvedName($name)->toString(), array_values($parents));
    }
}
