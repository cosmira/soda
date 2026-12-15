<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\Complexity\StatementLists;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;

#[Rule(
    label: 'Unnecessary nullable collections:',
    advice: 'Remove null from the return type when every proven return produces a collection.',
)]
final class NoNullableCollections extends Check
{
    /**
     * AST link used to separate nested callable scopes.
     */
    private const PARENT = 'parent';

    /**
     * Native collection supertype, shared by arrays and Traversable objects.
     */
    private const ITERABLE = 'iterable';

    /**
     * Laravel collection interface, including eager, lazy and Eloquent collections.
     */
    private const ENUMERABLE = 'illuminate\\support\\enumerable';

    /**
     * Only known collection relationships are inferred; project classes are never autoloaded.
     */
    private const PARENTS = [
        'array'                                      => self::ITERABLE,
        self::ITERABLE                               => '',
        'arrayiterator'                              => self::ITERABLE,
        'emptyiterator'                              => self::ITERABLE,
        self::ENUMERABLE                             => self::ITERABLE,
        'illuminate\\support\\collection'            => self::ENUMERABLE,
        'illuminate\\database\\eloquent\\collection' => 'illuminate\\support\\collection',
        'illuminate\\support\\lazycollection'        => self::ENUMERABLE,
    ];

    /**
     * Identify collection signatures whose bodies cannot return null.
     */
    #[\Override]
    public function id(): string
    {
        return 'no_nullable_collections';
    }

    /**
     * Report only closed callable contracts with conclusive collection-return evidence.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, FunctionLike::class) as $scope) {
            $returnType = $scope->getReturnType();
            if (! $returnType instanceof Node) {
                continue;
            }

            $type = $this->collectionType($returnType);
            if ($type === null || ! $this->canNarrow($scope) || ! $this->isProven($scope, $type)) {
                continue;
            }

            yield new Violation(
                rule: $this->id(), file: $file->path, value: 1, threshold: 0,
                method: $scope instanceof ClassMethod ? CallableIdentity::name($scope) : null,
                line: $returnType->getStartLine(),
                message: 'Remove null from this collection return type; every proven return produces a collection.',
            );
        }
    }

    /**
     * Additional union members can encode a different result protocol and are outside this check.
     */
    private function collectionType(Node $type): ?string
    {
        if ($type->getType() === 'NullableType') {
            /** @var Node\NullableType $type */
            $name = $this->typeName($type->type);

            return array_key_exists($name, self::PARENTS) ? $name : null;
        }

        if ($type->getType() !== 'UnionType') {
            return null;
        }

        /** @var Node\UnionType $type */
        $names = array_map($this->typeName(...), $type->types);
        if (count($names) !== 2 || ! in_array('null', $names, true)) {
            return null;
        }

        $collections = array_intersect_key(self::PARENTS, array_flip($names));

        return array_key_first($collections);
    }

    /**
     * NameResolver supplies fully qualified names for imported collection classes.
     */
    private function typeName(Node $type): string
    {
        return $type instanceof Name || $type instanceof Identifier ? $type->toLowerString() : '';
    }

    /**
     * Open extension points can intentionally reserve nullable results for overriding methods.
     */
    private function canNarrow(FunctionLike $scope): bool
    {
        if ($scope->returnsByRef() || $this->isGenerator($scope)) {
            return false;
        }

        if (! $scope instanceof ClassMethod) {
            return true;
        }

        $owner = $scope->getAttribute(self::PARENT);

        return $owner instanceof Class_ && ($scope->isPrivate() || $scope->isFinal() || $owner->isFinal());
    }

    /**
     * Even unreachable yield changes the callable into a generator; nested yields do not.
     */
    private function isGenerator(FunctionLike $scope): bool
    {
        return (new NodeFinder)->findFirst($scope->getStmts() ?? [], fn (Node $node): bool => in_array($node->getType(), ['Expr_Yield', 'Expr_YieldFrom'], true) && $this->isInScope($node, $scope)) instanceof Node;
    }

    /**
     * Unknown returns, generators and control transfers invalidate the proof rather than guessing.
     */
    private function isProven(FunctionLike $scope, string $type): bool
    {
        $body = $this->terminatingBody($scope->getStmts() ?? []);
        // PHP-Parser synthesizes a parentless return for an arrow function.
        $flow = (new NodeFinder)->find($body, fn (Node $node): bool => in_array($node->getType(), [
            'Stmt_Return', 'Stmt_Goto', 'Stmt_TryCatch', 'Stmt_Break', 'Stmt_Continue',
        ], true) && ($this->isInScope($node, $scope) || in_array($node, $body, true)));

        $hasReturn = false;
        foreach ($flow as $node) {
            if ($node->getType() !== 'Stmt_Return') {
                return false;
            }

            /** @var Node\Stmt\Return_ $node */
            if (! $node->expr instanceof Expr) {
                return false;
            }

            foreach ($this->normalValues($node->expr) as $value) {
                if (! $this->isCollection($value, $type)) {
                    return false;
                }

                $hasReturn = true;
            }
        }

        return $hasReturn;
    }

    /**
     * Stop at the first unconditional exit. A body with fallthrough proves nothing.
     *
     * @param Node\Stmt[] $body
     *
     * @return list<Node\Stmt>
     */
    private function terminatingBody(array $body): array
    {
        $reachable = [];
        foreach ($body as $statement) {
            $reachable[] = $statement;
            if (StatementLists::isExit($statement)) {
                return $reachable;
            }
        }

        return [];
    }

    /**
     * Nested closures and methods own their own return values and generator markers.
     */
    private function isInScope(Node $node, FunctionLike $scope): bool
    {
        $owner = $node->getAttribute(self::PARENT);
        while ($owner instanceof Node && ! $owner instanceof FunctionLike) {
            $owner = $owner->getAttribute(self::PARENT);
        }

        return $owner === $scope;
    }

    /**
     * A throwing or terminating arm contributes no value to the return contract.
     *
     * @return iterable<Expr>
     */
    private function normalValues(Expr $expression): iterable
    {
        switch ($expression->getType()) {
            case 'Expr_Throw':
            case 'Expr_Exit':
                return;
            case 'Expr_Ternary':
                /** @var Expr\Ternary $expression */
                yield from $this->normalValues($expression->if ?? $expression->cond);
                yield from $this->normalValues($expression->else);

                return;
            case 'Expr_Match':
                /** @var Expr\Match_ $expression */
                $arms = $expression->arms;
                foreach ($arms as $arm) {
                    yield from $this->normalValues($arm->body);
                }

                return;
            default:
                yield $expression;
        }
    }

    /**
     * Calls and variable bindings require more evidence than a literal, cast or known constructor.
     */
    private function isCollection(Expr $expression, string $type): bool
    {
        if (in_array($expression->getType(), ['Expr_Array', 'Expr_Cast_Array'], true)) {
            return $this->isSubtype('array', $type);
        }

        if ($expression->getType() !== 'Expr_New') {
            return false;
        }

        /** @var Expr\New_ $expression */
        $name = $expression->class instanceof Name ? $expression->class->toLowerString() : '';

        return $name !== self::ENUMERABLE && $this->isSubtype($name, $type);
    }

    /**
     * Follow the bounded native/Laravel collection relationships without executing project code.
     */
    private function isSubtype(string $actual, string $expected): bool
    {
        $candidate = $actual;
        while (array_key_exists($candidate, self::PARENTS)) {
            if ($candidate === $expected) {
                return true;
            }

            $candidate = self::PARENTS[$candidate];
        }

        return false;
    }
}
