<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\FactCollector;
use Cosmira\Soda\Analysis\ParserException;
use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Structure\MaxArguments;
use Cosmira\Soda\Rules\Structure\MaxFileLoc;
use Cosmira\Soda\Rules\Usage\NoUnusedMethods;
use PhpParser\Node;
use PhpParser\Node\Stmt\Nop;
use PhpParser\NodeFinder;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class FactCollectorTest extends TestCase
{
    public function testParseReturnsSourceNodesAndLogicalLines(): void
    {
        $file = $this->tempFile("<?php\nfinal class ParsedClass {}\n");

        try {
            $parsed = (new FactCollector())->collect($file);

            $this->assertSame("<?php\nfinal class ParsedClass {}\n", $parsed->source);
            $this->assertNotSame([], $parsed->nodes);
            $this->assertSame(1, $parsed->metrics['file_loc']);
        } finally {
            unlink($file);
        }
    }

    #[TestWith(['BODY', 'run'])]
    #[TestWith(['class Job { BODY }', 'Job::run'])]
    public function testConditionalDeclarationsKeepSeparateMeasurements(string $wrapper, string $name): void
    {
        $complex = 'function run($n) { if ($n) { if ($n > 1) { return 2; } return 1; } return 0; }';
        $simple = 'function run() { return 0; }';
        $source = str_replace('BODY', $complex, $wrapper).' } else { '.str_replace('BODY', $simple, $wrapper);
        $file = $this->tempFile('<?php if (FLAG) { '.$source.' }');

        try {
            $facts = (new FactCollector)->collect($file, ['complexity', 'nesting', 'returns', 'cognitive']);
            $rows = iterator_to_array($facts->rows('method'));
            self::assertSame([$name, $name], array_column($rows, 'name'));
            self::assertSame([3, 1], array_column($rows, 'complexity'));
            self::assertSame([2, 0], array_column($rows, 'nesting'));
            self::assertSame([3, 1], array_column($rows, 'returns'));
            self::assertSame([3, 0], array_column($rows, 'cognitive_complexity'));
        } finally {
            unlink($file);
        }
    }

    public function testParseCountsSingleLineSourceWithoutNewline(): void
    {
        $file = $this->tempFile('<?php echo 1;');

        try {
            $this->assertSame(1, (new FactCollector())->collect($file)->metrics['file_loc']);
        } finally {
            unlink($file);
        }
    }

    public function testLogicalLinesExcludeBlankCommentAndPhpOpenTagOnlyLines(): void
    {
        $file = $this->tempFile(<<<'PHP'
<?php

/**
 * Documentation does not make the file longer.
 */
final class Example
{
    // A standalone comment is not code.
    public function run(): void // An inline comment keeps the code line.
    {
        /* Neither is this block. */
        doWork();
    }
}
PHP);

        try {
            $parsed = (new FactCollector())->collect($file);

            $this->assertSame(7, $parsed->metrics['file_loc']);
        } finally {
            unlink($file);
        }
    }

    public function testParseThrowsForInvalidPhpFile(): void
    {
        $file = $this->tempFile("<?php\nif ( {\n");

        try {
            $this->expectException(ParserException::class);
            $this->expectExceptionMessage('Cannot parse '.$file.':');

            (new FactCollector())->collect($file);
        } finally {
            unlink($file);
        }
    }

    public function testImportConflictPreservesSourceAndLine(): void
    {
        $file = $this->tempFile("<?php\nuse A\\One;\nuse B\\One;");

        try {
            $issues = (new Runner)->check([$file], [new MaxArguments(3)])->violations;
            self::assertSame(['parse_error'], $issues->pluck('rule')->all());
            self::assertSame(3, $issues->first()->line);
            self::assertStringContainsString('Cannot parse '.$file.':', $issues->first()->message);
        } finally {
            unlink($file);
        }
    }

    public function testDirectoryCannotPassAsAnEmptySourceFile(): void
    {
        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('Cannot read '.__DIR__);

        (new FactCollector())->collect(__DIR__);
    }

    public function testParseThrowsForUnreadableFile(): void
    {
        $file = sys_get_temp_dir().'/soda-missing-'.uniqid().'.php';

        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('Cannot read '.$file);

        (new FactCollector())->collect($file);
    }

    public function testMovedDeclarationsUseTheirCurrentParentsDuringCollection(): void
    {
        $source = '<?php class Root {} class Moved {} if (enabled()) { class Conditional {} }';
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse($source);
        self::assertNotNull($nodes);
        $nodes[1]->setAttribute('parent', $nodes[2]);
        $parser = $this->createStub(Parser::class);
        $parser->method('parse')->willReturn($nodes);
        $file = $this->tempFile($source);

        try {
            $facts = (new FactCollector($parser))->collect($file, ['naming']);
            self::assertSame(['Root' => true, 'Moved' => true, 'Conditional' => false],
                array_column($facts->metrics['naming']['types'], 'unconditional', 'name'));
        } finally {
            unlink($file);
        }
    }

    public function testInjectedParserMayPreserveOriginalStatementKeys(): void
    {
        $parser = $this->createStub(Parser::class);
        $node = new Nop;
        $parser->method('parse')->willReturn([7 => $node]);
        $file = $this->tempFile('<?php ;');

        try {
            self::assertSame([$node], (new FactCollector($parser))->collect($file, [])->nodes);
        } finally {
            unlink($file);
        }
    }

    #[TestWith(['function available($items) { foreach ($items as $item) { if ($item) { return true; } return false; } }'])]
    #[TestWith(['function deliver(bool $fast) { if ($fast) { enqueue(); } else { send(); } }'])]
    #[TestWith(['function read($a, $b) { return func_get_arg(0); }'])]
    #[TestWith(['function retry($keys) { foreach ((array) $keys as $key) { try { return run($key); } catch (Exception $e) {} } throw $e; }'])]
    #[TestWith(['function report() { try { run(); } catch (Exception $e) { Logger::log($e); } }'])]
    #[TestWith(['class Screen { function listen() { $this->on("key", function ($key) { if ($key) { run(); } }); } }'])]
    #[TestWith(['function check($s) { return substr($s, 0, 2) === "ab" || strpos($s, "a", 3) !== false; }'])]
    #[TestWith(['function locale() { return setlocale(LC_ALL, ["0"]); }'])]
    #[TestWith(['function fill(array $data) { $data["key"] = $data["key"] ?? 1; }'])]
    #[TestWith(['class Job { private static function run() {} function handle() { call_user_func("Job::run"); } }'])]
    #[TestWith(['class Job { private function run($x) { return $x; } function handler() { return [$this, "run"]; } }'])]
    #[TestWith(['class Job { private function run($x) { return $x; } function handler() { return fn ($x) => $this->run($x); } }'])]
    public function testNestedParserKeysDoNotChangeStandardFindings(string $body): void
    {
        $source = '<?php '.$body;
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse($source);
        self::assertNotNull($nodes);
        foreach ((new NodeFinder)->findInstanceOf($nodes, Node::class) as $node) {
            foreach ($node->getSubNodeNames() as $field) {
                $values = $node->$field;
                if (is_array($values) && $values !== []) {
                    $node->$field = array_combine(range(7, 7 + 2 * (count($values) - 1), 2), $values);
                }
            }
        }

        $parser = $this->createStub(Parser::class);
        $parser->method('parse')->willReturn($nodes);
        $file = $this->tempFile($source);

        try {
            $expected = (new Runner)->check([$file], RuleCatalog::standard());
            $actual = (new Runner(new FactCollector($parser)))->check([$file], RuleCatalog::standard());
            self::assertEquals($expected->violations->all(), $actual->violations->all());
        } finally {
            unlink($file);
        }
    }

    public function testMultipleRulesAndDuplicatePathsShareOneParse(): void
    {
        $source = "<?php\nfunction run(\$one, \$two) {}\nrun(1, 2);";
        $file = $this->tempFile($source);
        $parser = $this->createMock(Parser::class);
        $parser->expects($this->once())->method('parse')->with($source)
            ->willReturn((new ParserFactory)->createForNewestSupportedVersion()->parse($source));

        try {
            $result = (new Runner(new FactCollector($parser)))->check([$file, $file], Soda::configure()->with([
                new MaxArguments(1), new MaxFileLoc(1), new NoUnusedMethods,
            ])->checks());
            $this->assertCount(2, $result->violations);
        } finally {
            unlink($file);
        }
    }

    public function testEmptyFileProducesFactsWithoutAnError(): void
    {
        $file = $this->tempFile('');

        try {
            $facts = (new FactCollector)->collect($file);
            $this->assertSame([], $facts->nodes);
            $this->assertSame(0, $facts->metrics['file_loc']);
        } finally {
            unlink($file);
        }
    }

    private function tempFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'soda_throwing_parser_');
        $this->assertNotFalse($path);
        file_put_contents($path, $contents);

        return $path;
    }
}
