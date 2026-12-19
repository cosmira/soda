<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\AstFacts;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\LogicalLineMap;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Rules\Usage\NoUnusedMethods;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ProjectMethodUsageTest extends TestCase
{
    #[DataProvider('projects')]
    public function testScopedCallsAcrossFiles(array $sources, array $expected): void
    {
        $selective = $this->project($sources, ['methodUsage']);
        $full = $this->project($sources, null);
        $rule = new NoUnusedMethods;
        $actual = array_map(static fn ($hit) => $hit->class.'::'.$hit->method, [...$rule->checkProject($selective)]);
        sort($actual);
        sort($expected);
        self::assertSame($expected, $actual);
        self::assertEquals([...$rule->checkProject($full)], [...$rule->checkProject($selective)]);
        self::assertSame($actual, array_map(static fn ($hit) => $hit->class.'::'.$hit->method, $this->sorted($rule, $selective)));
    }

    private function sorted(NoUnusedMethods $rule, ProjectFacts $project): array
    {
        $hits = [...$rule->checkProject($project)];
        usort($hits, static fn ($left, $right) => ($left->class.'::'.$left->method) <=> ($right->class.'::'.$right->method));

        return $hits;
    }

    public static function projects(): iterable
    {
        foreach (['?self', 'self|null', 'null|Owner'] as $type) {
            yield 'nullable receiver '.$type => [
                ['class Owner { private function save() {} function run('.$type.' $item) { $item?->save(); } }'], [],
            ];
        }
        yield 'cloned receivers retain their method identity' => [[
            'class Foreign { public function untouched() {} }',
            'class Owner {
                public function run(Foreign $other): void {
                    $copy = clone $this;
                    $copy->save();
                    (clone $this)->direct();
                    (clone $other)->untouched();
                    call_user_func([(clone $this), "callback"]);
                }

                private function save() {}
                private function direct() {}
                private function callback() {}
                private function untouched() {}
            }',
        ], ['Owner::untouched']];
        yield 'getter calls a private method' => [
            ['class Owner { public string $text { get => $this->load(); } private function load(): string { return ""; } private function dead() {} }'],
            ['Owner::dead'],
        ];
        yield 'trait getter uses the consuming scope' => [
            ['trait ReadsText { public string $text { get { return self::load(); } } }',
                'class Owner { use ReadsText; private static function load(): string { return ""; } }',
                'class Other { private static function load(): string { return ""; } }'],
            ['Other::load'],
        ];
        yield 'promoted setter calls a trait method' => [
            ['trait Cleaner { private function clean($value) { return trim($value); } }',
                'class Owner { use Cleaner; function __construct(public string $text { set => $this->clean($value); }) {} }'],
            [],
        ];
        yield 'implicit setter input inherits the property type' => [
            ['class Owner { public self $next { set => $value->copy(); } private function copy(): self { return clone $this; } }'],
            [],
        ];
        yield 'explicit setter parameter has its own type' => [
            ['class Owner { public self $next { set(self $item) { $this->next = $item->copy(); } } private function copy(): self { return clone $this; } }'],
            [],
        ];
        yield 'block setter calls a private method' => [
            ['class Owner { public string $text { set(string $input) { $this->text = $this->clean($input); } } private function clean($input) { return trim($input); } }'],
            [],
        ];
        yield 'owner calls separate concern' => [
            ['namespace App; trait Concern { private function save() {} }', 'namespace App; class Owner { use Concern; public function run() { $this->SAVE(); } }'], [],
        ];
        yield 'concern calls owner' => [
            ['namespace App; trait Concern { public function run() { $this->save(); } }', 'namespace App; class Owner { use Concern; private function save() {} }'], [],
        ];
        yield 'nested concern' => [
            ['namespace App; trait Inner { private function save() {} }', 'namespace App; trait Outer { use Inner; public function run() { $this->save(); } }', 'namespace App; class Owner { use Outer; }'], [],
        ];
        $diamond = ['trait Shared { private function save() {} }', 'trait A { use Shared; }', 'trait B { use Shared; }'];
        yield 'shared body reported once' => [[...$diamond, 'class Owner { use A, B; }'], ['Shared::save']];
        yield 'separate imports preserve owner candidates' => [[...$diamond, 'class Owner { use A; use B; private function extra() {} }'], ['Shared::save', 'Owner::extra']];
        yield 'qualified alias reaches the shared body' => [[...$diamond, 'class Owner { use A, B { A::save as store; } function run() { $this->store(); } private function extra() {} }'], ['Owner::extra']];
        yield 'unused alias reports original spelling' => [['trait T { private function Save() {} }', 'class Owner { use T { Save as store; } }'], ['T::Save']];
        yield 'public alias survives later private alias' => [['trait T { private function save() {} }', 'class Owner { use T { save as public store; save as private backup; } }'], []];
        yield 'same line does not merge unrelated declarations' => [['class A { private function save() {} function run() { $this->save(); } } class B { private function save() {} }'], ['B::save']];
        yield 'overridden body can dispatch to child' => [['class Base { function run() { $this->save(); } }', 'class Child extends Base { function run() { parent::run(); } protected function save() {} }'], []];
        yield 'abstract requirement keeps concrete trait body' => [['trait Requirement { abstract protected function send(); }', 'trait Delivery { protected function send() { $this->save(); } }', 'class Owner { use Requirement, Delivery; private function save() {} private function extra() {} }'], ['Owner::extra']];
        yield 'unbound protected trait receiver stays isolated' => [['trait T { protected static function save() {} }', 'class Owner { function run() { T::save(); } private function extra() {} }'], ['Owner::extra']];
        yield 'one violation at trait origin' => [
            ['trait Concern { private function save() {} }', 'class First { use Concern; }', 'class Second { use Concern; }'], ['Concern::save'],
        ];
        yield 'unused unconsumed trait excluded' => [['trait Concern { private function save() {} }'], []];
        yield 'one consumer uses shared concern' => [
            ['trait Concern { private function save() {} }', 'class First { use Concern; }', 'class Second { use Concern; public function run() { $this->save(); } }'], [],
        ];
        yield 'foreign method does not use local' => [['class Owner { private function save() {} public function run($other) { $other->save(); } }'], ['Owner::save']];
        yield 'foreign dynamic stays local' => [['class Owner { private function save() {} public function run($other, $method) { $other->$method(); } }'], ['Owner::save']];
        yield 'dynamic owner uncertainty isolated' => [
            ['class Owner { private function save() {} public function run($method) { $this->$method(); } }', 'class Other { private function save() {} }'], ['Other::save'],
        ];
        yield 'dynamic trait consumer affects origin only' => [
            ['trait Concern { private function save() {} }', 'class Owner { use Concern; public function run($method) { $this->$method(); } }', 'class Other { private function save() {} }'], ['Other::save'],
        ];
        yield 'qualified trait import' => [
            ['namespace One; trait Concern { private function save() {} }', 'namespace Two; trait Concern { private function save() {} }', 'namespace App; use One\Concern as First; class Owner { use First; public function run() { $this->save(); } }', 'namespace Two; class Owner { use Concern; }'], ['Two\Concern::save'],
        ];
        yield 'sibling call keeps protected implementation and access declaration' => [[
            'class Base { protected function save() {} }',
            'class Caller extends Base { public function run(Target $target) { $target->save(); } }',
            'class Middle extends Base {}',
            'class Target extends Middle { protected function save() {} protected function extra() {} }',
        ], ['Target::extra']];
        yield 'siblings cannot access a new protected method' => [[
            'class Base { private function save() {} }',
            'class Caller extends Base { public function run(Target $target) { $target->save(); } }',
            'class Target extends Base { protected function save() {} }',
        ], ['Base::save', 'Target::save']];
        yield 'inherited protected invocation' => [
            ['namespace App; class Base { protected function save() {} }', 'namespace App; class Middle extends Base {}', 'namespace App; class Child extends Middle { public function run() { $this->SAVE(); } }'], [],
        ];
        foreach (['$child->save()', '$child?->save()', '$child->save(...)', '[$child, "save"]()', '(new Child)->save()', '$alias = $child; $alias->save()', '$alias = $child; return fn () => $alias->save()'] as $call) {
            yield 'lexical private on descendant '.$call => [[
                'class Base { private function save() {} function run(Child $child) { '.$call.'; } }',
                'class Child extends Base { protected function save() {} }',
            ], ['Child::save']];
        }
        foreach (['Child::save()', '$child::save()', '$alias = $child; $alias::save()', '[Child::class, "save"]()'] as $call) {
            yield 'explicit child scope '.$call => [[
                'class Base { private static function save() {} function run(Child $child) { '.$call.'; } }',
                'class Child extends Base { protected static function save() {} }',
            ], ['Base::save']];
        }
        yield 'lexical private trait on grandchild' => [[
            'trait Concern { private function save() {} }',
            'class Base { use Concern; function run(Child $child) { $child->save(); } }',
            'class Middle extends Base {}',
            'class Child extends Middle { protected function save() {} }',
        ], ['Child::save']];
        yield 'unrelated receiver cannot use lexical private' => [[
            'class Base { private function save() {} function run(Other $other) { $other->save(); } }',
            'class Other { public function save() {} }',
        ], ['Base::save']];
        yield 'static call on this selects child override' => [[
            'class Base { private static function save() {} function run() { $this::save(); } }',
            'class Child extends Base { protected static function save() {} }',
        ], []];
        yield 'private names have lexical identity' => [
            ['class Base { private function save() {} public function run() { $this->save(); } }', 'class Child extends Base { private function save() {} }'], ['Child::save'],
        ];
        yield 'child cannot call parent private' => [
            ['class Base { private function save() {} }', 'class Child extends Base { public function run() { $this->save(); } }'], ['Base::save'],
        ];
        yield 'parent bypasses override' => [
            ['class Base { protected static function save() {} }', 'class Child extends Base { protected static function save() {} public function run() { parent::save(); } }'], ['Child::save'],
        ];
        yield 'self stays lexical' => [
            ['class Base { protected static function save() {} public function run() { self::save(); } }', 'class Child extends Base { protected static function save() {} }'], ['Child::save'],
        ];
        yield 'static considers configured descendants' => [
            ['class Base { protected static function save() {} public function run() { static::save(); } }', 'class Child extends Base { protected static function save() {} }'], [],
        ];
        yield 'abstract ancestor contract cross file' => [
            ['namespace App; abstract class Base { abstract protected function save(); }', 'namespace App; class Child extends Base { protected function SAVE() {} }'], [],
        ];
        yield 'nested interface contract' => [
            ['interface Root { public function save(); }', 'interface Contract extends Root {}', 'class Owner implements Contract { protected function save() {} }'], [],
        ];
        yield 'alias uses source declaration' => [
            ['trait Concern { private function save() {} }', 'class Owner { use Concern { save as store; } public function run() { $this->store(); } }'], [],
        ];
        yield 'final modifier preserves private visibility' => [
            ['trait Concern { private function save() {} }', 'class Owner { use Concern { save as final; } }'], ['Concern::save'],
        ];
        yield 'final alias preserves private visibility' => [
            ['trait Concern { private function save() {} }', 'class Owner { use Concern { save as final store; } }'], ['Concern::save'],
        ];
        yield 'public alias is exposed' => [
            ['trait Concern { private function save() {} }', 'class Owner { use Concern { save as public store; } }'], [],
        ];
        yield 'conflict selection and excluded alias' => [
            ['trait First { private function save() {} }', 'trait Second { private function save() {} }', 'class Owner { use First, Second { First::save insteadof Second; Second::save as backup; } public function run() { $this->save(); $this->backup(); } }'], [],
        ];
        yield 'unresolved trait isolated' => [
            ['class Owner { use Missing; private function save() {} }', 'class Other { private function save() {} }'], ['Other::save'],
        ];
        yield 'cycle terminates conservatively' => [
            ['trait First { use Second; private function save() {} }', 'trait Second { use First; }', 'class Owner { use First; private function work() {} }'], [],
        ];
        yield 'closure retains this and static closure does not' => [
            ['class Owner { private function save() {} public function run() { return fn () => $this->save(); } }'], [],
        ];
        yield 'nested class cannot use owner method' => [
            ['class Owner { private function save() {} public function run() { return new class { public function run() { $this->save(); } }; } }'], ['Owner::save'],
        ];
        yield 'named nested function has no this' => [
            ['class Owner { private function save() {} public function run() { function nested() { $this->save(); } } }'], ['Owner::save'],
        ];
        yield 'class implementation resolves trait conflict' => [
            ['trait First { private function save() {} }', 'trait Second { private function save() {} }', 'class Owner { use First, Second; private function save() {} }'], ['Owner::save'],
        ];
        yield 'trait visibility adjustment does not expose private alias' => [
            ['trait Concern { private function save() {} }', 'class Owner { use Concern { save as protected; } }', 'class Child extends Owner { public function run() { $this->save(); } }'], [],
        ];
        yield 'unresolved alias isolated' => [
            ['trait Concern { private function save() {} }', 'class Owner { use Concern { missing as alias; } private function work() {} }', 'class Other { private function save() {} }'], ['Other::save'],
        ];
        yield 'local override attribute is not a native contract' => [
            ['namespace App; class Owner { #[Override] protected function save() {} }'], ['App\Owner::save'],
        ];
        yield 'imported override attribute names' => [
            ['namespace App; use Vendor\Metadata\Override; use Override as Native;
              class Owner { #[Override] protected function save() {} #[Native] protected function load() {} }'], ['App\Owner::save'],
        ];
        yield 'case insensitive external override and magic names' => [
            ['class Owner { #[\Override] protected function save() {} private function __TOSTRING() {} }'], [],
        ];
        yield 'concrete ancestor is not a contract' => [
            ['class Base { protected function save() {} }', 'class Owner extends Base { protected function save() {} }'], ['Base::save', 'Owner::save'],
        ];
        yield 'unrelated interface does not exempt method' => [
            ['interface Contract { public function run(); }', 'class Owner implements Contract { protected function save() {} }'], ['Owner::save'],
        ];
        yield 'class cycle stays conservative' => [
            ['class Owner extends Other { private function save() {} }', 'class Other extends Owner {}'], [],
        ];
        yield 'self inheritance terminates' => [['class Owner extends Owner { private function save() {} }'], []];
        yield 'unresolved parent remains local' => [
            ['class Owner extends Missing { protected function save() {} }', 'class Other { private function save() {} }'], ['Other::save'],
        ];
        yield 'duplicate types stay conservative' => [
            ['class Owner { private function save() {} }', 'class Owner { private function work() {} }'], [],
        ];
        yield 'nested arrow cannot restore this' => [['class Owner { private function save() {} function run() { return static function () { return fn () => [$this, "save"]; }; } }'], ['Owner::save']];
        yield 'closure in static method has no this' => [['class Owner { private function save() {} static function run() { return function () { $this->save(); }; } }'], ['Owner::save']];
        yield 'nested closure retains this' => [['class Owner { private function save() {} function run() { return fn () => function () { $this->save(); }; } }'], []];
        yield 'static closure cannot call this' => [['class Owner { private function save() {} public function run() { return static fn () => $this->save(); } }'], ['Owner::save']];
        yield 'static closure preserves self' => [['class Owner { private static function save() {} public function run() { return static fn () => self::save(); } }'], []];
        yield 'new known receiver in own scope' => [['class Owner { private function save() {} public function run() { (new Owner)->save(); } }'], []];
        yield 'fluent receiver keeps uncertainty local' => [
            ['class Owner { private function save() {} public function run() { $this->fluent()->save(); } }', 'class Other { private function save() {} }'], ['Other::save'],
        ];
        foreach (['=', '=&', '??='] as $operator) {
            yield 'direct alias calls '.$operator => [[
                'class Owner { private function save() {} private function load() {} private function dead() {} function run(self $item) { $alias '.$operator.' $item; $alias->save(); $alias?->load(); } }',
            ], ['Owner::dead']];
        }
        foreach (['function ($alias) { $alias->dead(); }', 'fn ($alias) => $alias->dead()', 'function () { $alias = new Other; $alias->dead(); }'] as $shadow) {
            yield 'local alias shadow '.$shadow => [[
                'class Owner { private function save() {} private function dead() {} function run() { $alias = $this; $alias->save(); return '.$shadow.'; } }',
            ], ['Owner::dead']];
        }
        foreach (['function () use ($alias) { $alias->load(); }', 'fn () => $alias->load()'] as $capture) {
            yield 'local alias capture '.$capture => [[
                'class Owner { private function save() {} private function load() {} private function dead() {} function run() { $alias = $this; $alias->save(); return '.$capture.'; } }',
            ], ['Owner::dead']];
        }
        yield 'reference capture can export a new receiver' => [[
            'class Owner { private function save() {} private function load() {} function run() { $f = function () use (&$alias) { $alias = $this; $alias->load(); }; $f(); $alias->save(); } }',
        ], []];
        yield 'nested assignment exposes the receiver' => [['class Owner { private function save() {} function run() { consume($alias = $this); $alias->run(); } }'], []];
        yield 'escaping alias stays uncertain' => [['class Owner { private function save() {} function run() { $alias = $this; $alias->run(); consume($alias); } }'], []];
        foreach (['$alias->{"SAVE"}()', '$alias?->{"save"}()', '$alias->{"save"}(...)', 'fn () => $alias->{"save"}()', 'function () use ($alias) { $alias->{"save"}(); }'] as $call) {
            yield 'quoted alias '.$call => [[
                'class Owner { private function save() {} private function dead() {} function run() { $alias = $this; return '.$call.'; } }',
            ], ['Owner::dead']];
        }
        yield 'quoted alias static call' => [[
            'class Owner { private static function save() {} private static function dead() {} function run() { $alias = self::class; $alias::{"save"}(); } }',
        ], ['Owner::dead']];
        yield 'dynamic alias call stays uncertain' => [['class Owner { private function save() {} function run($method) { $alias = $this; $alias->$method(); } }'], []];
        yield 'coalescing assignment can pass a receiver' => [['class Owner { private function save() {} function run(self $item) { $alias ??= $item; $alias->save(); } }'], []];
        yield 'concatenation cannot pass a receiver' => [['class Owner { private function save() {} function __toString() { return ""; } function run(self $item) { $text = ""; $text .= $item; } }'], ['Owner::save']];
        yield 'reference to typed receiver keeps call' => [['class Owner { private function save() {} function run(self $item) { $alias =& $item; $alias->save(); } }'], []];
        yield 'reference to foreign receiver stays separate' => [['class Owner { private function save() {} function run(Other $item) { $alias =& $item; $alias->save(); } }'], ['Owner::save']];
        yield 'alias of this is uncertain' => [['class Owner { private function save() {} public function run() { $alias = $this; $alias->save(); } }'], []];
        yield 'local receiver does not capture method parameter' => [['class Owner { private function save() {} function run(self $item) { return function () { $item = new Foreign; $item->save(); }; } }'], ['Owner::save']];
        yield 'explicit capture keeps receiver' => [['class Owner { private function save() {} function run(self $item) { return static function () use ($item) { $item->save(); }; } }'], []];
        yield 'arrow keeps receiver' => [['class Owner { private function save() {} function run(self $item) { return static fn () => $item->save(); } }'], []];
        yield 'arrow only inherits immediate scope' => [['class Owner { private function save() {} function run(self $item) { return function () { $item = new Foreign; return fn () => $item->save(); }; } }'], ['Owner::save']];
        yield 'typed closure receiver preserves private call' => [['class Owner { private function save() {} public function run() { return static fn (self $item) => $item->save(); } }'], []];
        yield 'typed method receiver preserves private call' => [['class Owner { private function save() {} public function run(self $other) { $other->save(); } }'], []];
        yield 'foreign typed receiver stays foreign' => [['class Owner { private function save() {} public function run(Foreign $other) { $other->save(); } }'], ['Owner::save']];
        yield 'untyped closure parameter shadows typed receiver' => [['class Owner { private function save() {} public function run(self $other) { return function ($other) { $other->save(); }; } }'], ['Owner::save']];
        yield 'class literal factory retains local uncertainty' => [['class Owner { private function save() {} public static function run($factory) { $result = $factory->create(self::class); $result->save(); } }', 'class Foreign { private function save() {} }'], ['Foreign::save']];
        yield 'fresh instance alias retains local uncertainty' => [['class Owner { private function save() {} public function run() { $result = new self; $result->save(); } }'], []];
        foreach (['call_user_func_array', 'forward_static_call_array'] as $function) {
            yield $function.' named callback' => [[
                'class Owner { private static function save() {} public static function run() { '.$function.'(args: [], callback: "Owner::save"); } }',
            ], []];
        }
        yield 'named callback after unpacking' => [[
            'class Owner { private static function save() {} public static function run() { call_user_func_array(...["args" => []], callback: "Owner::save"); } }',
        ], []];
        yield 'named data is not the callback' => [[
            'class Owner {
                private static function save($value) {}
                private static function dead() {}
                public static function run() { call_user_func(value: "Owner::dead", callback: "Owner::save"); }
            }',
        ], ['Owner::dead']];
        foreach (['[false => $this, true => "save"]', '[1.0 => "save", 0.0 => $this]', '[$this, "old", true => "save"]'] as $callback) {
            yield $callback => [['class Owner { private function save() {} private function old() {} function run() { return '.$callback.'; } }'], ['Owner::old']];
        }
        foreach (['1', '1.0', 'false', 'null', '[]'] as $data) {
            yield 'non-string callback slot '.$data => [['class Owner { private function save() {} function run() { return [$this, '.$data.']; } }'], ['Owner::save']];
        }
        yield 'reversed callback' => [['class Owner { private function save() {} public function run() { return [1 => "save", 0 => $this]; } }'], []];
        yield 'numeric string callback' => [['class Owner { private function save() {} public function run() { return ["0" => $this, "save"]; } }'], []];
        yield 'extra data after the method' => [['class Owner { private function save() {} function run() { return [$this, "save", 2]; } }'], ['Owner::save']];
        yield 'implicit key after one' => [['class Owner { private function save() {} public function run() { return [1 => $this, "save"]; } }'], ['Owner::save']];
        yield 'named data' => [['class Owner { private function save() {} public function run() { return ["owner" => $this, "method" => "save"]; } }'], ['Owner::save']];
        yield 'overwritten receiver' => [['class Owner { private function save() {} public function run() { return [0 => $this, 0 => "save"]; } }'], ['Owner::save']];
        yield 'overwritten method' => [['class Owner { private function save() {} private function send() {} public function run() { return [$this, "save", 1 => "send"]; } }'], ['Owner::save']];
        yield 'foreign callback does not use local method' => [['class Owner { private function save() {} public function run($other) { return [$other, "save"]; } }'], ['Owner::save']];
        yield 'dynamic foreign callback does not suppress owner' => [['class Owner { private function save() {} public function run($other, $method) { return [$other, $method]; } }'], ['Owner::save']];
        yield 'enum retains candidate categories' => [['enum Status { case Pending; private function save() {} }'], []];
        yield 'anonymous class has own method scope' => [['class Owner { public function run() { return new class { private function save() {} public function run() { $this->save(); } }; } }'], []];
        foreach (['$this->save(...)', '$this?->save()', 'self::save(...)', '[$this, "SAVE"]', '[self::class, "save"]', 'call_user_func_array([$this, "save"], [])', '[$this, $method]', 'call_user_func("Owner::save")', 'static::$method()'] as $call) {
            yield $call => [['class Owner { private function save() {} public function run() { return '.$call.'; } }'], []];
        }
    }

    public function testLocationsAndIgnoreConfigurationSurviveProjectTransition(): void
    {
        $project = $this->project(['namespace Domain; trait Concern { private function Save() {} }', 'namespace Domain; class Owner { use Concern; private function setUP() {} }'], ['methodUsage']);
        [$hit] = [...(new NoUnusedMethods)->checkProject($project)];
        self::assertSame('source0.php', $hit->file);
        self::assertSame(1, $hit->line);
        self::assertSame('Domain\\Concern', $hit->class);
        self::assertSame('Save', $hit->method);
        self::assertSame([], [...(new NoUnusedMethods(ignore: ['SAVE']))->checkProject($project)]);
    }

    public function testProjectFactsReleaseAstAndContainOnlyScalarsAndArrays(): void
    {
        $source = '<?php class Owner { private function save() {} }';
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse($source);
        $reference = \WeakReference::create($nodes[0]);
        $metrics = AstFacts::collect($nodes, LogicalLineMap::fromSource($source), ['methodUsage']);
        $file = new FileFacts('owner.php', $source, $nodes, $metrics);
        $project = new ProjectFacts;
        $project->add($file);
        unset($nodes, $file, $metrics);
        gc_collect_cycles();
        self::assertNull($reference->get());
        array_walk_recursive($project->files, static function ($value): void {
            self::assertFalse(is_object($value));
        });
        self::assertCount(1, [...(new NoUnusedMethods)->checkProject($project)]);
    }

    private function project(array $sources, ?array $required): ProjectFacts
    {
        $project = new ProjectFacts;
        foreach ($sources as $index => $source) {
            $source = '<?php '.$source;
            $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse($source);
            $metrics = AstFacts::collect($nodes, LogicalLineMap::fromSource($source), $required);
            $file = new FileFacts('source'.$index.'.php', $source, $nodes, $metrics);
            $project->add($file);
        }

        return $project;
    }
}
