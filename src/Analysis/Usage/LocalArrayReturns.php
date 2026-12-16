<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Usage;

use Cosmira\Soda\Analysis\CallableIdentity;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/** @internal */
trait LocalArrayReturns
{
    /**
     * Lexical link supplied by the parser.
     */
    private const PARENT_ATTRIBUTE = 'parent';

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
     * Resolve list producers only inside their own final class.
     */
    private static function isListCall(Node $call): bool
    {
        $name = self::calledMethodOnThis($call);
        if ($name === null) {
            return false;
        }

        $scope = $call;
        while ($scope instanceof Node && ! $scope instanceof Node\FunctionLike) {
            $scope = $scope->getAttribute(self::PARENT_ATTRIBUTE);
        }

        $class = $scope instanceof Stmt\ClassMethod ? $scope->getAttribute(self::PARENT_ATTRIBUTE) : null;
        if (! $class instanceof Stmt\Class_ || ! $class->isFinal()) {
            return false;
        }

        $method = $class->getMethod($name);
        $type = $method?->getReturnType();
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
        $doc = str_replace(['@phpstan-return', '@psalm-return'], $tag, $comment);
        if (substr_count($doc, $tag) !== 1) {
            return false;
        }

        $lines = explode("\n", trim(substr($doc, 3, -2)));
        $line = ltrim(str_replace("\t", ' ', end($lines)), ' *');
        $type = ltrim(substr($line, strlen($tag)));

        return str_starts_with($line, $tag.' ') && str_starts_with($type, 'list<')
            && str_ends_with($type, '>') && strpbrk($type, '|&') === false;
    }
}
