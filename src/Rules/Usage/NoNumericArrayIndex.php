<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\Complexity\StatementLists;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\ParserException;
use Cosmira\Soda\Analysis\Usage\LocalReturns;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt\Class_;

/** Review repeated positional fields only when an explicit tuple contract establishes them. */
#[Rule(
    label: 'Numeric array index:',
    advice: 'Review repeated fixed fields of an explicitly documented tuple. Named fields may clarify their meaning; ordinary list access and unknown array shapes are accepted.',
)]
final class NoNumericArrayIndex extends Check
{
    use LocalReturns;

    /**
     * A standalone expression can supply the initial assignment.
     */
    private const EXPRESSION_STATEMENT = 'Stmt_Expression';

    /**
     * A return ends the reachable statements in the calculation.
     */
    private const RETURN_STATEMENT = 'Stmt_Return';

    /**
     * Preserve the published rule identifier.
     */
    public function id(): string
    {
        return 'no_numeric_array_index';
    }

    /**
     * Review fixed tuple fields within each independently documented callable.
     */
    public function checkFile(FileFacts $file): iterable
    {
        try {
            yield from $this->checkTuples($file);
        } catch (ParserException $parserException) {
            yield new Violation(rule: 'parse_error', file: $file->path, value: 1, threshold: 0, message: $parserException->getMessage());
        }
    }

    /**
     * Inspect documented parameters and private producers in the same file.
     *
     * @throws ParserException
     *
     * @return iterable<Violation>
     */
    private function checkTuples(FileFacts $file): iterable
    {
        $callables = [];
        $classes = [];
        $stack = array_reverse($file->nodes);
        while ($stack !== []) {
            $node = array_pop($stack);
            if ($node instanceof FunctionLike) {
                $callables[] = $node;
            }
            if ($node instanceof Class_) {
                $classes[] = $node;
            }

            array_push($stack, ...array_reverse($this->children($node)));
        }

        foreach ($callables as $callable) {
            foreach ($this->tuples($callable) as $name => $positions) {
                $reads = [];
                $known = $this->checkReads(self::localStatements($callable), $name, $positions, $reads);
                if (! $known || count($reads) < 2) {
                    continue;
                }

                yield $this->violation($file->path, $name, min($reads));
            }
        }

        foreach ($classes as $class) {
            foreach ($class->getMethods() as $method) {
                yield from $this->checkLocalTuple($file->path, $class, $method);
            }
        }
    }

    /**
     * Strip continuation prefixes so a union on the next line remains part of its type.
     *
     * @throws ParserException
     */
    private function tupleDoc(FunctionLike $callable): string
    {
        $doc = str_replace(["\r\n", "\r"], "\n", $callable->getDocComment()?->getText() ?? '');

        return preg_replace('~^\h*(?:/\*\*|\*(?!/))~m', '', $doc) ?? $this->failDocblock();
    }

    /**
     * Capture the failure before another pattern can overwrite it.
     *
     * @throws ParserException
     */
    private function failDocblock(): never
    {
        throw new ParserException('Cannot parse PHPDoc: '.preg_last_error_msg());
    }

    /**
     * Follow an initial local assignment into the immediately following calculation.
     *
     * @throws ParserException
     *
     * @return iterable<Violation>
     */
    private function checkLocalTuple(string $path, Class_ $class, FunctionLike $method): iterable
    {
        $statements = StatementLists::executable(self::localStatements($method));
        $first = $statements[0] ?? null;
        if ($first?->getType() !== self::EXPRESSION_STATEMENT) {
            return;
        }

        /** @var Node\Stmt\Expression $first */
        $assignment = $first->expr;
        if (! $assignment instanceof Expr\Assign || ! $assignment->var instanceof Expr\Variable) {
            return;
        }

        $name = $assignment->var->name;
        if (! is_string($name) || $this->hasParameter($method, $name)) {
            return;
        }

        $positions = $this->returnedPositions($class, self::calledMethodOnThis($assignment->expr));
        $expression = $this->localReadExpression($statements[1] ?? null, $name);
        if (count($positions) < 2 || ! $expression instanceof Node) {
            return;
        }

        $reads = [];
        if ($this->checkLocalReads([$expression], $name, $positions, $reads) && count($reads) >= 2) {
            yield $this->violation($path, $name, min($reads));
        }
    }

    /**
     * A parameter may already have a reference to external state.
     */
    private function hasParameter(FunctionLike $method, string $name): bool
    {
        foreach ($method->getParams() as $parameter) {
            if ($parameter->var instanceof Expr\Variable && $parameter->var->name === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * Point to the first positional read rather than the tuple declaration.
     */
    private function violation(string $path, string $name, int $line): Violation
    {
        return new Violation(
            rule: $this->id(), file: $path, value: 1, threshold: 0, line: $line,
            message: sprintf('Review positional fields of $%s: several fixed tuple positions are read. Consider named fields if they clarify their meaning.', $name),
        );
    }

    /**
     * Require an explicit private, by-value array return with one tuple annotation.
     *
     * @throws ParserException
     *
     * @return list<int>
     */
    private function returnedPositions(Class_ $class, ?string $method): array
    {
        $producer = $method === null ? null : $class->getMethod($method);
        if ($producer?->isPrivate() !== true || $producer->byRef) {
            return [];
        }

        $type = $producer->getReturnType();
        if ($type instanceof Node && in_array($type->getType(), ['NullableType', 'UnionType'], true)) {
            $members = array_filter($this->children($type), static fn (Node $part): bool => ! $part instanceof Node\Identifier || $part->toLowerString() !== 'null');
            $type = count($members) === 1 ? reset($members) : null;
        }

        if (! $type instanceof Node\Identifier || $type->toLowerString() !== 'array') {
            return [];
        }

        return $this->returnShape($this->tupleDoc($producer));
    }

    /**
     * Conflicting return annotations cannot establish a single tuple.
     *
     * @throws ParserException
     *
     * @return list<int>
     */
    private function returnShape(string $doc): array
    {
        $tag = '@(?:phpstan-|psalm-)?return\s+';
        $count = preg_match_all('/^\h*'.$tag.'/m', $doc);
        if ($count === false) {
            $this->failDocblock();
        }

        if ($count !== 1) {
            return [];
        }

        $matches = [];
        $found = preg_match('/^\h*'.$tag.'(?:null\s*\|\s*)?array\{([^{}]+)\}(?:\s*\|\s*null)?(?=\s|\*\/|$)(?!\s*(?:\||'.$tag.'))/m', $doc, $matches);
        if ($found === false) {
            $this->failDocblock();
        }

        $shape = $matches[1] ?? null;

        return $shape === null ? [] : $this->positions($shape, '(?:\\\\)?[a-zA-Z_]\w*(?:\\\\[a-zA-Z_]\w*)*');
    }

    /**
     * Inspect a returned value or a calculation assigned to another local.
     */
    private function localReadExpression(?Node $statement, string $name): ?Node
    {
        if ($statement?->getType() === self::RETURN_STATEMENT) {
            /** @var Node\Stmt\Return_ $statement */
            return $this->nonNullExpression($statement->expr, $name);
        }

        if ($statement?->getType() !== self::EXPRESSION_STATEMENT) {
            return null;
        }

        /** @var Node\Stmt\Expression $statement */
        $expression = $statement->expr;
        if (! $expression instanceof Expr\Assign || ! $expression->var instanceof Expr\Variable) {
            return null;
        }

        $destination = $expression->var->name;

        return is_string($destination) && $destination !== $name ? $this->nonNullExpression($expression->expr, $name) : null;
    }

    /**
     * Reject expressions that can replace, mutate, or escape the local tuple.
     *
     * @param list<Node>     $nodes
     * @param list<int>      $positions
     * @param array<int,int> $reads
     */
    private function checkLocalReads(array $nodes, string $name, array $positions, array &$reads): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof Expr\ArrayDimFetch) {
                if (! $this->checkPosition($node, $name, $positions, $reads)) {
                    return false;
                }

                continue;
            }

            if (! $this->isLocalRead($node, $name) || ! $this->checkLocalReads($this->children($node), $name, $positions, $reads)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Only the branch where the tuple exists can establish positional reads.
     */
    private function nonNullExpression(?Node $expression, string $name): ?Node
    {
        if ($expression?->getType() !== 'Expr_Ternary') {
            return $expression;
        }

        /** @var Expr\Ternary $expression */
        $test = $expression->cond;
        if (! in_array($test->getType(), ['Expr_BinaryOp_Identical', 'Expr_BinaryOp_NotIdentical'], true)) {
            return null;
        }

        /** @var Expr\BinaryOp $test */
        [$variable, $constant] = $test->left instanceof Expr\Variable
            ? [$test->left, $test->right]
            : [$test->right, $test->left];

        if (! $variable instanceof Expr\Variable || $variable->name !== $name
            || $constant->getType() !== 'Expr_ConstFetch') {
            return null;
        }

        /** @var Expr\ConstFetch $constant */
        if ($constant->name->isRelative() || $constant->name->toLowerString() !== 'null') {
            return null;
        }

        return $test->getType() === 'Expr_BinaryOp_Identical' ? $expression->else : $expression->if;
    }

    /**
     * Exclude offsets a call could accept by reference.
     */
    private function isLocalRead(Node $node, string $name): bool
    {
        if ($node instanceof Expr\Variable) {
            return is_string($node->name) && $node->name !== $name;
        }

        if ($node->getType() === 'Arg') {
            /** @var Node\Arg $node */
            return ! $node->byRef && ! $node->unpack && ! $node->value instanceof Expr\ArrayDimFetch;
        }

        return in_array($node->getType(), [
            'Expr_PropertyFetch', 'Expr_StaticCall', 'Expr_ConstFetch', 'Expr_New',
            'Expr_BinaryOp_Concat', 'Expr_BinaryOp_Plus', 'Expr_BinaryOp_Minus', 'Expr_BinaryOp_Mul',
            'Expr_Cast_String', 'Scalar_String', 'Scalar_Int', 'Scalar_Float', 'Name', 'Name_FullyQualified',
            'Name_Relative', 'Identifier',
        ], true);
    }

    /**
     * Match native array parameters to a single supported tuple annotation.
     *
     * @throws ParserException
     *
     * @return array<string, list<int>>
     */
    private function tuples(FunctionLike $callable): array
    {
        $doc = $this->tupleDoc($callable);
        $matches = [];
        // \G accepts adjacent tags. Quoted type literals can contain both @ and $.
        $pattern = <<<'REGEX'
            ~(?:^|\G)\h*@(?:phpstan-|psalm-)?param\s+
            (?<type>(?:[^@$'"]*+(?:'(?:\\.|[^'\\]++)*+'|"(?:\\.|[^"\\]++)*+"))*+[^@$'"]*?)
            \s+\$(?<name>[a-zA-Z_\x80-\xff][\w\x80-\xff]*)(?=\s|\*/|$)~mx
            REGEX;
        if (preg_match_all($pattern, $doc, $matches, PREG_SET_ORDER) === false) {
            $this->failDocblock();
        }

        $types = array_column($matches, 'type', 'name');
        $counts = array_count_values(array_column($matches, 'name'));
        $result = [];
        foreach ($this->tupleParameters($callable) as $name) {
            if (($counts[$name] ?? 0) !== 1) {
                continue;
            }

            $type = $types[$name] ?? '';
            if (! str_starts_with($type, 'array{') || ! str_ends_with($type, '}')) {
                continue;
            }

            $shape = $this->positions(substr($type, 6, -1), '(?:string|int|float|bool|null)');
            if (count($shape) >= 2) {
                $result[$name] = $shape;
            }
        }

        return $result;
    }

    /**
     * Only named array inputs without reference or variadic binding can carry a tuple.
     *
     * @return iterable<string>
     */
    private function tupleParameters(FunctionLike $callable): iterable
    {
        foreach ($callable->getParams() as $param) {
            if ($param->byRef || $param->variadic || ! $param->type instanceof Node\Identifier || $param->type->name !== 'array') {
                continue;
            }

            if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                yield $param->var->name;
            }
        }
    }

    /**
     * Recognize closed tuples with contiguous, required positions and supported field types.
     *
     * @throws ParserException
     *
     * @return list<int>
     */
    private function positions(string $shape, string $typePattern): array
    {
        $fields = array_map(trim(...), explode(',', $shape));
        if (end($fields) === '') {
            array_pop($fields);
        }

        $positions = [];
        foreach ($fields as $index => $field) {
            $found = preg_match('/^(?:(\d+)\s*:\s*)?'.$typePattern.'$/D', $field, $parts);
            if ($found === false) {
                $this->failDocblock();
            }

            if ($found === 0 || (int) ($parts[1] ?? $index) !== $index) {
                return [];
            }

            $positions[] = $index;
        }

        return $positions;
    }

    /**
     * Accept only straight-line scalar reads. All other syntax is unknown,
     * including writes, reference escapes, callbacks and conditional evaluation.
     *
     * @param Node[]          $nodes
     * @param list<int>       $positions
     * @param array<int, int> $reads
     */
    private function checkReads(array $nodes, string $name, array $positions, array &$reads): bool
    {
        foreach ($nodes as $node) {
            if ($node instanceof Expr\ArrayDimFetch) {
                if (! $this->checkPosition($node, $name, $positions, $reads)) {
                    return false;
                }

                continue;
            }

            $scalar = in_array($node->getType(), [
                self::RETURN_STATEMENT, 'Stmt_Echo', 'Stmt_Nop', self::EXPRESSION_STATEMENT, 'Expr_BinaryOp_Concat',
                'Expr_BinaryOp_Plus', 'Expr_BinaryOp_Minus', 'Expr_BinaryOp_Mul',
                'Expr_Cast_String', 'Scalar_String', 'Scalar_Int', 'Scalar_Float',
            ], true);
            if (! $scalar) {
                return false;
            }

            $children = $this->children($node);
            if (! $this->checkReads($children, $name, $positions, $reads)) {
                return false;
            }

            if ($node->getType() === self::RETURN_STATEMENT) {
                break;
            }
        }

        return true;
    }

    /**
     * Record a fixed read without following it into another lexical scope.
     *
     * @param list<int>       $positions
     * @param array<int, int> $reads
     */
    private function checkPosition(Expr\ArrayDimFetch $node, string $name, array $positions, array &$reads): bool
    {
        if (! $node->var instanceof Expr\Variable || $node->var->name !== $name) {
            return false;
        }

        $dim = $node->dim;
        if (! $dim instanceof Scalar || ! property_exists($dim, 'value') || (! is_int($dim->value) && ! is_string($dim->value))) {
            return false;
        }

        // Let PHP normalize integer strings while preserving keys such as "01".
        $position = $positions[$dim->value] ?? null;
        if ($position === null) {
            return false;
        }

        $reads[$position] ??= $node->getStartLine();

        return true;
    }

    /**
     * Traverse declared AST children, excluding attributes and comments.
     *
     * @return list<Node>
     */
    private function children(Node $node): array
    {
        $keys = array_fill_keys($node->getSubNodeNames(), null);
        $fields = array_replace($keys, array_intersect_key(get_object_vars($node), $keys));
        $groups = array_map(
            static fn (mixed $value): array => array_values(array_filter(is_array($value) ? $value : [$value], static fn (mixed $child): bool => $child instanceof Node)),
            $fields,
        );

        return array_values(array_merge(...array_values($groups)));
    }
}
