<?php

declare(strict_types=1);

namespace Cosmira\Soda\Support;

use Closure;
use LogicException;
use Phplrt\Contracts\Parser\Exception\ParserExceptionInterface;
use Phplrt\Contracts\Parser\ParserInterface;
use Phplrt\Lexer\Token\Token;
use Phplrt\Parser\Exception\ParserRuntimeException;
use Phplrt\Source\StringSource;
use stdClass;

/**
 * Compiles a validated expression once, without evaluating user-supplied PHP.
 *
 * @phpstan-type Comparison stdClass&object{field: string, operator: '=='|'!='|'>'|'>='|'<'|'<='|'matches', value: Token, offset: int}
 * @phpstan-type Group stdClass&object{operator: 'and'|'or'|'not', children: non-empty-list<stdClass>}
 * @phpstan-type Predicate Closure(array<array-key, mixed>): bool
 */
final class RuleExpression
{
    /**
     * Reuses the immutable compiled grammar across rule instances.
     */
    private static ?ParserInterface $parser = null;

    /**
     * The field type determines which comparisons can be compiled.
     */
    private const OPERATORS = [
        'number'       => ['==', '!=', '>', '>=', '<', '<='],
        'string'       => ['==', '!=', 'matches'],
        'dependencies' => ['matches'],
    ];

    /**
     * Selects the file, class or method rows evaluated by this predicate.
     *
     * @var 'file'|'class'|'method'
     */
    public readonly string $scope;

    /**
     * Validated comparison predicate compiled from the configured rule expression.
     *
     * @var Predicate
     */
    private readonly Closure $predicate;

    /**
     * Collectors in first-use order, including both sides of short-circuit conditions.
     *
     * @var array<string, true>
     */
    private array $analyses = [];

    /**
     * Validate the configured expression once and compile it into a reusable predicate.
     *
     * @param string $source Configured expression evaluated against collected metric rows.
     *
     * @throws ConfigException
     */
    public function __construct(private readonly string $source)
    {
        throw_if(strlen($source) > 8192, ConfigException::class, 'Rule expressions must not exceed 8192 bytes.');

        if (! self::$parser instanceof ParserInterface) {
            $path = __DIR__.'/../../resources/rules.php';
            throw_if(! is_file($path) || ! is_readable($path), ConfigException::class, 'Cannot read the generated rule parser: '.$path);

            $parser = require $path;
            self::$parser = $parser instanceof ParserInterface
                ? $parser
                : throw new ConfigException('The generated rule parser is invalid: '.$path);
        }

        try {
            /** @var stdClass&object{scope: 'file'|'class'|'method', expression: stdClass} $rule */
            $rule = self::$parser->parse(new StringSource($source));
        } catch (ParserExceptionInterface $parserException) {
            if ($parserException instanceof ParserRuntimeException && $parserException->token instanceof Token) {
                throw $this->error($parserException->getMessage(), $parserException->token->offset, $parserException);
            }

            throw new ConfigException($parserException->getMessage(), previous: $parserException);
        }

        $this->scope = $rule->scope;
        $this->predicate = $this->compile($rule->expression);
    }

    /**
     * Evaluate the compiled predicate against one complete row of rule facts.
     *
     * @param array<string, mixed> $row
     */
    public function isMatch(array $row): bool
    {
        return ($this->predicate)($row);
    }

    /**
     * Resolve the fact collectors needed by fields referenced in the compiled predicate.
     *
     * @return list<string>
     */
    public function requiredAnalyses(): array
    {
        return array_keys($this->analyses);
    }

    /**
     * Resolve each referenced field once and retain its collector for selective analysis.
     *
     *
     * @throws ConfigException
     *
     * @return 'number'|'string'|'dependencies'
     */
    private function fieldType(string $field, int $offset): string
    {
        $scope = FactCatalog::all()[$this->scope];
        $definition = $scope[$field] ?? throw $this->error(
            sprintf("Unknown %s field '%s'.", $this->scope, $field), $offset,
        );
        $analysis = $definition['analysis'];
        if ($analysis !== null) {
            $this->analyses[$analysis] = true;
        }

        return $definition['type'];
    }

    /**
     * Preserve integer thresholds and point decoding errors at the offending literal.
     *
     * @throws ConfigException
     */
    private function literal(Token $operand): int|float|string
    {
        $text = $operand->value;
        if ($operand->name === 'T_STRING') {
            try {
                return json_decode($text, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                throw $this->error('Invalid string in rule: '.$error->getMessage(), $operand->offset, $error);
            }
        }

        if (str_contains($text, '.')) {
            $decimal = (float) $text;
            if (! is_finite($decimal)) {
                throw $this->error('Decimal outside the PHP floating-point range.', $operand->offset);
            }

            if ($decimal === 0.0 && trim($text, '-0.') !== '') {
                throw $this->error('Nonzero decimal is too small to represent.', $operand->offset);
            }

            return $decimal;
        }

        $integer = (int) $text;
        if (ltrim((string) $integer, '-0') !== ltrim($text, '-0')) {
            throw $this->error('Integer outside the PHP integer range.', $operand->offset);
        }

        return $integer;
    }

    /**
     * Validate the field and operands before any rows are visited.
     *
     * @param Comparison $node
     *
     * @throws ConfigException
     *
     * @return Predicate
     */
    private function comparison(stdClass $node): Closure
    {
        $field = $node->field;
        $type = $this->fieldType($field, $node->offset);
        $operator = $node->operator;
        $value = $this->literal($node->value);
        if (! in_array($operator, self::OPERATORS[$type], true)) {
            throw $this->error(sprintf("Operator '%s' is not supported for '%s'.", $operator, $field), $node->offset);
        }

        if ($operator === 'matches') {
            return $this->glob($field, $value, $type, $node->offset);
        }

        $numeric = $type === 'number';
        $valid = $numeric ? ! is_string($value) : is_string($value);
        if (! $valid) {
            throw $this->error(sprintf("Field '%s' requires a %s.", $field, $numeric ? 'finite number' : 'string'), $node->offset);
        }

        return $this->scalarComparison($field, $operator, $value);
    }

    /**
     * Numeric operands share a scale. Text comparisons preserve leading zeroes.
     *
     * @param '=='|'!='|'>'|'>='|'<'|'<=' $operator
     *
     * @return Predicate
     */
    private function scalarComparison(string $field, string $operator, int|float|string $value): Closure
    {
        $compareToDecimal = static function (int $integer, float $decimal): int {
            if ($decimal >= -(float) PHP_INT_MIN) {
                return -1;
            }

            if ($decimal < PHP_INT_MIN) {
                return 1;
            }

            $truncated = (int) $decimal;
            $order = $integer <=> $truncated;

            // When the integer parts match, only a fractional remainder can break the tie.
            return $order === 0 ? $truncated <=> $decimal : $order;
        };

        return static function (array $row) use ($field, $operator, $value, $compareToDecimal): bool {
            $actual = $row[$field] ?? throw new LogicException(sprintf("Missing rule fact '%s'.", $field));
            $order = match (true) {
                is_int($actual) && is_float($value)                                                   => $compareToDecimal($actual, $value),
                is_float($actual) && is_finite($actual) && is_int($value)                             => -$compareToDecimal($value, $actual),
                ! is_string($value) && (is_int($actual) || (is_float($actual) && is_finite($actual))) => $actual <=> $value,
                is_string($value) && is_string($actual)                                               => strcmp($actual, $value),
                default                                                                               => throw new LogicException(sprintf("Invalid rule fact '%s'.", $field)),
            };

            return match ($operator) {
                '==' => $order === 0,
                '!=' => $order !== 0,
                '>'  => $order > 0,
                '>=' => $order >= 0,
                '<'  => $order < 0,
                '<=' => $order <= 0,
            };
        };
    }

    /**
     * fnmatch warns and returns false for oversized inputs, silently inverting negated rules.
     *
     *
     * @throws ConfigException
     *
     * @return Predicate
     */
    private function glob(string $field, string|int|float $pattern, string $type, int $offset): Closure
    {
        if (! is_string($pattern)) {
            throw $this->error(sprintf("Field '%s' requires a string.", $field), $offset);
        }

        if (! FnmatchPathExclusion::isValidOperand($pattern)) {
            throw $this->error(sprintf("Glob for '%s' must contain no null bytes and be shorter than %d bytes.", $field, PHP_MAXPATHLEN), $offset);
        }

        return static function (array $row) use ($field, $pattern, $type): bool {
            $actual = $row[$field] ?? throw new LogicException(sprintf("Missing rule fact '%s'.", $field));
            if (($type === 'dependencies') !== is_array($actual)) {
                throw new LogicException(sprintf("Invalid rule fact '%s'.", $field));
            }

            $matched = false;
            foreach (is_array($actual) ? $actual : [$actual] as $candidate) {
                if (! is_string($candidate) || ! FnmatchPathExclusion::isValidOperand($candidate)) {
                    throw new LogicException(sprintf("Invalid glob candidate for '%s'.", $field));
                }

                $matched = $matched || fnmatch($pattern, $candidate, FNM_NOESCAPE);
            }

            return $matched;
        };
    }

    /**
     * Translate a source byte offset into a rule diagnostic with line and column.
     */
    private function error(string $message, int $offset, ?\Throwable $previous = null): ConfigException
    {
        $prefix = str_replace(["\r\n", "\r"], "\n", substr($this->source, 0, $offset));
        $line = substr_count($prefix, "\n") + 1;
        $newline = strrpos($prefix, "\n");
        $column = strlen($prefix) - ($newline === false ? -1 : $newline);

        return new ConfigException(sprintf('Rule at line %d, byte column %d: %s', $line, $column, $message), previous: $previous);
    }

    /**
     * Compile grammar-validated expression nodes into reusable predicates.
     *
     *
     * @throws ConfigException
     *
     * @return Predicate
     */
    private function compile(stdClass $node): Closure
    {
        if (property_exists($node, 'field')) {
            /** @var Comparison $node */
            return $this->comparison($node);
        }

        /** @var Group $node */
        if ($node->operator === 'not') {
            $operand = $this->compile($node->children[0]);

            return static fn (array $row): bool => ! $operand($row);
        }

        // AND stops at the first false child; OR stops at the first true child.
        $children = array_map($this->compile(...), $node->children);
        $expected = $node->operator === 'and';

        return static function (array $row) use ($children, $expected): bool {
            foreach ($children as $child) {
                $actual = $child($row);
                if ($actual !== $expected) {
                    return ! $expected;
                }
            }

            return $expected;
        };
    }
}
