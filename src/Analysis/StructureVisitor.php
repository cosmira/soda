<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use Cosmira\Soda\Analysis\Composition\TraitUseFacts;

use function count;

use PhpParser\Node;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Trait_;

/**
 * Collects per-method, per-class, per-file metrics for quality analysis.
 *
 * @internal
 *
 * @phpstan-import-type FileMetrics from FileFacts
 * @phpstan-import-type ClassFacts from FileFacts
 * @phpstan-import-type MethodFacts from FileFacts
 */
final class StructureVisitor extends FactVisitor
{
    use TraitUseFacts;

    /**
     * Attribute key referencing the enclosing syntax node of a declaration.
     */
    private const PARENT = 'parent';

    /**
     * Conditional declarations can share a name and still count separately.
     */
    private int $classCount = 0;

    /**
     * Qualified names retain their spelling for reports and namespace counts.
     *
     * @var array<string, ClassFacts>
     */
    private array $classes = [];

    /**
     * Direct interface edges remain separate from class and trait metrics.
     *
     * @var array<string, list<string>>
     */
    private array $interfaceParents = [];

    /**
     * Qualified functions and Class::method keys share one callable index.
     *
     * @var array<string, MethodFacts>
     */
    private array $methods = [];

    /**
     * Each named class or trait contributes once to its non-global namespace.
     *
     * @var array<string, int>
     */
    private array $namespaces = [];

    /**
     * Preserve collisions before class metrics are keyed by qualified name.
     *
     * @var list<string>
     */
    private array $typeDeclarations = [];

    /**
     * Whether each namespace function is declared unconditionally.
     *
     * @var array<string, bool>
     */
    private array $namespaceFunctions = [];

    /**
     * Configure structural measurements with physical and logical file line information.
     *
     * @param ?LogicalLineMap $logicalLineMap Maps physical source lines to logical statement counts.
     *
     * @psalm-param non-negative-int $fileLines
     */
    public function __construct(
        /**
         * Total file line count used as the basis for structural measurements.
         *
         * @psalm-var non-negative-int
         */
        private readonly int $fileLines,
        /**
         * Optional code-line map used to exclude whitespace and comments from lengths.
         */
        private readonly ?LogicalLineMap $logicalLineMap = null,
    ) {}

    /**
     * Collect facts before traversing the children of this syntax node.
     */
    #[\Override]
    protected function doEnterNode(Node $node): void
    {
        match (true) {
            $node instanceof Interface_                      => $this->handleInterface($node),
            $node instanceof ClassMethod                     => $this->handleClassMethod($node),
            $node instanceof Function_                       => $this->handleFunction($node),
            default                                          => null,
        };
    }

    /**
     * Trait imports have resolved names only after visiting the declaration body.
     */
    #[\Override]
    protected function doLeaveNode(Node $node): void
    {
        if (! $node instanceof ClassLike || ($node instanceof Class_ && $node->isAnonymous())) {
            return;
        }

        $name = ($node->namespacedName ?? null)?->toString();
        if ($name === null) {
            return;
        }

        $this->typeDeclarations[] = strtolower($name);
        if (! $node instanceof Class_ && ! $node instanceof Trait_) {
            return;
        }

        $this->classCount++;
        $row = $this->classRow($node);
        $this->classes[$name] = $row;
        $namespace = $row['namespace'];
        if ($namespace !== '') {
            $this->namespaces[$namespace] = ($this->namespaces[$namespace] ?? 0) + 1;
        }
    }

    /**
     * Compose the structural fact row of one named class or trait declaration.
     *
     * @return ClassFacts
     */
    private function classRow(Class_|Trait_ $node): array
    {
        $row = ClassFactsExtractor::extract($node, $this->logicalLineMap);
        $concrete = [];
        $abstract = [];
        foreach ($node->getMethods() as $method) {
            if ($method->isAbstract()) {
                $abstract[] = $method->name->toLowerString();

                continue;
            }

            $concrete[] = $method->name->toLowerString();
        }

        $row['methods'] = count($concrete);
        $row['concrete_method_names'] = $concrete;
        $row['abstract_method_names'] = $abstract;
        $row['trait_groups'] = self::traitUses($node);
        $row['trait_method_aliases'] = TraitAdaptations::methodAliases($node);
        $row['public_method_names'] = ClassFactsExtractor::publicMethodNames($node);
        $row['trait_names'] = ClassFactsExtractor::usedTraitNames($node);
        $row['property_keys'] = PropertyMetrics::keys($node);
        $row['public_trait_aliases'] = TraitAdaptations::publicTraitAliasNames($node);
        $row['hidden_trait_methods'] = TraitAdaptations::nonPublicTraitMethodNames($node);

        return $this->classParents($node, $row);
    }

    /**
     * Only classes contribute a parent and implemented interfaces.
     *
     * @param ClassFacts $row
     *
     * @return ClassFacts
     */
    private function classParents(Class_|Trait_ $node, array $row): array
    {
        if ($node instanceof Class_) {
            $parent = ClassFactsExtractor::parentType($node);
            if ($parent !== null) {
                $row['parent'] = $parent;
            }

            $row['interface_names'] = ClassFactsExtractor::implementedInterfaceNames($node);
        }

        return $row;
    }

    /**
     * Handle interface using the current analysis state.
     */
    private function handleInterface(Interface_ $node): void
    {
        $name = ($node->namespacedName ?? null)?->toString();
        if ($name === null) {
            return;
        }

        $this->interfaceParents[$name] = ClassFactsExtractor::extendedInterfaceNames($node);
    }

    /**
     * Handle class method using the current analysis state.
     */
    private function handleClassMethod(ClassMethod $node): void
    {
        if ($this->isSkippedMethod($node)) {
            return;
        }

        $owner = $node->getAttribute(self::PARENT);
        $class = $owner instanceof ClassLike ? ($owner->namespacedName ?? null)?->toString() : null;
        if ($class === null) {
            return;
        }

        $this->recordCallable($node, $class.'::'.$node->name->toString());
    }

    /**
     * Interface members, anonymous-class members and abstract declarations carry no body facts.
     */
    private function isSkippedMethod(ClassMethod $node): bool
    {
        return $node->getAttribute(self::PARENT) instanceof Interface_
            || AnonymousClassBoundary::isDirectMember($node)
            || $node->isAbstract();
    }

    /**
     * Only a constructor can contribute readonly data fields to the callable metrics.
     */
    private function recordCallable(ClassMethod|Function_ $node, string $name): void
    {
        $loc = $this->linesBetween($node->getStartLine(), $node->getEndLine());
        $row = ['line' => $node->getStartLine(), 'loc' => $loc, 'args' => count($node->params)];
        $readonlyDataFields = $node instanceof ClassMethod ? PropertyMetrics::readonlyDataFields($node) : null;
        if ($readonlyDataFields !== null) {
            $row['readonlyDataFields'] = $readonlyDataFields;
        }

        $this->methods[$name] = $row;
    }

    /**
     * Handle function using the current analysis state.
     */
    private function handleFunction(Function_ $node): void
    {
        $name = ($node->namespacedName ?? null)?->toString();
        if ($name === null) {
            return;
        }

        /** @var Node|null $parent */
        $parent = $node->getAttribute(self::PARENT);
        if (str_contains($name, '\\')) {
            $key = strtolower($name);
            $this->namespaceFunctions[$key] = ($this->namespaceFunctions[$key] ?? false)
                || ($parent instanceof Node && $parent->getType() === 'Stmt_Namespace');
        }

        $this->recordCallable($node, $name);
    }

    /**
     * Return the structural facts accumulated during syntax-tree traversal.
     *
     * @return FileMetrics
     */
    public function metrics(): array
    {
        return [
            'file_loc'           => $this->fileLines,
            'classes_count'      => $this->classCount,
            'classes'            => $this->classes,
            'interfaceParents'   => $this->interfaceParents,
            'methods'            => $this->methods,
            'namespaces'         => $this->namespaces,
            'namespaceFunctions' => $this->namespaceFunctions,
            'typeDeclarations'   => $this->typeDeclarations,
        ];
    }

    /**
     * Count logical source lines within the inclusive source span.
     */
    private function linesBetween(int $startLine, int $endLine): int
    {
        return $this->logicalLineMap?->countBetween($startLine, $endLine)
            ?? $endLine - $startLine + 1;
    }
}
