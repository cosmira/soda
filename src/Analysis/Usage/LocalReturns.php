<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Usage;

use Cosmira\Soda\Analysis\CallableIdentity;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/** @internal */
trait LocalReturns
{
    use LocalVariableScope;

    /**
     * Lexical link supplied by the parser.
     */
    private const PARENT_ATTRIBUTE = 'parent';

    /**
     * An expression hook has no statement list. Synthesizing a setter would require its owning property.
     *
     * @return Stmt[]
     */
    private static function localStatements(Node\FunctionLike $scope): array
    {
        $body = $scope instanceof Node\PropertyHook ? $scope->body : $scope->getStmts();

        return is_array($body) ? $body : [];
    }

    /**
     * Only direct local variables and ordinary arguments preserve a single binding.
     */
    private static function localName(Expr|Node\Arg $node): ?string
    {
        if ($node instanceof Node\Arg && ($node->unpack || $node->byRef)) {
            return null;
        }

        $variable = $node instanceof Node\Arg ? $node->value : $node;
        if (! $variable instanceof Expr\Variable || ! is_string($variable->name)) {
            return null;
        }

        return $variable->name === 'this' || in_array($variable->name, self::SUPERGLOBALS, true) ? null : $variable->name;
    }

    /**
     * Resolve calls whose receiver and method are known within the declaring class.
     */
    private static function calledMethodOnThis(Node $expression): ?string
    {
        if (! $expression instanceof Expr\MethodCall || ! $expression->name instanceof Node\Identifier
            || ! CallableIdentity::isInvocation($expression)) {
            return null;
        }

        $receiver = $expression->var;

        return $receiver instanceof Expr\Variable && $receiver->name === 'this' ? $expression->name->toString() : null;
    }

    /**
     * Resolve list producers only when the target cannot be overridden at this call site.
     */
    private static function isListCall(Node $call): bool
    {
        $name = self::calledMethodOnThis($call);
        if ($name === null) {
            return false;
        }

        $scope = CallableIdentity::enclosingScope($call);
        $class = $scope instanceof Stmt\ClassMethod ? $scope->getAttribute(self::PARENT_ATTRIBUTE) : null;
        if (! $class instanceof Stmt\Class_) {
            return false;
        }

        $method = $class->getMethod($name);
        if (! $method instanceof Stmt\ClassMethod || (! $class->isFinal() && ! $method->isFinal() && ! $method->isPrivate())) {
            return false;
        }

        $type = $method->getReturnType();
        if (! $type instanceof Node\Identifier || $type->toLowerString() !== 'array') {
            return false;
        }

        $doc = $method->getDocComment()?->getText() ?? '';

        return self::isListContract($doc);
    }

    /**
     * A union or competing return tag cannot guarantee integer keys.
     */
    private static function isListContract(string $comment): bool
    {
        $tag = '@return';
        $doc = str_replace(["\r\n", "\r", "\t", '@phpstan-return', '@psalm-return'], ["\n", "\n", ' ', $tag, $tag], $comment);
        if (substr_count($doc, $tag) !== 1) {
            return false;
        }

        $lines = explode("\n", trim(substr($doc, 3, -2)));
        $body = "\n".implode("\n", array_map(static fn (string $line): string => ltrim($line, ' *'), $lines));
        $marker = "\n".$tag.' ';
        $start = strpos($body, $marker);
        if ($start === false) {
            return false;
        }

        $annotation = substr($body, $start + strlen($marker));
        [$type] = explode("\n@", $annotation, 2);
        $type = trim($type);

        return str_starts_with($type, 'list<') && str_ends_with($type, '>') && strpbrk($type, '|&') === false;
    }

    /**
     * A returned local result and its direct aliases preserve the underlying operation.
     *
     * @param array<array-key, Stmt> $statements
     */
    private static function returnedExpression(?Expr $expression, array &$statements): ?Expr
    {
        $returned = $expression;
        while ($returned instanceof Expr\Variable && $statements !== []) {
            $value = self::assignedValue(end($statements), $returned);
            if (! $value instanceof Expr) {
                break;
            }

            array_pop($statements);
            $returned = $value;
        }

        return $returned;
    }

    /**
     * Match only a direct assignment to the same local variable.
     */
    private static function assignedValue(Node $statement, Expr\Variable $variable): ?Expr
    {
        $assignment = $statement instanceof Stmt\Expression ? $statement->expr : null;

        return $assignment instanceof Expr\Assign && self::localName($assignment->var) === $variable->name ? $assignment->expr : null;
    }

    /**
     * A copy keeps its original input even after the source variable is rebound.
     *
     * @param array<array-key, Stmt> $statements
     * @param array<string, string>  $origins
     *
     * @return array<string, string>|null
     */
    private static function aliases(array $statements, array $origins): ?array
    {
        foreach ($statements as $statement) {
            if (! $statement instanceof Stmt\Expression || ! $statement->expr instanceof Expr\Assign) {
                return null;
            }

            $assignment = $statement->expr;
            $target = self::localName($assignment->var);
            $source = self::localName($assignment->expr);
            if ($target === null || $source === null || ! array_key_exists($source, $origins)) {
                return null;
            }

            $origins[$target] = $origins[$source];
        }

        return $origins;
    }
}
