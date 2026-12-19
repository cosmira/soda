<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Rules\Usage\NoNumericArrayIndex;
use Cosmira\Soda\Tests\ParsesPhpSnippets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NoNumericArrayIndexTest extends TestCase
{
    use ParsesPhpSnippets;

    /** @return list<Violation> */
    private function hits(string $code): array
    {
        return iterator_to_array((new NoNumericArrayIndex)->checkFile(new FileFacts('fixture.php', '<?php '.$code, $this->parseSnippet($code), [])));
    }

    #[DataProvider('cases')]
    public function testTupleEvidence(string $code, int $count): void
    {
        $hits = $this->hits($code);
        self::assertCount($count, $hits);
        if ($count > 0) {
            self::assertSame('no_numeric_array_index', $hits[0]->rule);
            self::assertGreaterThan(0, $hits[0]->line);
            self::assertStringContainsString('Review positional fields', $hits[0]->message);
        }
    }

    #[TestWith([[8, 2]])]
    #[TestWith([['assignment', 'return']])]
    public function testLocalTupleFollowsStatementOrderRegardlessOfParserKeys(array $keys): void
    {
        $code = self::localResult('array{Pattern, TextObject}|null', 'return $target === null ? null : $target[0]->text.$target[1]->revision;');
        $nodes = $this->parseSnippet($code);
        $method = $nodes[0]->getMethod('params');
        $method->stmts = array_combine($keys, $method->stmts);
        $file = new FileFacts('fixture.php', '<?php '.$code, $nodes, []);

        self::assertCount(1, [...(new NoNumericArrayIndex)->checkFile($file)]);
    }

    public static function cases(): iterable
    {
        $doc = '/** @param array{string, int} $row */ ';
        yield 'parameter example in prose' => ['/** Example: @param array{string, int} $row */ function render(array $row) { return $row[0].$row[1]; }', 0];
        yield 'parameter after prose' => ["/** Example: @param list<int> \$row\r * @param array{string, int} \$row\r */".' function render(array $row) { return $row[0].$row[1]; }', 1];
        yield 'parameter description' => ['/** @param array{string, int} $row See @param list<int> $row in the old API. */ function render(array $row) { return $row[0].$row[1]; }', 1];
        yield 'multiline parameter' => ["/**\r\n * @param array{\r\n *   int,\r\n *   string,\r\n * } \$row\r\n */".' function render(array $row) { return $row[0].$row[1]; }', 1];
        yield 'Unicode parameter' => ['/** @param array{string, int} $данные */ function render(array $данные) { return $данные[0].$данные[1]; }', 1];
        yield 'trailing comment after reads' => [$doc.'function render(array $row) { echo $row[0], $row[1]; /* done */ }', 1];
        yield 'trailing write after reads' => [$doc.'function render(array $row) { echo $row[0], $row[1]; $row[0] = 2; }', 0];
        yield 'implicit tuple' => [$doc.'function render(array $row) { return $row[0].$row[1]; }', 1];
        yield 'uppercase native array' => [$doc.'function render(ARRAY $row) { return $row[0].$row[1]; }', 1];
        yield 'trailing comma' => ['/** @param array{string, int,} $row */ function render(array $row) { return $row[0].$row[1]; }', 1];
        yield 'conflicting list' => ['/** @param array{string, int} $row @param list<int> $row */ function render(array $row) { return $row[0].$row[1]; }', 0];
        yield 'Psalm parameter' => ['/** @psalm-param array{string, int} $row */ function render(array $row) { return $row[0].$row[1]; }', 1];
        yield 'conflicting PHPStan type' => ['/** @param array{string, int} $row @phpstan-param list<int> $row */ function render(array $row) { return $row[0].$row[1]; }', 0];
        yield 'at sign in conflicting literal' => ['/** @param array{string, int} $row @phpstan-param array{\'@\', int} $row */ function render(array $row) { return $row[0].$row[1]; }', 0];
        yield 'dollar in conflicting literal' => ['/** @param array{string, int} $row @psalm-param array{"$key", int} $row */ function render(array $row) { return $row[0].$row[1]; }', 0];
        yield 'long literal conflict' => ['/** @param array{string, int} $row @phpstan-param array{\''.str_repeat('a', 20000).'\', int} $row */ function render(array $row) { return $row[0].$row[1]; }', 0];
        yield 'escaped quote in conflicting literal' => ['/** @param array{string, int} $row @phpstan-param array{"a\"@b", int} $row */ function render(array $row) { return $row[0].$row[1]; }', 0];
        yield 'explicit tuple' => ['/** @param array{0: string, 1: int} $row */ function render(array $row) { return $row[1].$row[0]; }', 1];
        yield 'quoted positions' => [$doc.'function render(array $row) { return $row["0"].$row["1"]; }', 1];
        yield 'same position in both notations' => [$doc.'function render(array $row) { return $row[0].$row["0"]; }', 0];
        yield 'array access can distinguish offset types' => [$doc.'function render(ArrayAccess $row) { return $row["0"].$row["1"]; }', 0];
        foreach (['01', '-0', '+1', '1.0', '1e0', (string) PHP_INT_MAX, PHP_INT_MAX.'0'] as $key) {
            yield 'non-position '.$key => [$doc.'function render(array $row) { return $row[0].$row[1].$row["'.$key.'"]; }', 0];
        }
        yield 'method' => ['class View { '.$doc.'public function render(array $row) { return $row[0].$row[1]; } }', 1];
        yield 'list' => ['/** @param list<string> $row */ function render(array $row) { return $row[0].$row[1]; }', 0];
        yield 'unknown' => ['function render(array $row) { return $row[0].$row[1]; }', 0];
        yield 'literal' => ['function render() { $row = ["hello", 1]; return $row[0].$row[1]; }', 0];
        yield 'negative key' => ['function render() { $row = [-1 => "hello"]; return $row[-1]; }', 0];
        yield 'unreachable second read' => [$doc.'function render(array $row) { return $row[0]; return $row[1]; }', 0];
        yield 'duplicate annotation' => ['/** @param array{string, int} $row @param array{int, string} $row */ function render(array $row) { return $row[0].$row[1]; }', 0];
        yield 'one position' => [$doc.'function render(array $row) { return $row[0].$row[0]; }', 0];
        yield 'reassignment' => [$doc.'function render(array $row) { $row = load(); return $row[0].$row[1]; }', 0];
        yield 'element write' => [$doc.'function render(array $row) { $row[0] = "new"; return $row[0].$row[1]; }', 0];
        yield 'reference parameter' => [$doc.'function render(array &$row) { return $row[0].$row[1]; }', 0];
        yield 'reference alias' => [$doc.'function render(array $row) { $alias =& $row; return $row[0].$row[1]; }', 0];
        yield 'escape to function' => [$doc.'function render(array $row) { mutate($row); return $row[0].$row[1]; }', 0];
        yield 'element reference escape' => [$doc.'function render(array $row) { mutate($row[0]); return $row[0].$row[1]; }', 0];
        yield 'short circuit' => [$doc.'function render(array $row) { return ready() && ($row[0].$row[1]); }', 0];
        yield 'dynamic variable' => [$doc.'function render(array $row, $key) { $$key = []; return $row[0].$row[1]; }', 0];
        yield 'branch' => [$doc.'function render(array $row) { if (ready()) { return $row[0].$row[1]; } }', 0];
        yield 'loop' => [$doc.'function render(array $row) { while (ready()) { echo $row[0].$row[1]; } }', 0];
        yield 'closure capture' => [$doc.'function render(array $row) { return fn () => $row[0].$row[1]; }', 0];
        yield 'nested class' => [$doc.'function render(array $row) { return new class { function render($row) { return $row[0].$row[1]; } }; }', 0];
        yield 'different callables' => [$doc.'function first(array $row) { return $row[0]; } '.$doc.'function second(array $row) { return $row[1]; }', 0];
        yield 'unsupported union' => ['/** @param array{string|int, int} $row */ function render(array $row) { return $row[0].$row[1]; }', 0];
        yield 'optional field' => ['/** @param array{0: string, 1?: int} $row */ function render(array $row) { return $row[0].$row[1]; }', 0];
        yield 'open shape' => ['/** @param array{string, int, ...} $row */ function render(array $row) { return $row[0].$row[1]; }', 0];
        yield 'out of bounds' => [$doc.'function render(array $row) { return $row[0].$row[2]; }', 0];
        yield 'variable index' => [$doc.'function render(array $row, $index) { return $row[0].$row[$index]; }', 0];
        yield 'unset' => [$doc.'function render(array $row) { unset($row[0]); return $row[0].$row[1]; }', 0];
        yield 'increment' => [$doc.'function render(array $row) { $row[1]++; return $row[0].$row[1]; }', 0];
        yield from self::localResultCases();
    }

    private static function localResultCases(): iterable
    {
        $tuple = 'array{Pattern, TextObject}|null';
        $read = 'return $target === null ? null : new Params(text: $target[0]->text, revision: $target[1]->revision);';

        yield 'return example in prose' => [str_replace('@return', 'Example: @return', self::localResult($tuple, $read)), 0];
        yield 'return in parameter description' => [str_replace('@return', '@param int $index Example: @return', self::localResult($tuple, $read)), 0];
        yield 'return after prose' => [str_replace('@return', "Example: @return list<Pattern>\n * @return", self::localResult($tuple, $read)), 1];
        yield 'return description' => [self::localResult($tuple.' See @return list<Pattern> in the old API.', $read), 1];
        yield 'multiline return' => [self::localResult("array{\n * Pattern,\n * TextObject,\n * }|null", $read), 1];
        yield 'multiline union' => [self::localResult("array{Pattern, TextObject}\n * |Other", $read), 0];
        yield 'native array first' => [str_replace('?array', 'array|null', self::localResult($tuple, $read)), 1];
        yield 'native null first' => [str_replace('?array', 'null|array', self::localResult($tuple, $read)), 1];
        yield 'native ambiguous result' => [str_replace('?array', 'array|Other|null', self::localResult($tuple, $read)), 0];
        yield 'documented null first' => [self::localResult('null | array{Pattern, TextObject}', $read), 1];
        yield 'documented extra alternative' => [self::localResult('null | array{Pattern, TextObject} | Other', $read), 0];
        yield 'empty statement before read' => [self::localResult($tuple, '/* resolved */ ; '.$read), 1];
        yield 'nullable local tuple' => [self::localResult($tuple, $read), 1];
        yield 'relative null constant cannot prove the non-null branch' => ['namespace App; '.self::localResult($tuple, str_replace('$target === null', '$target === namespace\null', $read)), 0];
        yield 'fully qualified null literal' => [self::localResult($tuple, str_replace('$target === null', '$target === \null', $read)), 1];
        yield 'null on the left' => [self::localResult($tuple, str_replace('$target === null', 'null === $target', $read)), 1];
        yield 'non-null branch first' => [self::localResult($tuple, 'return null !== $target ? $target[0]->text.$target[1]->revision : null;'), 1];
        yield 'reads on null branch' => [self::localResult($tuple, str_replace('===', '!==', $read)), 0];
        yield 'conflicting return' => [self::localResult($tuple.' @return list<Pattern>', $read), 0];
        yield 'dynamic producer' => [str_replace('$this->resolveTarget()', '$this->$method()', self::localResult($tuple, $read)), 0];
        yield 'PHPStan return' => [str_replace('@return', '@phpstan-return', self::localResult($tuple, $read)), 1];
        yield 'conflicting Psalm return' => [self::localResult($tuple.' @psalm-return list<Pattern>', $read), 0];
        yield 'local list' => [self::localResult('list<Pattern|TextObject>|null', $read), 0];
        yield 'quoted local position' => [self::localResult($tuple, str_replace('$target[1]', '$target["1"]', $read)), 1];
        yield 'non-contiguous return indexes' => [self::localResult('array{0: Pattern, 2: TextObject}|null', $read), 0];
        yield 'repeated local position' => [self::localResult($tuple, str_replace('$target[1]', '$target[0]', $read)), 0];
        yield 'dynamic local position' => [self::localResult($tuple, str_replace('$target[1]', '$target[$index]', $read)), 0];
        yield 'reassigned local result' => [self::localResult($tuple, '$target = load(); '.$read), 0];
        yield 'modified local position' => [self::localResult($tuple, '$target[1] = load(); '.$read), 0];
        yield 'escaped local result' => [self::localResult($tuple, 'mutate($target); '.$read), 0];
        yield 'whole tuple escapes in the same expression' => [
            self::localResult($tuple, str_replace(');', ', context: $target);', $read)),
            0,
        ];
        yield 'reads on mutually exclusive branches' => [
            self::localResult($tuple, 'return $index ? $target[0]->text : $target[1]->revision;'),
            0,
        ];
        yield 'unreachable local reads' => [
            str_replace('$target = $this->resolveTarget();', 'return $target = $this->resolveTarget();', self::localResult($tuple, $read)),
            0,
        ];
    }

    private static function localResult(string $shape, string $use): string
    {
        return sprintf(<<<'PHP'
            final class PatternCheck
            {
                public function params(int $index): ?Params
                {
                    $target = $this->resolveTarget();
                    %s
                }

                /** @return %s */
                private function resolveTarget(): ?array
                {
                    return $this->hasPattern() ? [new Pattern, new TextObject] : null;
                }
            }
            PHP, $use, $shape);
    }

    #[DataProvider('pipelineRegressions')]
    public function testPipelinePreservesValidCodeAndDetectsControl(string $valid, string $invalid): void
    {
        $this->assertRulePipeline('no_numeric_array_index', $valid, $invalid);
    }

    public static function pipelineRegressions(): iterable
    {
        yield 'Sandbox: ordinary list indices need no wrapper' => [
            'function first(array $keys) { return $keys[0]; }',
            '/** @param array{string, int} $row */ function label(array $row): string { return $row[0].$row[1]; }',
        ];
        $use = <<<'PHP'
            $params = $target === null
                ? new Params(text: 'example')
                : new Params(text: $target[0]->text, revision: $target[1]->revision);

            return $params;
            PHP;
        yield 'same-class nullable tuple in constructor arguments' => [
            self::localResult('list<Pattern|TextObject>|null', $use),
            self::localResult('array{Pattern, TextObject}|null', $use),
        ];
    }
}
