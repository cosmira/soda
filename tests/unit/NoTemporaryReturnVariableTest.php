<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Rules\Usage\NoTemporaryReturnVariable;
use PhpParser\Node;
use PHPUnit\Framework\TestCase;

final class NoTemporaryReturnVariableTest extends TestCase
{
    use ParsesPhpSnippets;

    public function testMetadataVariableIsNotALocalRead(): void
    {
        $nodes = $this->parseSnippet('function run() { prepare(); $result = load(); return $result; }');
        $nodes[0]->stmts[0] = new class($nodes[0]->stmts[0]->expr) extends Node\Stmt\Expression
        {
            public readonly Node\Expr\Variable $metadata;

            public function __construct(Node\Expr $expression)
            {
                parent::__construct($expression);
                $this->metadata = new Node\Expr\Variable('result');
            }
        };
        $file = new FileFacts('example.php', '', $nodes, []);

        self::assertCount(1, [...(new NoTemporaryReturnVariable)->checkFile($file)]);
    }

    public function testReportsUntypedImmediateReturnsAndNestedBodies(): void
    {
        foreach ([
            'function run() { /** @phpstan-var int $other */ $result = load(); return $result; }',
            'function run() { /** See @var int $result */ $result = load(); return $result; }',
            'function run() { register(fn ($result) => $result); $result = load(); return $result; }',
            'function run() { register(function () { $result = load(); logValue($result); }); $result = load(); return $result; }',
            'function run() { register(fn () => fn ($result) => $result); $result = load(); return $result; }',
            'function run($ok) { if ($ok) { $result = 42; return $result; } include "setup.php"; }',
            'class User { public int $id { get { $result = load(); return $result; } } }',
            'function run() { $result = 42; return $result; }',
            'function run() { try { $result = load(); return $result; } catch (Exception) { return null; } }',
            'function run() { $result = 42; /* note */ ; return $result; }',
            'function run($values) { extract($values); $result = load(); return $result; }',
            'function run() { register(extract(...)); $result = load(); return $result; }',
            'function run($ready) { if ($ready) { $result = load(); return $result; } return null; }',
            '$fn = function () { $result = load(); return $result; };',
            'function outer() { return function () { $result = load(); return $result; }; }',
        ] as $source) {
            $violations = $this->violations($source);
            self::assertCount(1, $violations, $source);
            self::assertSame('no_temporary_return_variable', $violations[0]->rule);
            self::assertSame(1, $violations[0]->line);
        }
    }

    public function testPreservesVariablesWithOtherUsesAndReferenceSemantics(): void
    {
        foreach ([
            "function run() { /**\r * @var int \$result\r */ \$result = load(); return \$result; }",
            'function run() { /** @phpstan-var positive-int $result */ $result = load(); return $result; }',
            'function run() { /** @psalm-var list<string> */ $result = load(); return $result; }',
            'function run() { register(fn () => $result); $result = load(); return $result; }',
            'function run() { register(function () use (&$result) {}); $result = load(); return $result; }',
            'function run() { register(fn () => function () use ($result) {}); $result = load(); return $result; }',
            'function run() { $_SESSION = load(); return $_SESSION; }',
            'function run() { $_ENV = load(); return $_ENV; }',
            'class User { public int $id { get { try { $result = load(); return $result; } finally { audit(); } } } }',
            'function run() { return load(); }',
            'class Api { function version(): int { /** @var int $result */ $result = $this->invoke("GetVersion"); return $result; } }',
            'function run() { $result = load(); logValue($result); return $result; }',
            'function run() { $result = load(); return $result + 1; }',
            'function run($result) { $result = load(); return $result; }',
            'function run() { $result =& load(); return $result; }',
            'function &run() { $result = load(); return $result; }',
            'function run(&$values) { extract($values, EXTR_REFS); $result = load(); return $result; }',
            'function run($path) { include $path; $result = load(); return $result; }',
            'function run($code) { eval($code); $result = load(); return $result; }',
            'function run() { global $result; $result = load(); return $result; }',
            'function run() { static $result; $result = load(); return $result; }',
            'function run() { try { $result = load(); return $result; } finally { logValue($result); } }',
            'function run() { $result = load(); return function () use ($result) { return $result; }; }',
            'function run() { $result = $result + 1; return $result; }',
            'function run() { $result = load(); return $other; }',
            <<<'PHP'
function config(string $content): array
{
    try {
        /** @var array<string, mixed> $config */
        $config = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

        return $config;
    } catch (JsonException $exception) {
        throw new RuntimeException('Invalid JSON config', 0, $exception);
    }
}
PHP,
        ] as $source) {
            self::assertSame([], $this->violations($source), $source);
        }
    }

    public function testAnEmptyTagCannotConsumeTheFollowingTypeAssertion(): void
    {
        $source = <<<'PHP'
function run() {
    /**
     * @var
     * @phpstan-var list<string> $result
     */
    $result = load();
    return $result;
}
PHP;

        self::assertSame([], $this->violations($source));
    }

    /** @return list<Violation> */
    private function violations(string $source): array
    {
        $facts = new FileFacts('/example.php', '<?php '.$source, $this->parseSnippet($source), [
            'file_loc' => 1, 'classes_count' => 0, 'classes' => [], 'methods' => [], 'namespaces' => [], 'interfaceParents' => [],
        ]);

        return iterator_to_array((new NoTemporaryReturnVariable)->checkFile($facts));
    }
}
