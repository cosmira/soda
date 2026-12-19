<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\FactCollector;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Analysis\Representation\RepresentationFacts;
use Cosmira\Soda\Analysis\Representation\RepresentationFlow;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class RepresentationFlowSafetyTest extends TestCase
{
    public function testReusingInterpreterResetsDeclarationsOriginsAndBudgets(): void
    {
        $project = new ProjectFacts;
        foreach (glob(__DIR__.'/../fixtures/representation/text/*.php') as $file) {
            $project->add((new FactCollector)->collect($file, ['representationFlow']));
        }

        $flow = new RepresentationFlow(12, 2000, 100);
        $first = $flow->analyze($project);
        $this->assertNotEmpty($first['candidates']);
        $this->assertSame($first, $flow->analyze($project));
        $empty = $flow->analyze(new ProjectFacts);
        $this->assertSame([], $empty['candidates']);
        $this->assertSame([], $empty['partial']);
        $this->assertSame(0, $empty['coverage']['operations']);
        $this->assertSame(0, $empty['coverage']['callables']);
    }

    public function testDuplicateTypesAcrossFilesQuarantineEveryClassBody(): void
    {
        $report = $this->report([
            'final readonly class Text { public function __construct(private string $text) {} public function value(): string { return $this->text; } }',
            'final readonly class Text { public function __construct(private string $text) {} public function roundtrip(Text $input): Text { return new Text(trim($input->value())); } } function run(Text $input): Text { return new Text(trim($input->value())); }',
        ]);
        $this->assertSame([], $report['candidates']);
        $this->assertStringContainsString('Ambiguous duplicate type declaration.', (string) json_encode($report['partial']));
        $this->assertTrue($report['coverage']['incomplete']);
    }

    public function testPrivateMethodCannotEstablishAnExternalExtractionPath(): void
    {
        $report = $this->report([
            'final readonly class Text { public function __construct(private string $text) {} private function value(): string { return $this->text; } } function run(Text $input): Text { return new Text(trim($input->value())); }',
        ]);
        $this->assertSame([], $report['candidates']);
        $this->assertStringContainsString('Method visibility is not accessible', (string) json_encode($report['partial']));
    }

    public function testPrivateMethodRemainsAccessibleWithinItsDeclaringClass(): void
    {
        $report = $this->report([
            'final readonly class Text { public function __construct(private string $text) {} private function value(): string { return $this->text; } public function normalize(): Text { return new Text(trim($this->value())); } }',
        ]);
        $this->assertNotEmpty($report['candidates']);
    }

    #[TestWith(['(string) $input->value()', 0])]
    #[TestWith(['(string) (int) $input->value()', 1])]
    #[TestWith(['(string) trim($input->value())', 1])]
    public function testOnlyARepresentationChangingCastProcessesAnExtractedValue(string $expression, int $count): void
    {
        $report = $this->report([
            'final readonly class Text {
                public function __construct(private string $text) {}
                public function value(): string { return $this->text; }
            }
            function run(Text $input): Text { return new Text('.$expression.'); }',
        ]);

        self::assertCount($count, $report['candidates']);
        self::assertSame([], $report['partial']);
    }

    #[TestWith(['function widen(float $value): float { return $value; }'])]
    #[TestWith(['function widen(int $value): float { return $value; }'])]
    public function testNativeContractsWidenIntegersToFloats(string $helper): void
    {
        $report = $this->report([
            'final readonly class Number {
                public function __construct(private int $value) {}
                public function value(): int { return $this->value; }
            }
            '.$helper.'
            function run(Number $input): Number { return new Number((int) (widen($input->value()) + 1)); }',
        ]);

        self::assertCount(1, $report['candidates']);
        self::assertSame([], $report['partial']);
    }

    public function testNativeAssignmentWidensAnIntegerToAFloatProperty(): void
    {
        $report = $this->report([
            'final readonly class Number {
                private float $value;
                public function __construct(int $value) { $this->value = $value; }
                public function value(): float { return $this->value; }
            }
            function run(Number $input): Number { return new Number((int) ($input->value() + 1)); }',
        ]);

        self::assertCount(1, $report['candidates']);
        self::assertSame([], $report['partial']);
    }

    public function testStrictNativeParameterMismatchStopsAnImpossibleCall(): void
    {
        $report = $this->report([
            'final readonly class Text { public function __construct(private string $text) {} public function value(): string { return $this->text; } } function normalize(int $value): string { return trim($value); } function run(Text $input): Text { return new Text(normalize($input->value())); }',
        ]);
        $this->assertSame([], $report['candidates']);
        $this->assertStringContainsString('Argument representation does not satisfy', (string) json_encode($report['partial']));
    }

    public function testDifferentExactClassCannotSatisfyATypedObjectParameter(): void
    {
        $report = $this->report([
            'final readonly class Text { public function __construct(private string $text) {} public function value(): string { return $this->text; } } final readonly class Other { public function __construct(private string $text) {} public function value(): string { return $this->text; } } function normalize(Text $input): string { return trim($input->value()); } function run(Other $input): Other { return new Other(normalize($input)); }',
        ]);
        $this->assertSame([], $report['candidates']);
        $this->assertStringContainsString('Argument representation does not satisfy', (string) json_encode($report['partial']));
    }

    #[TestWith(['private array $text;', '', 0])]
    #[TestWith(['private Other $text;', '', 0])]
    #[TestWith(['private string $text; private string $other;', '', 0])]
    #[TestWith(['', '', 0])]
    #[TestWith(['private string $text;', 'trim($this->text);', 0])]
    #[TestWith(['private readonly string $text;', '$this->text = "first";', 0])]
    #[TestWith(['private string $text;', '$this->text = "first";', 1])]
    #[TestWith(['private readonly string $text;', '', 1])]
    #[TestWith(['private ?string $text;', '', 1])]
    #[TestWith(['private string|null $text;', '', 1])]
    #[TestWith(['private $text;', '', 1])]
    public function testReconstructionRequiresValidFieldInitialization(string $field, string $before, int $expected): void
    {
        $report = $this->report(['final class Text {
            '.$field.'
            public function __construct(string $value) { '.$before.' $this->text = $value; }
            public function value(): string { return $this->text; }
        }
        function run(): Text { $input = new Text("Ada"); return new Text(trim($input->value())); }']);

        self::assertCount($expected, $report['candidates']);
        if ($expected === 0) {
            self::assertNotEmpty($report['partial']);
        }
    }

    #[TestWith(['readonly class Text', 'private string $text'])]
    #[TestWith(['class Text', 'private readonly string $text'])]
    public function testPromotionAlreadyInitializesReadonlyFields(string $type, string $parameter): void
    {
        $report = $this->report(['final '.$type.' {
            public function __construct('.$parameter.') { $this->text = trim($text); }
            public function value(): string { return $this->text; }
        }
        function run(Text $input): Text { return new Text(trim($input->value())); }']);

        self::assertSame([], $report['candidates']);
        self::assertNotEmpty($report['partial']);
    }

    #[TestWith(['?string', 1])]
    #[TestWith(['null|string', 1])]
    #[TestWith(['int|string', 1])]
    #[TestWith(['int|array', 0])]
    public function testCallsAndReturnsUseTheSameNativeAlternatives(string $type, int $expected): void
    {
        $report = $this->report(['final readonly class Text {
            public function __construct(private string $text) {}
            public function value(): string { return $this->text; }
        }
        function clean('.$type.' $text): '.$type.' { return trim($text); }
        function run(Text $input): Text { return new Text(clean($input->value())); }']);

        self::assertCount($expected, $report['candidates']);
    }

    #[TestWith(['string $suffix = null', '', 1])]
    #[TestWith(['string $suffix = null', ', null', 1])]
    #[TestWith(['string|int $suffix = null', ', suffix: null', 1])]
    #[TestWith(['string $suffix = ""', ', null', 0])]
    public function testNullDefaultMakesTheParameterNullable(string $parameter, string $argument, int $expected): void
    {
        $report = $this->report(['final readonly class Text {
            public function __construct(public string $value) {}
        }
        function clean(string $text, '.$parameter.'): string { return trim($text); }
        function run(Text $input): Text { return new Text(clean($input->value'.$argument.')); }']);

        self::assertCount($expected, $report['candidates']);
        if ($expected === 0) {
            self::assertStringContainsString('Argument representation does not satisfy', (string) json_encode($report['partial']));
        } else {
            self::assertSame([], $report['partial']);
        }
    }

    #[TestWith(['$input->__construct("Ada")->value()'])]
    #[TestWith(['$input->__CONSTRUCT("Ada")->value()'])]
    public function testExplicitConstructorCallsDoNotAllocateObjects(string $expression): void
    {
        $report = $this->report(['final class Text {
            public function __construct(private string $text) {}
            public function value(): string { return $this->text; }
        }
        function run(Text $input): Text { return new Text(trim('.$expression.')); }']);

        self::assertSame([], $report['candidates']);
        self::assertStringContainsString('Explicit constructor calls', (string) json_encode($report['partial']));
    }

    #[TestWith(['name: "Ada"', 0])]
    #[TestWith(['...["name" => "Ada"]', 0])]
    #[TestWith(['"Ada"', 1])]
    public function testAllocationWithoutConstructorAcceptsPositionalArguments(string $arguments, int $expected): void
    {
        $report = $this->report(['final class Marker {}
        final class Text {
            public function __construct(private string $text) {}
            public function value(): string { return $this->text; }
        }
        function run(Text $input): Text {
            new Marker('.$arguments.');
            return new Text(trim($input->value()));
        }']);

        self::assertCount($expected, $report['candidates']);
        if ($expected === 0) {
            self::assertStringContainsString('without a constructor', (string) json_encode($report['partial']));
        }
    }

    #[TestWith(['new Text(text: trim($input->value()), "a")'])]
    #[TestWith(['new Text($input->value(text: "a", "b"))'])]
    public function testPositionalArgumentAfterNamedArgumentStopsThePath(string $expression): void
    {
        $report = $this->report(['final class Text {
            public function __construct(private string $text, string $suffix = "") {}
            public function value(string $text = "", string $suffix = ""): string { return trim($this->text); }
        }
        function run(Text $input): Text { return '.$expression.'; }']);

        self::assertSame([], $report['candidates']);
        self::assertStringContainsString('Positional argument after a named argument', (string) json_encode($report['partial']));
    }

    #[TestWith(['string $prefix = "", string $text', 'text: $input->value()', 0])]
    #[TestWith(['string $prefix = "", string $text', 'text: $input->value(), prefix: ""', 1])]
    #[TestWith(['string $text, string $suffix = ""', 'text: $input->value()', 1])]
    public function testOnlyTrailingDefaultsCanBeOmitted(string $parameters, string $arguments, int $expected): void
    {
        $report = $this->report(['final readonly class Text {
            public function __construct(private string $text) {}
            public function value(): string { return $this->text; }
        }
        function clean('.$parameters.'): string { return trim($text); }
        function run(Text $input): Text { return new Text(clean('.$arguments.')); }']);

        self::assertCount($expected, $report['candidates']);
        if ($expected === 0) {
            self::assertStringContainsString('A required argument is missing.', (string) json_encode($report['partial']));
        }
    }

    #[TestWith(['consume(missing())'])]
    #[TestWith(['consume(missing(), unreachable())'])]
    #[TestWith(['consume()'])]
    #[TestWith(['new Sink(missing())'])]
    #[TestWith(['new Marker(missing())'])]
    public function testAnIgnoredArgumentStillHasToBeEvaluated(string $call): void
    {
        $report = $this->report(['final class Marker {}
        final class Sink { public function __construct(mixed $value) {} }
        function consume(mixed $value = missing, mixed $next = null): void {}
        final readonly class Text {
            public function __construct(private string $text) {}
            public function value(): string { return $this->text; }
        }
        function run(Text $input): Text {
            '.$call.';
            return new Text(trim($input->value()));
        }']);

        self::assertSame([], $report['candidates']);
        self::assertNotEmpty($report['partial']);
        if ($call !== 'consume()') {
            self::assertStringContainsString('missing', (string) json_encode($report['partial']));
        }
        self::assertStringNotContainsString('unreachable', (string) json_encode($report['partial']));
    }

    public function testAnUnusedMixedInputDoesNotInterruptThePath(): void
    {
        $report = $this->report(['function consume(mixed $value): void {}
        final readonly class Text {
            public function __construct(private string $text) {}
            public function value(): string { return $this->text; }
        }
        function run(Text $input, mixed $context): Text {
            consume($context);
            return new Text(trim($input->value()));
        }']);

        self::assertCount(1, $report['candidates']);
    }

    public function testUnresolvedConstructorOperationStopsFurtherInitialization(): void
    {
        $report = $this->report([
            'final class Text { private string $text; public function __construct(string $text) { validate($text); $this->text = $text; } public function value(): string { return $this->text; } } function run(Text $input): Text { return new Text(trim($input->value())); }',
        ]);
        $this->assertSame([], $report['candidates']);
        $this->assertNotEmpty($report['partial']);
        $this->assertStringContainsString('validate', (string) json_encode($report['partial']));
    }

    public function testInvalidHelperReturnContractCannotSupplyAReconstructionPath(): void
    {
        $report = $this->report([
            'final readonly class Text { public function __construct(private string $text) {} public function value(): string { return $this->text; } } function normalize(Text $input): int { return trim($input->value()); } function run(Text $input): Text { return new Text(normalize($input)); }',
        ]);
        $this->assertSame([], $report['candidates']);
        $this->assertStringContainsString('Returned representation does not satisfy', (string) json_encode($report['partial']));
    }

    public function testInvalidRootReturnRollsBackItsProvisionalReconstructionWitness(): void
    {
        $report = $this->report([
            'final readonly class Text { public function __construct(private string $text) {} public function value(): string { return $this->text; } } function run(Text $input): string { return new Text(trim($input->value())); }',
        ]);
        $this->assertSame([], $report['candidates']);
        $this->assertSame(0, $report['coverage']['raw_signals']);
        $this->assertStringContainsString('Returned representation does not satisfy', (string) json_encode($report['partial']));
    }

    public function testUnknownTrailingOperationRollsBackEarlierFrameWitnesses(): void
    {
        $report = $this->report([
            'final readonly class Text { public function __construct(private string $text) {} public function value(): string { return $this->text; } } function run(Text $input): Text { $result = new Text(trim($input->value())); mutate($result); return $result; }',
        ]);
        $this->assertSame([], $report['candidates']);
        $this->assertSame(0, $report['coverage']['raw_signals']);
        $this->assertStringContainsString('mutate', (string) json_encode($report['partial']));
    }

    #[TestWith(['public function __construct(public string $text) {}', 1])]
    #[TestWith(['public string $text; public function __construct(string $text) { $this->text = $text; }', 1])]
    #[TestWith(['public function __construct(public private(set) string $text) {}', 1])]
    #[TestWith(['public function __construct(protected string $text) {}', 0])]
    #[TestWith(['private string $text; public function __construct(string $text) { $this->text = $text; }', 0])]
    public function testExternalExtractionUsesReadVisibility(string $members, int $expected): void
    {
        $report = $this->report([
            'final readonly class Text { '.$members.' } function run(Text $input): Text { return new Text(trim($input->text)); }',
        ]);

        self::assertCount($expected, $report['candidates']);
    }

    public function testExternalPrivateFieldCannotEstablishAnExtractionPath(): void
    {
        $report = $this->report([
            'final readonly class Text { public function __construct(private string $text) {} } function run(Text $input): Text { return new Text(trim($input->text)); }',
        ]);
        $this->assertSame([], $report['candidates']);
        $this->assertStringContainsString('Field visibility cannot be established', (string) json_encode($report['partial']));
    }

    public function testPotentialIntegerOverflowRemainsUnknownWithoutNumericBounds(): void
    {
        $report = $this->report([
            'final readonly class Amount { public function __construct(private int $value) {} public function value(): int { return $this->value; } } function run(Amount $input): Amount { return new Amount($input->value() + 1); }',
        ]);
        $this->assertSame([], $report['candidates']);
        $this->assertStringContainsString('integer overflow contract is unresolved', (string) json_encode($report['partial']));
    }

    #[TestWith(['trim($this->left), $this->right', 1, 0])]
    #[TestWith(['$this->left, trim($this->right)', 1, 0])]
    #[TestWith(['\\md5($this->left), trim($this->right)', 0, 1])]
    #[TestWith(['trim($this->left), \\md5($this->right)', 0, 1])]
    #[TestWith(['$this->left, $this->right', 0, 0])]
    public function testReconstructionConsidersBothFields(string $args, int $candidates, int $excluded): void
    {
        $report = $this->report([
            'final readonly class Pair {
                public function __construct(private string $left, private string $right) {}
                public function normalize(): Pair { return new Pair('.$args.'); }
            }',
        ]);
        self::assertCount($candidates, $report['candidates']);
        self::assertCount($excluded, $report['excluded']);
    }

    #[TestWith(['abstract', 0])]
    #[TestWith(['final', 1])]
    public function testReconstructionRequiresAnInstantiableClass(string $modifier, int $expected): void
    {
        $report = $this->report([
            $modifier.' class Text {
                public function __construct(private string $text) {}
                public function value(): string { return $this->text; }
            }
            function run(): Text { return new Text(trim((new Text("hello"))->value())); }',
        ]);

        self::assertCount($expected, $report['candidates']);
        if ($modifier === 'abstract') {
            self::assertStringContainsString('Cannot instantiate abstract class FlowSafety', (string) json_encode($report['partial']));
        }
    }

    public function testAbstractClassCanStillProvideAStaticOperation(): void
    {
        $report = $this->report([
            'abstract class Format { final public static function clean(string $value): string { return trim($value); } }
            final class Text {
                public function __construct(private string $text) {}
                public function normalize(): Text { return new Text(Format::clean($this->text)); }
            }',
        ]);

        self::assertCount(1, $report['candidates']);
    }

    public function testMissingIndexedConstructorFailsAtTheBrokenReference(): void
    {
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse(
            '<?php class Text { function __construct() {} } function make(): Text { return new Text(); }'
        );
        $facts = RepresentationFacts::collect($nodes);
        unset($facts['callables']['text::__construct']);
        $project = new ProjectFacts;
        $project->files['input.php'] = ['representationFlow' => $facts];

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Missing constructor facts for text::__construct');
        (new RepresentationFlow(12, 2000, 100))->analyze($project);
    }

    public function testUnresolvedSelfAllocationLeavesAnExplicitGap(): void
    {
        $report = $this->report(['function make() { return new self(); }']);

        self::assertTrue($report['coverage']['incomplete']);
        self::assertStringContainsString('Constructor or representation declaration is unknown.', (string) json_encode($report['partial']));
    }

    public function testStaticMethodHasNoInstanceEvenWhenCalledThroughAnObject(): void
    {
        $report = $this->report([
            'final readonly class Text {
                public function __construct(private string $text) {}
                public static function normalize(): Text { return new Text(trim($this->text)); }
            }
            function run(Text $input): Text { return $input->normalize(); }',
        ]);
        self::assertSame([], $report['candidates']);
    }

    private function report(array $bodies): array
    {
        $paths = [];
        $project = new ProjectFacts;

        try {
            foreach ($bodies as $body) {
                $path = tempnam(sys_get_temp_dir(), 'soda-flow-safety-');
                $paths[] = $path;
                file_put_contents($path, '<?php namespace FlowSafety; use function trim; '.$body);
                $project->add((new FactCollector)->collect($path, ['representationFlow']));
            }

            return (new RepresentationFlow(12, 2000, 100))->analyze($project);
        } finally {
            foreach ($paths as $path) {
                unlink($path);
            }
        }
    }
}
