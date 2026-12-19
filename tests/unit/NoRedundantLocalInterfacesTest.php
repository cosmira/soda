<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Architecture\NoRedundantLocalInterfaces;
use Cosmira\Soda\Tests\ParsesPhpSnippets;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NoRedundantLocalInterfacesTest extends TestCase
{
    use ParsesPhpSnippets;

    public function testAlternativeDeclarationsContributeAllReachableTypes(): void
    {
        $sources = [
            '<?php if ($legacy) { interface Port { function send(Input $value): Output; } }',
            '<?php if (!$legacy) { interface Port { /** @return Receipt */ function send(); } }',
            '<?php interface Input {} interface Output {} interface Receipt {} interface Unused {}',
        ];

        $files = [];

        try {
            foreach ($sources as $source) {
                $path = tempnam(sys_get_temp_dir(), 'soda-port-');
                $files[] = $path;
                file_put_contents($path, $source);
            }

            foreach ([$files, array_reverse($files)] as $paths) {
                $result = (new Runner)->check($paths, [new NoRedundantLocalInterfaces(['Port'])]);
                self::assertSame(['Unused'], $result->violations->pluck('class')->all());
            }
        } finally {
            foreach ($files as $file) {
                unlink($file);
            }
        }
    }

    #[DataProvider('pipelineRegressions')]
    public function testPipelinePreservesValidCodeAndDetectsControl(string $valid, string $invalid): void
    {
        $this->assertRulePipeline('no_redundant_local_interfaces', $valid, $invalid);
    }

    public static function pipelineRegressions(): iterable
    {
        yield 'exception interface used by a method contract' => [
            'namespace App; interface Failure extends \Throwable {} class Job { /** @phpstan-throws Failure */ function run() {} }',
            'namespace App; interface Failure extends \Throwable {} class Job { /** @throws \Exception Failure */ function run() {} }',
        ];
        yield 'Serializable Closure: PHPDoc property is a type consumer' => [
            'namespace App; interface Signer { function sign(); } class Signed { /** @var \\App\\Signer|null */ private $signer; }',
            'namespace App; interface Signer { function sign(); } /** Documents \\App\\Signer. */ class Signed {}',
        ];
    }

    #[DataProvider('mixinConsumers')]
    public function testMixinDeclarationConsumesTheQualifiedInterface(string $consumer, int $expected): void
    {
        $this->assertDocumentedConsumer($consumer, $expected, '@mixin \\Contracts\\Selfish');
    }

    #[DataProvider('methodConsumers')]
    public function testMethodDeclarationConsumesOnlySignatureTypes(string $consumer, int $expected): void
    {
        $this->assertDocumentedConsumer($consumer, $expected, '@method static \\Contracts\\Selfish make()');
    }

    #[DataProvider('importedConsumers')]
    public function testDocumentedTypesResolveOnlyTheirDeclarationScope(string $consumer, int $expected): void
    {
        $this->assertDocumentedConsumer($consumer, $expected, '@return \\Contracts\\Selfish');
    }

    #[DataProvider('multilineConsumers')]
    public function testMultilineTagsPreserveTheirCompleteType(string $consumer, int $expected): void
    {
        $this->assertDocumentedConsumer($consumer, $expected, '@mixin \\Contracts\\Selfish');
    }

    #[DataProvider('propertyConsumers')]
    public function testPropertyTagsConsumeOnlyTheirDeclaredTypes(string $consumer, int $expected): void
    {
        $this->assertDocumentedConsumer($consumer, $expected, '@property \\Contracts\\Selfish $self');
    }

    #[DataProvider('requiredImplementationConsumers')]
    public function testTraitImplementationRequirementsConsumeTheirInterface(string $consumer, int $expected): void
    {
        $this->assertDocumentedConsumer($consumer, $expected, '@phpstan-require-implements \\Contracts\\Selfish');
    }

    public static function requiredImplementationConsumers(): iterable
    {
        yield 'Fortify trait requires its qualified interface' => ['/** @phpstan-require-implements \\Contracts\\Subject */ trait Authenticatable {}', 0];
        yield 'trait requirement resolves class import' => ['namespace App; use Contracts\\Subject as Account; /** @phpstan-require-implements Account */ trait Authenticatable {}', 0];
        yield 'trait requirement spans decorated lines' => ['/**
            * @phpstan-require-implements
            * \\Contracts\\Subject
            */ trait Authenticatable {}', 0];
        yield 'class cannot declare a trait requirement' => ['/** @phpstan-require-implements \\Contracts\\Subject */ class Account {}', 1];
        yield 'function cannot declare a trait requirement' => ['/** @phpstan-require-implements \\Contracts\\Subject */ function account() {}', 1];
        yield 'property cannot declare a trait requirement' => ['class Account { /** @phpstan-require-implements \\Contracts\\Subject */ public $account; }', 1];
        yield 'requirement prose is not a tag' => ['/** Mentions @phpstan-require-implements \\Contracts\\Subject. */ trait Authenticatable {}', 1];
        yield 'requirement description is not a type' => ['/** @phpstan-require-implements Other \\Contracts\\Subject describes another interface. */ trait Authenticatable {}', 1];
        yield 'unfinished requirement type is not a consumer' => ['/** @phpstan-require-implements External<\\Contracts\\Subject */ trait Authenticatable {}', 1];
    }

    public static function propertyConsumers(): iterable
    {
        yield 'Cashier order item declares an unnamed property type' => ['namespace App; use Contracts\\Subject as Entry; /** @property Entry orderable */ class Item {}', 0];
        yield 'explicit property type without a name' => ['namespace App; use Contracts\\Subject as Entry; /** @property Entry */ class Item {}', 0];
        yield 'named property type' => ['namespace App; use Contracts\\Subject as Entry; /** @property Entry $entry */ class Item {}', 0];
        yield 'property read generic type' => ['namespace App; use Contracts\\Subject as Entry; /** @property-read array<int, class-string<Entry>> $entries */ class Item {}', 0];
        yield 'property write on trait' => ['namespace App; use Contracts\\Subject as Entry; /** @property-write Entry $entry */ trait Item {}', 0];
        yield 'property type does not consume its default' => ['namespace App; use Contracts\\Subject as Entry; /** @property Entry $entry = \\Contracts\\Unused::class */ class Item {}', 0];
        yield 'property name is not a type' => ['namespace App; use Contracts\\Subject as Entry; /** @property string $Entry */ class Item {}', 1];
        yield 'property description is not a type' => ['namespace App; use Contracts\\Subject as Entry; /** @property string $entry Entry describes another class. */ class Item {}', 1];
        yield 'quoted literal is not a property type' => ['namespace App; use Contracts\\Subject as Entry; /** @property "Entry" $entry */ class Item {}', 1];
        yield 'property shape key is not a type' => ['namespace App; use Contracts\\Subject as Entry; /** @property array{Entry: string} $entry */ class Item {}', 1];
        yield 'property default is not a type' => ['namespace App; use Contracts\\Subject as Entry; /** @property string $entry = Entry::class */ class Item {}', 1];
        yield 'template variable shadows the property class alias' => ['namespace App; use Contracts\\Subject as Entry; /**
            * @template Entry
            * @property Entry $entry
            */ class Item {}', 1];
        yield 'prose does not declare a property tag' => ['namespace App; use Contracts\\Subject as Entry; /** Mentions @property Entry for readers. */ class Item {}', 1];
        yield 'function cannot declare a magic property' => ['namespace App; use Contracts\\Subject as Entry; /** @property Entry $entry */ function item() {}', 1];
        yield 'native property cannot declare another magic property' => ['namespace App; use Contracts\\Subject as Entry; class Item { /** @property Entry $entry */ public string $text; }', 1];
    }

    public static function multilineConsumers(): iterable
    {
        yield 'existing fully qualified multiline property' => ['class Registry { /**
         * @var array<\\Contracts\\Subject,
         * int>
         */ public array $items; }', 0];
        yield 'imported multiline property' => ['namespace App; use Contracts\\Subject as Entry; class Registry { /**
         * @var array<int,
         * class-string<Entry>>
         */ public array $items; }', 0];
        yield 'multiline parameter' => ['namespace App; use Contracts\\Subject as Entry; /**
         * @param array<int,
         * Entry> $items
         */ function consume($items) {}', 0];
        yield 'multiline return' => ['namespace App; use Contracts\\Subject as Entry; /**
         * @return array<int,
         * Entry>
         */ function consume() {}', 0];
        yield 'multiline method signature' => ['namespace App; use Contracts\\Subject as Entry; /**
         * @method static array<int,
         * Entry> consume(
         *     list<Entry> $items
         * )
         */ class Registry {}', 0];
        yield 'multiline template bound' => ['namespace App; use Contracts\\Subject as Entry; /**
         * @template T of array<int,
         * Entry>
         */ class Registry {}', 0];
        yield 'prose continuation is not a type' => ['namespace App; use Contracts\\Subject as Entry; /**
         * @return string
         * Entry describes another class.
         */ function consume() {}', 1];
        yield 'next tag cannot close an unfinished type' => ['namespace App; use Contracts\\Subject as Entry; /**
         * @return array<int,
         * @see Entry>
         */ function consume() {}', 1];
        yield 'next tag does not swallow a later type' => ['namespace App; use Contracts\\Subject as Entry; /**
         * @param string $name
         * @return array<int,
         * Entry>
         */ function consume($name) {}', 0];
    }

    public static function importedConsumers(): iterable
    {
        yield 'promoted property' => ['namespace App; use Contracts\Subject as Entry; class Box { function __construct(/** @var list<Entry> */ public array $items) {} }', 0];
        yield 'ordinary parameter cannot declare a property' => ['namespace App; use Contracts\Subject as Entry; class Box { function __construct(/** @var Entry */ $item) {} }', 1];
        yield 'generic implementation' => ['namespace App; use Contracts\Subject as Entry; /** @implements Collection<list<Entry>> */ class Box implements Collection {}', 0];
        yield 'generic parent alias' => ['namespace App; use Contracts\Subject as Entry; use Lib\Collection as Items; /** @phpstan-extends Items<Entry> */ class Box extends Items {}', 0];
        yield 'generic trait' => ['namespace App; use Contracts\Subject as Entry; class Box { /** @use Items<Entry> */ use Items; }', 0];
        yield 'generic implementation alone' => ['namespace App; use Contracts\Subject as Entry; /** @implements Entry<string> */ class Box implements Entry { function run() {} }', 1];
        yield 'unrelated implementation' => ['namespace App; use Contracts\Subject as Entry; /** @implements Missing<Entry> */ class Box implements Other {}', 1];
        yield 'unfinished inheritance type' => ['namespace App; use Contracts\Subject as Entry; /** @extends Collection<Entry */ class Box extends Collection {}', 1];
        yield 'invalid union of parents' => ['namespace App; use Contracts\Subject as Entry; /** @extends Collection<int>|Other<Entry> */ class Box extends Collection {}', 1];
        yield 'union inside argument' => ['namespace App; use Contracts\Subject as Entry; /** @extends Collection<Entry|Other> */ class Box extends Collection {}', 0];
        yield 'generic trait with shadowed alias' => ['namespace App; use Contracts\Subject as Entry; /** @template Entry */ class Box { /** @use Items<Entry> */ use Items; }', 1];
        yield 'generic description' => ['namespace App; use Contracts\Subject as Entry; /** @extends Collection<string> Entry */ class Box extends Collection {}', 1];
        yield 'LSP registry property' => ['namespace App; use Contracts\\Subject; class Registry { /** @var array<int, class-string<Subject>> */ public array $entries = []; }', 0];
        yield 'throws union' => ['namespace App; use Contracts\Subject as Entry; /** @throws \RuntimeException|Entry */ function run() {}', 0];
        yield 'throws description' => ['namespace App; use Contracts\Subject as Entry; /** @throws \RuntimeException Entry */ function run() {}', 1];
        yield 'throws on class' => ['namespace App; use Contracts\Subject as Entry; /** @throws Entry */ class Box {}', 1];
        yield 'output parameter' => ['namespace App; use Contracts\Subject as Entry; /** @param-out list<Entry> $items */ function fill(&$items) {}', 0];
        yield 'Psalm output' => ['namespace App; use Contracts\Subject as Entry; /** @psalm-param-out Entry $item */ function fill(&$item) {}', 0];
        yield 'closure receiver' => ['namespace App; use Contracts\Subject as Entry; /** @param-closure-this Entry $fn */ function bind(\Closure $fn) {}', 0];
        yield 'narrowing assertion' => ['namespace App; use Contracts\Subject as Entry; /** @phpstan-assert Entry $item */ function check($item) {}', 0];
        yield 'negative assertion' => ['namespace App; use Contracts\Subject as Entry; /** @psalm-assert-if-false !Entry $item */ function check($item) {}', 0];
        yield 'exact assertion' => ['namespace App; use Contracts\Subject as Entry; /** @phpstan-assert-if-true =Entry $this->item */ class Box {}', 1];
        yield 'asserted property' => ['namespace App; use Contracts\Subject as Entry; class Box { /** @phpstan-assert-if-true =Entry $this->item */ function valid() {} }', 0];
        yield 'assertion description' => ['namespace App; use Contracts\Subject as Entry; /** @phpstan-assert string $item Entry */ function check($item) {}', 1];
        yield 'missing assertion target' => ['namespace App; use Contracts\Subject as Entry; /** @phpstan-assert Entry */ function check() {}', 1];
        yield 'unsupported assertion tag' => ['namespace App; use Contracts\Subject as Entry; /** @assert Entry $item */ function check($item) {}', 1];
        yield 'method output' => ['namespace App; use Contracts\Subject as Entry; class Box { /** @phpstan-self-out self<Entry> */ function fill() {} }', 0];
        yield 'static method has no receiver' => ['namespace App; use Contracts\Subject as Entry; class Box { /** @phpstan-self-out self<Entry> */ static function fill() {} }', 1];
        yield 'free function has no receiver' => ['namespace App; use Contracts\Subject as Entry; /** @psalm-this-out Box<Entry> */ function fill() {}', 1];
        yield 'PHPStan return' => ['namespace App; use Contracts\\Subject as Entry; /** @phpstan-return list<Entry> */ function entries() {}', 0];
        yield 'Psalm parameter' => ['namespace App; use Contracts\\Subject as Entry; /** @psalm-param array{item: Entry} $data */ function consume($data) {}', 0];
        yield 'PHPStan template bound' => ['namespace App; use Contracts\\Subject as Entry; /** @phpstan-template T of Entry */ class Registry {}', 0];
        yield 'Psalm template shadows class alias' => ['namespace App; use Contracts\\Subject as Entry; /** @psalm-template Entry */ class Registry { /** @return Entry */ function entry() {} }', 1];
        yield 'prefixed magic method' => ['namespace App; use Contracts\\Subject as Entry; /** @psalm-method static Entry find() */ class Registry {}', 0];
        yield 'prefixed property type' => ['namespace App; use Contracts\\Subject as Entry; class Registry { /** @phpstan-var Entry */ public $item; }', 0];
        yield 'vendor tag in prose' => ['namespace App; use Contracts\\Subject as Entry; /** See @psalm-return Entry */ function entries() {}', 1];
        yield 'unsupported vendor' => ['namespace App; use Contracts\\Subject as Entry; /** @custom-return Entry */ function entries() {}', 1];
        yield 'aliased return' => ['namespace App; use Contracts\\Subject as Entry; class Registry { /** @return list<Entry> */ function entries() {} }', 0];
        yield 'grouped class import' => ['namespace App; use Contracts\\{Subject as Entry}; /** @mixin Entry */ class Registry {}', 0];
        yield 'mixed grouped import kinds' => ['namespace App; use Contracts\\{Subject as Entry, function noop, const FLAG}; /** @method static array<int, Entry> entries() */ class Registry {}', 0];
        yield 'parameter whitespace generic' => ['namespace App; use Contracts\\Subject as Entry; /** @param array<string, list<Entry>> $entries */ function consume($entries) {}', 0];
        yield 'template bound' => ['namespace App; use Contracts\\Subject as Entry; /** @template T of array<string, Entry> */ class Registry {}', 0];
        yield 'namespace relative type' => ['namespace Contracts; /** @return Subject */ function consume() {}', 0];
        yield 'explicit namespace relative type' => ['namespace Contracts; /** @return namespace\\Subject */ function consume() {}', 0];
        yield 'imported namespace prefix' => ['namespace App; use Contracts as Types; /** @return Types\\Subject */ function consume() {}', 0];
        yield 'imports do not consume a type alone' => ['namespace App; use Contracts\\Subject as Entry; class Registry {}', 1];
        yield 'aliases do not match substrings' => ['namespace App; use Contracts\\Subject as Entry; /** @return OtherEntry */ function consume() {}', 1];
        yield 'prose after type' => ['namespace App; use Contracts\\Subject as Entry; /** @return string Entry description */ function consume() {}', 1];
        yield 'optional callback argument' => ['namespace App; use Contracts\\Subject as Entry; /** @return callable(Entry=): void */ function consume() {}', 0];
        yield 'unnamed variadic callback argument' => ['namespace App; use Contracts\\Subject as Entry; /** @return callable(Entry ...): void */ function consume() {}', 0];
        yield 'reference before callback result' => ['namespace App; use Contracts\\Subject as Entry; /** @return callable(int &$count=): Entry */ function consume() {}', 0];
        yield 'callback argument name is not a type' => ['namespace App; use Contracts\\Subject as Entry; /** @return callable(int $Entry=): void */ function consume() {}', 1];
        yield 'invalid callback default' => ['namespace App; use Contracts\\Subject as Entry; /** @return callable(int=Entry): void */ function consume() {}', 1];
        yield 'constant owner' => ['namespace Contracts; /** @return value-of<Subject::MAP> */ function consume() {}', 0];
        yield 'aliased constant owner' => ['namespace App; use Contracts\Subject as Entry; /** @return array{id:Entry::ID} */ function consume() {}', 0];
        yield 'unfinished constant' => ['namespace Contracts; /** @return Subject:: */ function consume() {}', 1];
        yield 'constant name' => ['namespace Contracts; /** @return Other::Subject */ function consume() {}', 1];
        yield 'open shape value' => ['namespace Contracts; /** @return array{item: Subject, ...} */ function consume() {}', 0];
        yield 'nested open shape value' => ['namespace App; use Contracts\Subject as Entry; /** @return list<array{item?: Entry, ...}> */ function consume() {}', 0];
        yield 'typed additional values' => ['namespace Contracts; /** @return array{id: int, ...<string, Subject>} */ function consume() {}', 0];
        yield 'typed list remainder' => ['namespace Contracts; /** @return list{...<Subject>,} */ function consume() {}', 0];
        yield 'list remainder has no key type' => ['namespace Contracts; /** @return list{...<int, Subject>} */ function consume() {}', 1];
        yield 'incomplete remainder' => ['namespace Contracts; /** @return array{item: int, ...<Subject} */ function consume() {}', 1];
        yield 'nested sealed shapes' => ['namespace Contracts; /** @return '.str_repeat('array{item:', 16).'Subject'.str_repeat('}', 16).' */ function consume() {}', 0];
        yield 'open shape key is not a type' => ['namespace Contracts; /** @return array{Subject: int, ...} */ function consume() {}', 1];
        yield 'shape cannot continue after ellipsis' => ['namespace Contracts; /** @return array{item: Subject, ..., next: int} */ function consume() {}', 1];
        yield 'shape value without space' => ['namespace Contracts; /** @return array{id:Subject} */ function consume() {}', 0];
        yield 'array shape key is not a type' => ['namespace App; use Contracts\\Subject as Entry; /** @return array{Entry: string} */ function consume() {}', 1];
        yield 'type after long literal' => ['namespace Contracts; /** @return array{"'.str_repeat('a', 20000).'", Subject} */ function consume() {}', 0];
        yield 'literal generic argument is not a type' => ['namespace App; use Contracts\\Subject as Entry; /** @return array<string, "Entry"> */ function consume() {}', 1];
        yield 'unbalanced generic is not a type' => ['namespace App; use Contracts\\Subject as Entry; /** @return array<int, Entry */ function consume() {}', 1];
        yield 'dangling union is not a type' => ['namespace App; use Contracts\\Subject as Entry; /** @return Entry| */ function consume() {}', 1];
        yield 'default expression is not a type' => ['namespace App; use Contracts\\Subject as Entry; /** @method static void consume(string $entry = Entry::class) */ class Registry {}', 1];
        yield 'function import is not a class alias' => ['namespace App; use function Contracts\\Subject as Entry; /** @return Entry */ function consume() {}', 1];
        yield 'constant import is not a class alias' => ['namespace App; use const Contracts\\Subject as Entry; /** @return Entry */ function consume() {}', 1];
        yield 'another namespace cannot donate imports' => ['namespace A { use Contracts\\Subject as Entry; } namespace B { /** @return Entry */ function consume() {} }', 1];
        yield 'global class import' => ['use Contracts\\Subject as Entry; /** @return Entry */ function consume() {}', 0];
        yield 'reopened namespace has fresh imports' => ['namespace App { use Contracts\\Subject as Entry; } namespace App { /** @return Entry */ function consume() {} }', 1];
        yield 'later import is not earlier declaration context' => ['namespace App; /** @return Entry */ function consume() {} use Contracts\\Subject as Entry;', 1];
        yield 'template name shadows class alias' => ['namespace App; use Contracts\\Subject as Entry; /** @template Entry */ class Registry { /** @return Entry */ function entry() {} }', 1];
        yield 'nested named function has its own template scope' => ['namespace App; use Contracts\\Subject as Entry; /** @template Entry */ function outer() { /** @return Entry */ function inner() {} }', 0];
        yield 'nested function cannot inherit class aliases' => ['namespace App; use Contracts\\Subject as Entry; /** @phpstan-type Entry string */ class Box { function boot() { /** @return Entry */ function inner() {} } }', 0];
        yield 'nested function keeps its own template' => ['namespace App; use Contracts\\Subject as Entry; function outer() { /**
            * @template Entry
            * @return Entry
            */ function inner() {} }', 1];
        yield 'function template does not shadow sibling' => ['namespace App; use Contracts\\Subject as Entry; /** @template Entry */ function generic() {} /** @return Entry */ function concrete() {}', 0];
        yield 'template prose does not shadow an alias' => ['namespace App; use Contracts\\Subject as Entry; /** Mentions @template Entry for readers. */ class Registry { /** @return Entry */ function entry() {} }', 0];
        yield 'case insensitive class alias' => ['namespace App; use Contracts\\Subject as ENTRY; /** @return entry */ function consume() {}', 0];
        yield 'optional array shape key is not a type' => ['namespace App; use Contracts\\Subject as Entry; /** @return array{Entry?: string} */ function consume() {}', 1];
        yield 'array shape value is a type' => ['namespace App; use Contracts\\Subject as Entry; /** @return array{value: Entry} */ function consume() {}', 0];
        yield 'dangling spaced operator is not a type' => ['namespace App; use Contracts\\Subject as Entry; /** @return Entry | */ function consume() {}', 1];
        yield 'nested generic method parameters' => ['namespace App; use Contracts\\Subject as Entry; /** @method static void consume(array<int, list<Entry>> $entries) */ class Registry {}', 0];
        yield 'class string bound is a type' => ['namespace App; use Contracts\\Subject as Entry; /** @return class-string<Entry> */ function consume() {}', 0];
        yield 'class string has one bound' => ['namespace App; use Contracts\\Subject as Entry; /** @return class-string<int, Entry> */ function consume() {}', 1];
        yield 'class string does not accept array values' => ['namespace App; use Contracts\\Subject as Entry; /** @return class-string<array<Entry>> */ function consume() {}', 1];
        yield 'generic prose is not a type argument' => ['namespace App; use Contracts\\Subject as Entry; /** @return array<int, Entry description> */ function consume() {}', 1];
        yield 'misplaced property template cannot shadow an alias' => ['namespace App; use Contracts\\Subject as Entry; class Registry {
            /**
             * @template Entry
             * @var Entry
             */
            public $entry;
        }', 0];
        yield 'local type alias does not resolve as class import' => ['namespace App; use Contracts\\Subject as Entry; /** @phpstan-type Entry string */ class Registry { /** @return Entry */ function entry() {} }', 1];
        yield 'qualified alias does not hide a prefix' => ['namespace App; use Contracts\\Subject as Entry; /** @phpstan-import-type Text from External as Entry\\Other */ class Registry { /** @return Entry */ function entry() {} }', 0];
        yield 'renaming an imported type frees its original name' => ['namespace App; use Contracts\\Subject as Entry; /** @phpstan-import-type Entry from External as Text */ class Registry { /** @return Entry */ function entry() {} }', 0];
        yield 'broken rename does not bind the original name' => ['namespace App; use Contracts\\Subject as Entry; /** @psalm-import-type Entry from External as Bad-Name */ class Registry { /** @return Entry */ function entry() {} }', 0];
        yield 'unrenamed import binds its own name' => ['namespace App; use Contracts\\Subject as Entry; /** @psalm-import-type Entry from External */ class Registry { /** @return Entry */ function entry() {} }', 1];
        yield 'malformed template cannot hide a prefix' => ['namespace App; use Contracts\\Subject as Entry; /** @template Entry-Type */ class Registry { /** @return Entry */ function entry() {} }', 0];
        yield 'adjacent alias assignment binds its name' => ['namespace App; use Contracts\\Subject as Entry; /** @psalm-type Entry=string */ class Registry { /** @return Entry */ function entry() {} }', 1];
        yield 'imported type alias remains a different binding' => ['namespace App; use Contracts\\Subject as Entry; /** @phpstan-import-type Text from External as Entry */ class Registry { /** @return Entry */ function entry() {} }', 1];
        yield 'method reference parameter preserves its type' => ['namespace App; use Contracts\\Subject as Entry; /** @method static void consume(Entry &$entry) */ class Registry {}', 0];
        yield 'method variadic reference preserves its type' => ['namespace App; use Contracts\\Subject as Entry; /** @method static void consume(Entry &...$entries) */ class Registry {}', 0];
        yield 'parameter tag reference preserves its type' => ['namespace App; use Contracts\\Subject as Entry; /** @param Entry &$entry */ function consume(&$entry) {}', 0];
        yield 'variadic parameter name is not a type' => ['namespace App; use Contracts\\Subject as Entry; /** @method static void consume(...$Entry) */ class Registry {}', 1];
    }

    private function assertDocumentedConsumer(string $consumer, int $expected, string $selfReference): void
    {
        $root = sys_get_temp_dir().'/soda-mixin-contract-'.bin2hex(random_bytes(6));
        mkdir($root);
        $declarations = $root.'/Contracts.php';
        $delegation = $root.'/Delegation.php';
        file_put_contents($declarations, '<?php namespace Contracts;
            interface Subject { function run(); }
            interface Unused { function run(); }
            /** '.$selfReference.' */ interface Selfish { function run(); }');
        file_put_contents($delegation, '<?php '.$consumer);

        try {
            foreach ([[new NoRedundantLocalInterfaces], RuleCatalog::standard()] as $checks) {
                foreach ([[$declarations, $delegation], [$delegation, $declarations]] as $paths) {
                    $result = (new Runner)->check($paths, $checks);
                    $parse = $result->violations->filter(static fn ($row): bool => $row->rule === 'parse_error');
                    self::assertCount(0, $parse);
                    $findings = $result->violations->filter(static fn ($row): bool => $row->rule === 'no_redundant_local_interfaces')->values();
                    foreach (['Contracts\\Unused' => 3, 'Contracts\\Selfish' => 4] as $class => $line) {
                        $control = $findings->filter(static fn ($row): bool => $row->class === $class)->values();
                        self::assertCount(1, $control);
                        self::assertSame(['rule' => 'no_redundant_local_interfaces', 'file' => $declarations,
                            'method'             => null, 'class' => $class, 'line' => $line, 'value' => 1, 'threshold' => 0,
                            'message'            => $class.' has no explicit type consumer in the analyzed project. Declare external consumers in contracts; remove it only if it has no consumers.'], $control[0]->toArray());
                    }
                    self::assertCount($expected, $findings->filter(static fn ($row): bool => $row->class === 'Contracts\\Subject'));
                    self::assertCount($expected + 2, $findings);
                }
            }
        } finally {
            unlink($declarations);
            unlink($delegation);
            rmdir($root);
        }
    }

    public static function mixinConsumers(): iterable
    {
        yield 'class delegates its documented protocol' => ['/** @mixin \\Contracts\\Subject */ class Delegation {}', 0];
        yield 'trait declares its documented protocol' => ['/** @mixin \\Contracts\\Subject */ trait Delegation {}', 0];
        yield 'prose does not declare a mixin' => ['/** Describes \\Contracts\\Subject for readers. */ class Delegation {}', 1];
        yield 'relative qualified type cannot consume a different root type' => ['/** @mixin Foreign\\Contracts\\Subject */ class Delegation {}', 1];
        yield 'quoted class name is not a mixin object type' => ['/** @mixin \'\\Contracts\\Subject\' */ class Delegation {}', 1];
        yield 'function is not a mixin declaration owner' => ['/** @mixin \\Contracts\\Subject */ function delegate() {}', 1];
    }

    public static function methodConsumers(): iterable
    {
        yield 'Pennant facade declares a static return contract' => ['/** @method static \\Contracts\\Subject resolve() */ class Delegation {}', 0];
        yield 'instance return contract' => ['/** @method \\Contracts\\Subject resolve() */ class Delegation {}', 0];
        yield 'trait return contract' => ['/** @method static \\Contracts\\Subject resolve() */ trait Delegation {}', 0];
        yield 'parameter contract' => ['/** @method static void replace(\\Contracts\\Subject $subject) */ class Delegation {}', 0];
        yield 'optional argument inside a callback' => ['/** @method void replace(callable(\\Contracts\\Subject=): void $callback) */ class Delegation {}', 0];
        yield 'nested callback parameter contract' => ['/** @method static void replace(callable(\\Contracts\\Subject): void $callback) */ class Delegation {}', 0];
        yield 'second parameter after a default' => ['/** @method static void replace(string $text = "literal", ?\\Contracts\\Subject $subject = null) */ class Delegation {}', 0];
        yield 'return type does not consume a default expression' => ['/** @method static \\Contracts\\Subject resolve(string $type = \\Contracts\\Unused::class) */ class Delegation {}', 0];
        yield 'return type does not consume its description' => ['/** @method static \\Contracts\\Subject resolve() Describes \\Contracts\\Unused here. */ class Delegation {}', 0];
        yield 'description after implicit void' => ['/** @method lookup() see(\\Contracts\\Subject) */ class Delegation {}', 1];
        yield 'method name is not a return type' => ['use Contracts\\Subject; /** @method static Subject() see() */ class Delegation {}', 1];
        yield 'implicit void keeps parameter types' => ['/** @method lookup(\\Contracts\\Subject $entry) see() */ class Delegation {}', 0];
        yield 'closure method without return' => ['/** @method closure(\\Contracts\\Subject $entry) */ class Delegation {}', 0];
        yield 'callable return keeps parameter types' => ['/** @method callable(\\Contracts\\Subject): void lookup() */ class Delegation {}', 0];
        yield 'return description is not a signature type' => ['/** @method static void resolve() Describes \\Contracts\\Subject here. */ class Delegation {}', 1];
        yield 'quoted default is not a parameter type' => ['/** @method static void resolve(string $type = "\\Contracts\\Subject") */ class Delegation {}', 1];
        yield 'computed default is not a parameter type' => ['/** @method static void resolve(string $type = \\Contracts\\Subject::class) */ class Delegation {}', 1];
        yield 'interpolated default punctuation is not a parameter boundary' => ['/** @method static void resolve(string $text = ",{$provider->value(\\Contracts\\Subject::class)}") */ class Delegation {}', 1];
        yield 'parameter after interpolation remains a type' => ['/** @method static void resolve(string $text = "${label}", \\Contracts\\Subject $subject) */ class Delegation {}', 0];
        yield 'relative return suffix is not the qualified contract' => ['/** @method static Foreign\\Contracts\\Subject resolve() */ class Delegation {}', 1];
        yield 'quoted return is not a type contract' => ['/** @method static "\\Contracts\\Subject" resolve() */ class Delegation {}', 1];
        yield 'missing parameter close is not a signature' => ['/** @method static \\Contracts\\Subject resolve( */ class Delegation {}', 1];
        yield 'function tag is misplaced' => ['/** @method static \\Contracts\\Subject resolve() */ function delegate() {}', 1];
        yield 'native method tag is misplaced' => ['class Delegation { /** @method static \\Contracts\\Subject resolve() */ function delegate() {} }', 1];
        yield 'native parameter type remains a consumer' => ['function delegate(\\Contracts\\Subject $subject) {}', 0];
    }
}
