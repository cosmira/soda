<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\FactCollector;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Analysis\Usage\ParameterInputFacts;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Usage\NoUnusedParameters;
use Cosmira\Soda\Tests\ParsesPhpSnippets;
use PhpParser\Node\ArgPlaceholder;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NoUnusedParametersTest extends TestCase
{
    use ParsesPhpSnippets;

    public function testPositionalShiftWarningOnlyPrecedesAnotherParameter(): void
    {
        $findings = $this->findings('<?php
            function send($unused, $message, $extra) { echo $message; }
            class Job { public function run($ignored, ...$args) { return $args; } }
        ');

        self::assertCount(3, $findings);
        self::assertStringContainsString('shifts later positional arguments', $findings[0]->message);
        self::assertStringNotContainsString('shifts', $findings[1]->message);
        self::assertStringContainsString('shifts later positional arguments', $findings[2]->message);
    }

    #[TestWith(['compact("unused")'])]
    #[TestWith(['get_defined_vars()'])]
    #[TestWith(['func_get_arg(0)'])]
    #[TestWith(['func_get_args()'])]
    public function testOnlyNativeCallsCanReadTheCallerScope(string $call): void
    {
        $source = '<?php namespace App { function run($unused) { return %s; } }
            namespace App {
                function compact(...$names) { return $names; }
                function get_defined_vars() { return []; }
                function func_get_arg($index) { return $index; }
                function func_get_args() { return []; }
            }';

        self::assertCount(1, $this->findings(sprintf($source, $call)));
        self::assertSame([], $this->findings(sprintf($source, '\\'.$call)));
    }

    public function testDirectCheckLeavesTheCallNameForOtherRules(): void
    {
        $source = '<?php namespace App; function run($unused) { return compact("unused"); } function compact(...$names) { return $names; }';
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse($source);
        $nodes = (new NodeTraverser(new NameResolver, new ParentConnectingVisitor))->traverse($nodes);
        $file = new FileFacts('/project/input.php', $source, $nodes, []);
        $call = $nodes[0]->stmts[0]->stmts[0]->expr;
        $name = $call->name;

        self::assertCount(1, iterator_to_array((new NoUnusedParameters)->checkFile($file)));
        self::assertSame($name, $call->name);
    }

    public function testMethodWithoutParentLinksRetainsItsLocalName(): void
    {
        $nodes = $this->parseSnippet('class Job { public function run($unused) {} }');
        $inputs = ParameterInputFacts::collect((new NodeTraverser(new NameResolver))->traverse($nodes));

        self::assertSame(['::run'], array_column($inputs, 'identity'));
        self::assertNull($inputs[0]['contractClass']);
    }

    public function testPositionsFollowDeclarationOrderAfterRemovingAParameter(): void
    {
        [$function] = $this->parseSnippet('function render($removed, $title, $extra) { return $title; }');
        self::assertInstanceOf(Function_::class, $function);
        unset($function->params[0]);

        $inputs = ParameterInputFacts::collect((new NodeTraverser(new NameResolver))->traverse([$function]));

        self::assertSame(['extra' => 1], array_column($inputs, 'position', 'name'));
    }

    #[TestWith(['return func_get_arg(2);', ['first']])]
    #[TestWith(['return func_get_arg(0);', ['rest']])]
    #[TestWith(['$rest = []; return func_get_arg(2);', ['first']])]
    #[TestWith(['$rest = []; return func_get_args();', []])]
    #[TestWith(['$rest = []; return get_defined_vars();', ['rest']])]
    #[TestWith(['return function () { return func_get_arg(2); };', ['first', 'rest']])]
    public function testVariadicArgumentReads(string $body, array $expected): void
    {
        $findings = $this->findings('<?php function run($first, ...$rest) { '.$body.' }');
        self::assertCount(count($expected), $findings);
        foreach ($expected as $index => $name) {
            self::assertStringContainsString('Parameter $'.$name.' ', $findings[$index]->message);
        }
    }

    #[TestWith(['$other, $input', []])]
    #[TestWith(['$other = null, $input = null', ['Base']])]
    public function testOverridePreservesRequiredAndReadInputs(string $parameters, array $expected): void
    {
        $findings = $this->findings('<?php
            class Base { function run($other, $input) {} }
            class Child extends Base { function run('.$parameters.') { return compact($input = "other"); } }
        ');

        self::assertSame($expected, array_column($findings, 'class'));
        foreach ($findings as $finding) {
            self::assertStringContainsString('$input', $finding->message);
        }
    }

    public function testOverrideReadsTheInputBeforeTheLoopUpdate(): void
    {
        $findings = $this->findings('<?php
            class Base { function run($input = null) {} }
            class Child extends Base {
                function run($input = null) { for (; ready(); $input = 1) { consume($input); } }
            }
        ');

        self::assertSame([], $findings);
    }

    public function testVariadicOverrideReadsOnlyTheParentPositionsItCaptures(): void
    {
        $findings = $this->findings('<?php
            class Base { function run($first, $second, $third, ...$rest) {} }
            class Child extends Base { function run($first = null, ...$args) { return $args; } }
        ');

        self::assertCount(1, $findings);
        self::assertStringContainsString('$first', $findings[0]->message);
    }

    public function testOverrideReadingLaterPositionUsesVariadicInput(): void
    {
        $findings = $this->findings('<?php
            class Base { public function run(...$args) { return null; } }
            class Child extends Base { public function run($first = null, ...$rest) { return $rest; } }
            class Other { public function run($unused = null) { return null; } }
            class Derived extends Other { public function run($first = null, ...$rest) { return $rest; } }
        ');
        self::assertCount(1, $findings);
        self::assertSame('Other', $findings[0]->class);
    }

    public function testListenerRegistrationUsesOnlyTheFirstInferredEventType(): void
    {
        $findings = $this->findings('<?php
            use Illuminate\Support\Facades\Event;
            Event::listen(fn (Received|Sent $event) => flush());
            Event::listen(function (?Received $event) { flush(); });
            Event::listen(fn (Received|string $event, $extra = null) => flush());
            Event::listen(Received::class, fn (Received|Sent $explicit) => flush());
            Event::listen(fn (int|string $scalar) => flush());
            Event::listen(fn (Received ...$events) => flush());
            Event::listen(fn (Received&Tracked $intersection) => flush());
            Event::listen(fn ((Received&Tracked)|Sent $onlySent) => flush());
            Event::listen(fn ($untyped) => flush());
        ');

        self::assertCount(6, $findings);
        self::assertStringContainsString('$extra', $findings[0]->message);
        self::assertStringContainsString('$explicit', $findings[1]->message);
        self::assertStringContainsString('$scalar', $findings[2]->message);
        self::assertStringContainsString('$events', $findings[3]->message);
        self::assertStringContainsString('$intersection', $findings[4]->message);
        self::assertStringContainsString('$untyped', $findings[5]->message);
    }

    public function testOnlyTheEventsArgumentSuppliesAnInferredEventType(): void
    {
        $findings = $this->findings('<?php
            use Illuminate\Support\Facades\Event;
            Event::listen(events: fn (Received $event) => flush());
            Event::{"LISTEN"}(events: fn (Received $typed) => flush());
            Event::listen(listener: fn (Received $explicit) => flush());
        ');

        self::assertCount(1, $findings);
        self::assertStringContainsString('$explicit', $findings[0]->message);
    }

    #[TestWith(['fn () => $bus->listen(fn (Received $event) => flush())', 0])]
    #[TestWith(['function () use ($bus) { $bus->listen(fn (Received $event) => flush()); }', 0])]
    #[TestWith(['fn () => fn () => $bus->listen(fn (Received $event) => flush())', 0])]
    #[TestWith(['fn () => ($bus = otherBus()) && $bus->listen(fn (Received $event) => flush())', 1])]
    #[TestWith(['fn () => function () use (&$bus) { $bus->listen(fn (Received $event) => flush()); }', 1])]
    #[TestWith(['fn ($bus) => $bus->listen(fn (Received $event) => flush())', 1])]
    #[TestWith(['function () use (&$bus) { $bus->listen(fn (Received $event) => flush()); }', 1])]
    #[TestWith(['function () use ($bus) { $bus = otherBus(); $bus->listen(fn (Received $event) => flush()); }', 1])]
    #[TestWith(['fn () => $bus->listen(fn (Received $event) => flush())', 1, '$bus = otherBus();'])]
    public function testListenerUsesTheDispatcherBindingAtCapture(string $callback, int $expected, string $before = ''): void
    {
        $findings = $this->findings('<?php
            use Illuminate\Contracts\Events\Dispatcher;
            function boot(Dispatcher $bus) { '.$before.' return '.$callback.'; }
        ');

        self::assertCount($expected, array_filter($findings, static fn ($finding) => str_contains($finding->message, '$event')));
    }

    public function testOnlyLaravelDispatchersInferEventsFromTheirListeners(): void
    {
        $findings = $this->findings('<?php
            use Illuminate\Foundation\Application;
            use Illuminate\Contracts\Events\Dispatcher;
            function boot(Application $app, Dispatcher $bus, array $other) {
                $app["events"]->listen(fn (Received $request) => flush());
                $bus->listen(fn (Received|Sent $event) => flush());
                $other["events"]->listen(fn (Received $foreign) => flush());
                $app["logs"]->listen(fn (Received $log) => flush());
                $bus->listen(Received::class, fn (Received $explicit) => flush());
                $bus = otherBus();
                $bus->listen(fn (Received $rebound) => flush());
            }
        ');

        self::assertCount(4, $findings);
        self::assertStringContainsString('$foreign', $findings[0]->message);
        self::assertStringContainsString('$log', $findings[1]->message);
        self::assertStringContainsString('$explicit', $findings[2]->message);
        self::assertStringContainsString('$rebound', $findings[3]->message);
    }

    #[TestWith(['?Dispatcher', '$bus?->{"LISTEN"}', 0])]
    #[TestWith(['Dispatcher', '$bus->{"listen"}', 0])]
    #[TestWith(['Dispatcher', '$bus->{"listen$kind"}', 1])]
    #[TestWith(['Dispatcher', '$bus::listen', 1])]
    #[TestWith(['Dispatcher', '($bus->listen(...))', 1])]
    #[TestWith(['Dispatcher', '$bus->$method', 1])]
    #[TestWith(['Dispatcher', '$bus->{"other"}', 1])]
    #[TestWith(['?Dispatcher', '$bus?->listen', 0])]
    #[TestWith(['Dispatcher|null', '$bus->listen', 0])]
    #[TestWith(['null|Dispatcher', '$bus?->listen', 0])]
    #[TestWith(['?Application', '$bus["events"]?->listen', 0])]
    #[TestWith(['Dispatcher|Other', '$bus?->listen', 1])]
    #[TestWith(['Dispatcher', 'defer(function () { $bus = otherBus(); }); $bus->listen', 0])]
    #[TestWith(['Dispatcher', 'defer(function () use ($bus) { $bus = otherBus(); }); $bus->listen', 0])]
    #[TestWith(['Dispatcher', 'defer(fn () => $bus = otherBus()); $bus->listen', 0])]
    #[TestWith(['Dispatcher', 'defer(function () use (&$bus) { $bus = otherBus(); }); $bus->listen', 1])]
    #[TestWith(['Application', 'defer(function () { $bus["events"] = otherBus(); }); $bus["events"]->listen', 0])]
    #[TestWith(['?Dispatcher', 'inspect($bus); $bus = otherBus(); $bus?->listen', 1])]
    public function testNullableEventDispatcher(string $type, string $registration, int $count): void
    {
        $findings = $this->findings('<?php
            use Illuminate\Contracts\Events\Dispatcher;
            use Illuminate\Foundation\Application;
            function boot('.$type.' $bus) {
                '.$registration.'(fn (Received $event) => flush());
            }
        ');

        self::assertCount($count, $findings);
        if ($count === 1) {
            self::assertStringContainsString('$event', $findings[0]->message);
        }
    }

    public function testListenerTypeAndRequiredOverridePreserveOnlyTheirSlots(): void
    {
        $findings = $this->findings('<?php
            use Illuminate\Support\Facades\Event as Bus;
            Bus::listen(fn (Received $request) => flush());
            Other::listen(fn (Received $unused) => flush());
            abstract class Provider { public function routes(Router $router) { /* hook */ } }
            class Base { public function routes(Router $router) {} }
            class Child extends Base { public function routes(Router $router) {} }
        ');
        self::assertCount(1, $findings);
        self::assertStringContainsString('$unused', $findings[0]->message);
    }

    public function testImplicitlyRequiredOverridePreservesTheLastRequiredPosition(): void
    {
        $findings = $this->findings('<?php
            class Base { function run($first, $second, $optional = null) {} }
            class Child extends Base { function run($first = null, $second, $optional = null) {} }
        ');

        self::assertCount(1, $findings);
        self::assertStringContainsString('$optional', $findings[0]->message);
    }

    public function testIncompleteTaskOriginFailsExplicitly(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-origin-');
        file_put_contents($path, '<?php class Tasks {
            public function run($input) { foreach (["first", "second"] as $task) { $this->$task($input); } }
            protected function first($input) { return trim($input); }
            protected function second($input) { return strlen($input); }
        }');
        $rule = new NoUnusedParameters;
        $project = new ProjectFacts;

        try {
            $project->add((new FactCollector)->collect($path, $rule->requiredAnalyses()));
            $project->files[$path]['classBehavior']['tasks']['methods']['first']['origin'] = 'broken';
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('broken');
            iterator_to_array($rule->checkProject($project));
        } finally {
            unlink($path);
        }
    }

    #[DataProvider('sharedTaskCases')]
    public function testSharedTaskListsPreserveOnlyReadPositions(string $source, array $expected): void
    {
        $root = sys_get_temp_dir().'/soda-task-inputs-'.bin2hex(random_bytes(6));
        mkdir($root);
        $task = $root.'/Tasks.php';
        $control = $root.'/Control.php';
        file_put_contents($task, '<?php namespace TaskProtocol; '.$source);
        file_put_contents($control, '<?php namespace TaskProtocol; class Genuine { private function trailing($kept, $unused) { return $kept; } public function run($value) { return $this->trailing($value, 1); } }');

        try {
            foreach ([[new NoUnusedParameters], RuleCatalog::standard()] as $checks) {
                foreach ([[$task, $control], [$control, $task]] as $paths) {
                    $result = (new Runner)->check($paths, $checks);
                    self::assertSame([], $result->violations->filter(static fn ($violation): bool => $violation->rule === 'parse_error')->all());
                    $found = [];
                    $genuine = [];
                    foreach ($result->violations as $violation) {
                        if ($violation->rule !== 'no_unused_parameters') {
                            continue;
                        }
                        if ($violation->class === 'TaskProtocol\\Genuine') {
                            $genuine[] = $violation->toArray();
                        }
                        if (in_array($violation->method, ['install', 'write', 'tail'], true)) {
                            self::assertSame('TaskProtocol\\Tasks', $violation->class);
                            self::assertSame(1, $violation->value);
                            self::assertSame(0, $violation->threshold);
                            preg_match('/\$(\w+)/', $violation->message, $match);
                            $found[] = $violation->method.'::'.$match[1];
                        }
                    }
                    sort($found);
                    self::assertSame($expected, $found);
                    self::assertCount(1, $genuine);
                    self::assertSame('trailing', $genuine[0]['method']);
                    self::assertSame('Parameter $unused is never used by TaskProtocol\\Genuine::trailing. Remove it if the signature is owned here; preserve required contract or positional callback parameters.', $genuine[0]['message']);
                }
            }
        } finally {
            unlink($task);
            unlink($control);
            rmdir($root);
        }
    }

    public static function sharedTaskCases(): iterable
    {
        $methods = 'protected function identify($username, $name) { return $username.$name; } protected function install($username, $name, $trailing = null) { return $name; } protected function write($username, $name) { return $name; }';
        $list = '["identify", "install", "write"]';
        $call = '$this->{$task}($username, $name);';
        $property = 'protected $tasks = '.$list.';';
        $loop = 'foreach ($this->tasks as $task) { '.$call.' }';
        $owned = ['install::trailing', 'install::username', 'write::username'];
        yield 'literal property task list' => ['class Tasks { '.$property.' public function run($username, $name) { '.$loop.' } '.$methods.' }', ['install::trailing']];
        yield 'comment after task dispatch' => ['class Tasks { public function run($username, $name) { foreach ('.$list.' as $task) { '.$call.' /* done */ } } '.$methods.' }', ['install::trailing']];
        yield 'nullsafe task list' => ['class Tasks { '.$property.' public function run($username, $name) { '.str_replace('->{$task}', '?->{$task}', $loop).' } '.$methods.' }', ['install::trailing']];
        yield 'inline task list' => ['class Tasks { public function run($username, $name) { foreach ('.$list.' as $task) { '.$call.' } } '.$methods.' }', ['install::trailing']];
        $optional = 'class Tasks { public function run($username, $name) { foreach (["identify", "install"] as $task) { '.$call.' } } protected function identify($username, $name) { return $username.$name; } ';
        yield 'default read after a supplied read' => [$optional.'protected function install($username, $name, $suffix = "") { return $name.$suffix; } }', []];
        yield 'default read alone cannot justify supplied slots' => [$optional.'protected function install($username, $name, $suffix = "") { return $suffix; } }', ['install::name', 'install::username']];
        yield 'trailing slot remains owned' => ['class Tasks { public function run($username, $name) { foreach (["identify", "tail"] as $task) { '.$call.' } } '.$methods.' protected function tail($username, $unused) { return $username; } }', ['install::trailing', 'install::username', 'tail::unused', 'write::username']];
        yield 'direct fixed calls' => ['class Tasks { public function run($username, $name) { $this->install($username, $name); $this->write($username, $name); } '.$methods.' }', $owned];
        yield 'overridden parent writer is callable through parent' => [
            'class Tasks { '.$property.' public function run($username, $name) { '.$loop.' } protected function rewrite() { $this->tasks = ["identify"]; } '.$methods.' }
            class Child extends Tasks { protected function rewrite() {} public function reset() { parent::rewrite(); } }',
            $owned,
        ];
        yield 'mutated property list' => ['class Tasks { '.$property.' public function run($username, $name) { $this->tasks = ["identify"]; '.$loop.' } '.$methods.' }', $owned];
        yield 'escaped property list' => ['class Tasks { '.$property.' public function run($username, $name) { change($this->tasks); '.$loop.' } '.$methods.' }', $owned];
        yield 'reference iteration' => ['class Tasks { public function run($username, $name) { foreach ('.$list.' as &$task) { '.$call.' } } '.$methods.' }', $owned];
        yield 'nested callable loop' => ['class Tasks { '.$property.' public function run($username, $name) { return function () use ($username, $name) { '.$loop.' }; } '.$methods.' }', $owned];
        yield 'unknown iterable' => ['class Tasks { public function run($username, $name, $tasks) { foreach ($tasks as $task) { '.$call.' } } '.$methods.' }', $owned];
        yield 'insufficient supplied slots' => ['class Tasks { public function run($username, $name) { foreach ('.$list.' as $task) { $this->{$task}($username); } } '.$methods.' }', $owned];
        yield 'unpacked arguments' => ['class Tasks { public function run($username, $name) { foreach ('.$list.' as $task) { $this->{$task}(...[$username, $name]); } } '.$methods.' }', $owned];
        yield 'named arguments' => ['class Tasks { public function run($username, $name) { foreach ('.$list.' as $task) { $this->{$task}(username: $username, name: $name); } } '.$methods.' }', $owned];
        yield 'first class task reference' => ['class Tasks { public function run($username, $name) { foreach ('.$list.' as $task) { $this->{$task}(...); } } '.$methods.' }', $owned];
        yield 'array element mutation' => ['class Tasks { '.$property.' public function run($username, $name) { $this->tasks[0] = "write"; '.$loop.' } '.$methods.' }', $owned];
        yield 'receiver alias mutation' => ['class Tasks { '.$property.' public function run($username, $name) { $alias = $this; $alias->tasks = ["identify"]; '.$loop.' } '.$methods.' }', $owned];
        yield 'reference escaped receiver' => ['class Tasks { '.$property.' public function run($username, $name) { change($this); '.$loop.' } '.$methods.' }', $owned];
        yield 'trait caller with selected property' => ['trait Dispatch { '.$property.' public function run($username, $name) { '.$loop.' } } class Tasks { use Dispatch; '.$methods.' }', ['install::trailing']];
        yield 'inherited caller with selected property' => ['class Dispatch { '.$property.' public function run($username, $name) { '.$loop.' } } class Tasks extends Dispatch { '.$methods.' }', ['install::trailing']];
        yield 'inherited property shadow' => ['class Dispatch { '.$property.' public function run($username, $name) { '.$loop.' } } class Tasks extends Dispatch { protected $tasks = ["identify"]; '.$methods.' }', $owned];
        yield 'private lexical target is not a child method' => ['class Dispatch { public function run($username, $name) { foreach (["identify", "install"] as $task) { '.$call.' } } protected function identify($username, $name) { return $username.$name; } private function install($username, $name) { return $username.$name; } } class Tasks extends Dispatch { public function install($username, $name) { return $name; } }', ['install::username']];
        yield 'duplicate conditional owner' => ['if (condition()) { class Tasks { '.$property.' public function run($username, $name) { '.$loop.' } '.$methods.' } } else { class Tasks { protected $tasks = ["identify"]; public function run($username, $name) { '.$loop.' } '.$methods.' } }', ['install::trailing', 'install::trailing', 'install::username', 'install::username', 'write::username', 'write::username']];
        yield 'unread gap is not a protected prefix' => ['class Tasks { public function run($dead, $username, $name) { foreach (["identify", "install"] as $task) { $this->$task($dead, $username, $name); } } protected function identify($dead, $username, $name) { return $username.$name; } protected function install($dead, $unused, $name) { return $name; } }', ['install::dead', 'install::unused']];
        yield 'duplicate argument values' => ['class Tasks { public function run($value) { foreach (["identify", "install"] as $task) { $this->$task($value, $value); } } protected function identify($username, $name) { return $username.$name; } protected function install($username, $name) { return $name; } }', ['install::username']];
        yield 'known argument alias' => ['class Tasks { public function run($username) { $name = $username; foreach (["identify", "install"] as $task) { '.$call.' } } protected function identify($username, $name) { return $username.$name; } protected function install($username, $name) { return $name; } }', ['install::username']];
        yield 'duplicate literal keys' => ['class Tasks { public function run($username, $name) { foreach (["same" => "identify", "same" => "install", "write"] as $task) { '.$call.' } } '.$methods.' }', $owned];
        yield 'implicit required position exceeds task arguments' => ['class Tasks { '.$property.' public function run($username, $name) { '.$loop.' } '.str_replace('$name, $trailing = null', '$name = null, $trailing', $methods).' }', $owned];
        yield 'missing required target argument' => ['class Tasks { public function run($username, $name) { foreach ('.$list.' as $task) { '.$call.' } } '.str_replace('$trailing = null', '$trailing', $methods).' }', $owned];
        yield 'unreachable loop after return' => ['class Tasks { public function run($username, $name) { return; foreach ('.$list.' as $task) { '.$call.' } } '.$methods.' }', $owned];
        yield 'unreachable loop after throw' => ['class Tasks { public function run($username, $name) { throw new \\RuntimeException; foreach ('.$list.' as $task) { '.$call.' } } '.$methods.' }', $owned];
        yield 'unreachable loop after qualified exit' => ['class Tasks { public function run($username, $name) { \exit(1); foreach ('.$list.' as $task) { '.$call.' } } '.$methods.' }', $owned];
        yield 'unreachable loop after exit' => ['class Tasks { public function run($username, $name) { exit; foreach ('.$list.' as $task) { '.$call.' } } '.$methods.' }', $owned];
        yield 'constant false branch' => ['class Tasks { public function run($username, $name) { if (false) { foreach ('.$list.' as $task) { '.$call.' } } } '.$methods.' }', $owned];
        yield 'constant false loop' => ['class Tasks { public function run($username, $name) { while (false) { foreach ('.$list.' as $task) { '.$call.' } } } '.$methods.' }', $owned];
        foreach (['consume(exit(1));', 'consume(throw new \\RuntimeException);', '(exit(1))->notify();', '(throw new \\RuntimeException)->notify();', 'if (condition(exit(1))) {}', 'if (condition(throw new \\RuntimeException)) {}', '(function () { exit; })();', '(fn () => exit)();'] as $prefix) {
            yield 'eager terminal prefix '.$prefix => ['class Tasks { public function run($username, $name) { '.$prefix.' foreach ('.$list.' as $task) { '.$call.' } } '.$methods.' }', $owned];
        }
        foreach (['function () { exit; }', 'fn () => exit'] as $deferred) {
            yield 'deferred terminal argument '.$deferred => ['function consume($callback) { return $callback; } class Tasks { public function run($username, $name) { consume('.$deferred.'); foreach ('.$list.' as $task) { '.$call.' } } '.$methods.' }', ['install::trailing']];
        }
        yield 'get_defined_vars excludes the receiver' => ['class Tasks { '.$property.' public function log() { return get_defined_vars(); } public function run($username, $name) { '.$loop.' } '.$methods.' }', ['install::trailing']];
        yield 'compact selects only a local' => ['class Tasks { '.$property.' public function log($line) { return compact("line"); } public function run($username, $name) { '.$loop.' } '.$methods.' }', ['install::trailing']];
        yield 'compact ignores keys and preserves case' => ['class Tasks { '.$property.' public function log($line, $This) { return compact(["this" => ["line", "This"]]); } public function run($username, $name) { '.$loop.' } '.$methods.' }', ['install::trailing']];
        yield 'compact later receiver' => ['class Tasks { '.$property.' public function export($line) { return compact("line", "this"); } public function run($username, $name) { '.$loop.' } '.$methods.' }', $owned];
        yield 'compact nested receiver' => ['class Tasks { '.$property.' public function export() { return compact([["this"]]); } public function run($username, $name) { '.$loop.' } '.$methods.' }', $owned];
        yield 'compact computed receiver' => ['class Tasks { '.$property.' public function export($key) { return compact($key); } public function run($username, $name) { '.$loop.' } '.$methods.' }', $owned];
        yield 'variable table exposes receiver' => ['class Tasks { '.$property.' public function rewrite() { $scope = compact("this"); $scope["this"]->tasks = ["identify"]; } public function run($username, $name) { $this->rewrite(); '.$loop.' } '.$methods.' }', $owned];
        yield 'closure receiver alias mutation' => ['class Tasks { '.$property.' public function rewrite() { $callback = function () { $owner = $this; $owner->tasks = ["identify"]; }; $callback(); } public function run($username, $name) { $this->rewrite(); '.$loop.' } '.$methods.' }', $owned];
        yield 'foreign anonymous receiver alias' => ['class Tasks { '.$property.' public function unrelated() { return new class { public function rewrite() { $owner = $this; $owner->tasks = []; } }; } public function run($username, $name) { $this->unrelated(); '.$loop.' } '.$methods.' }', ['install::trailing']];
        yield 'returned receiver mutation' => ['class Tasks { '.$property.' public function identity() { return $this; } public function rewrite() { $this->identity()->tasks = ["identify"]; } public function run($username, $name) { $this->rewrite(); '.$loop.' } '.$methods.' }', $owned];
        yield 'reference iterable mutation' => ['class Tasks { '.$property.' public function rewrite() { foreach ($this->tasks as &$task) { $task = "identify"; } } public function run($username, $name) { $this->rewrite(); '.$loop.' } '.$methods.' }', $owned];

    }

    #[DataProvider('cases')]
    public function testLexicalUsage(string $body, int $expected): void
    {
        $source = '<?php function operation($input) { '.$body.' }';
        $findings = $this->findings($source);
        self::assertCount($expected, $findings);
        if ($expected !== 0) {
            self::assertSame(1, $findings[0]->line);
            self::assertSame(1, $findings[0]->value);
            self::assertSame(0, $findings[0]->threshold);
            self::assertStringContainsString('$input', $findings[0]->message);
        }
    }

    public function testNativeOutputRequiresAResolvedFunctionAndRespectsReferences(): void
    {
        self::assertSame([], $this->findings('<?php function fill(&$input) { parse_str("x=1", $input); }'));
        self::assertSame([], $this->findings('<?php namespace App; function fill($input) { parse_str("x=1", $input); }'));
        self::assertCount(1, $this->findings('<?php namespace App; use function parse_str as parse; function fill($input) { parse("x=1", $input); }'));
    }

    public static function cases(): iterable
    {
        yield 'replacement count replaces input' => ['str_replace("a", "b", "a", $input); return $input;', 1];
        yield 'named count before subject' => ['str_ireplace(count: $input, subject: $input, search: "a", replace: "b");', 0];
        yield 'pattern replacement count' => ['preg_replace("/a/", "b", "a", count: $input); return $input;', 1];
        yield 'callback array count only' => ['preg_replace_callback_array($patterns, "a", count: $input);', 1];
        yield 'invalid callback pattern preserves count' => ['preg_replace_callback_array($patterns, "a", count: $input); return $input;', 0];
        yield 'explicit result after unpack' => ['parse_str(...$args, result: $input); return $input;', 1];
        yield 'prior unpack reads the result variable' => ['parse_str(...$input, result: $input);', 0];
        yield 'output is a property of the parameter' => ['parse_str("x=1", $input->result);', 0];
        yield 'input and result share a variable' => ['parse_str(result: $input, string: $input);', 0];
        yield 'pattern failure preserves all matches' => ['preg_match_all(pattern(), "a", $input); return $input;', 0];
        yield 'dynamic output function' => ['$call("x=1", $input);', 0];
        yield 'match destination only' => ['preg_match("/a/", "a", $input);', 1];
        yield 'failed pattern can leave the destination intact' => ['preg_match(pattern(), "a", $input); return $input;', 0];
        yield 'all matches destination' => ['preg_match_all(matches: $input, subject: "a", pattern: "/a/");', 1];
        yield 'named input evaluated before output' => ['preg_match(matches: $input, subject: $input, pattern: "/a/");', 0];
        yield 'output container still used' => ['preg_match("/a/", "a", $input[0]);', 0];
        yield 'percent replaces input' => ['similar_text("a", "b", $input); return $input;', 1];
        yield 'query replaces input' => ['parse_str("x=1", $input); return $input;', 1];
        yield 'first class callable' => ['return preg_match(...);', 1];
        yield 'unpacked input' => ['preg_match("/a/", "a", ...$input);', 0];
        yield 'catch replaces the parameter with the exception' => ['try { work(); } catch (Exception $input) { report($input); }', 1];
        yield 'catch preserves the successful path' => ['try { work(); } catch (Exception $input) {} return $input;', 0];
        yield 'only catch continues' => ['try { return work(); } catch (Exception $input) {} return $input;', 1];
        yield 'finally does not restore overwritten input' => ['try { $input = work(); } finally { logDone(); } return $input;', 1];
        yield 'foreach value replaces input' => ['foreach (rows() as $input) { report($input); }', 1];
        yield 'foreach key replaces input' => ['foreach (rows() as $input => $value) { report($input, $value); }', 1];
        yield 'foreach source reads input first' => ['foreach ($input as $input) { report($input); }', 0];
        yield 'empty loop retains original input' => ['foreach (rows() as $input) {} return $input;', 0];
        yield 'iterable assignment runs even for empty loop' => ['foreach (($input = rows()) as $row) {} return $input;', 1];
        yield 'nested foreach destructuring' => ['foreach (rows() as [[$input]]) { echo $input; }', 1];
        yield 'bare variable does not use its value' => ['$input;', 1];
        yield 'bare literal variable does not use its value' => ['${"input"};', 1];
        yield 'discarded variable lookup still evaluates its name' => ['$$input;', 0];
        yield 'discarded variable lookup can read the replaced name' => ['$input = "other"; $$input;', 1];
        yield 'literal variable name reads the parameter' => ['return ${"input"};', 0];
        yield 'literal variable name overwrites the parameter' => ['${"input"} = 1; return $input;', 1];
        yield 'literal variable name unsets the parameter' => ['unset(${"input"}); return isset($input);', 1];
        yield 'computed variable name reads input before the right side replaces it' => ['${strval($input)} = ($input = "new");', 0];
        yield 'variable target name is read after the right side replaces it' => ['${$input} = ($input = "new");', 1];
        yield 'literal local index reads input after the value replaces it' => ['$items[${"input"}] = ($input = 1);', 1];
        yield 'literal inner variable name is read after the right side replaces it' => ['${${"input"}} = ($input = "new");', 1];
        yield 'compound update reads its target after the value replaces the input' => ['$input += ($input = 1); return $input;', 1];
        yield 'compound update can read the original input' => ['$input += 1; return $input;', 0];
        yield 'compound update computes the index before the value replaces the input' => ['$items[+$input] += ($input = 1);', 0];
        yield 'compound update fetches a simple index after the value replaces the input' => ['$items[$input] += ($input = 1);', 1];
        yield 'coalescing update can skip an overwrite in the fallback' => ['$cache = lookup(); $cache ??= ($input = 1); return $input;', 0];
        yield 'coalescing update reads the original target' => ['$input ??= 1; return $input;', 0];
        yield 'computed index can replace input before the value is read' => ['$items[$input = 1] = $input;', 1];
        yield 'computed index can read input before the value replaces it' => ['$items[+$input] = ($input = 1);', 0];
        yield 'simple index reads input after the value replaces it' => ['$items[$input] = ($input = 1);', 1];
        yield 'computed nested index reads input before the value replaces it' => ['$items[+$input]["key"] = ($input = 1);', 0];
        yield 'computed property name reads input before the value replaces it' => ['$object->{strval($input)} = ($input = "new");', 0];
        yield 'simple property name reads input after the value replaces it' => ['$object->{$input} = ($input = "new");', 1];
        yield 'destructuring computes the value before the index' => ['[$items[$input = 1]] = [$input];', 0];
        yield 'static property owner is read before the value replaces the input' => ['$input::$field = ($input = Other::class);', 0];
        yield 'compound static property update reads its original owner' => ['$input::$field += (($input = Other::class) ? 5 : 0);', 0];
        yield 'indexed static property reads its original owner' => ['$input::$field[0] = ($input = Other::class);', 0];
        yield 'simple static property selector still reads the replacement' => ['Owner::${$input} = ($input = "next");', 1];
        yield 'computed reference target can replace input before the value is read' => ['$items[$input = 1] =& $input;', 1];
        yield 'destructuring overwrites input' => ['[, [$input]] = row(); return $input;', 1];
        yield 'list assignment reads right side first' => ['list($input) = transform($input); return $input;', 0];
        yield 'destructuring key reads input' => ['[$input => $item] = row(); return $item;', 0];
        yield 'destructuring offset reads input' => ['[$items[$input]] = row();', 0];
        yield 'nullsafe call can skip argument assignment' => ['receiver()?->write($input = 1); return $input;', 0];
        yield 'nullsafe property can skip name assignment' => ['receiver()?->{$input = "name"}; return $input;', 0];
        yield 'nullsafe call evaluates name and argument on the same path' => ['receiver()?->{$input = "write"}($input);', 1];
        yield 'nullsafe chain skips subsequent method arguments' => ['receiver()?->next()->write($input = 1); return $input;', 0];
        yield 'nullsafe chain skips subsequent array index' => ['receiver()?->items[$input = 1]; return $input;', 0];
        yield 'nullsafe chain skips subsequent static method arguments' => ['receiver()?->next()::write($input = 1); return $input;', 0];
        yield 'nullsafe chain skips a subsequent dynamic property name' => ['receiver()?->next()->{$input = "name"}; return $input;', 0];
        yield 'coalesce ends the nullsafe chain' => ['(receiver()?->next() ?? fallback())->write($input = 1); return $input;', 1];
        yield 'an inner nullsafe argument does not skip outer call arguments' => ['receiver()->write(other()?->next(), $input = 1); return $input;', 1];
        yield 'nullsafe chain only reads later arguments when earlier arguments run' => ['receiver()?->next($input = 1)?->write($input);', 1];
        yield 'nullsafe call always evaluates its receiver' => ['($input = receiver())?->write(1); return $input;', 1];
        yield 'ordinary call always evaluates arguments on a continuing path' => ['receiver()->write($input = 1); return $input;', 1];
        yield 'unset drops the binding' => ['unset($input);', 1];
        yield 'unset offset reads its key' => ['unset($items[$input]);', 0];
        yield 'global replaces input' => ['global $input; return $input;', 1];
        yield 'exit ends the current path' => ['exit(1); return $input;', 1];
        yield 'die reads its argument' => ['die($input);', 0];
        yield 'conditional exit preserves other path' => ['if (failed()) { exit(1); } return $input;', 0];
        yield 'throwing match default does not end a selected arm' => ['$mode = match (kind()) { 1 => "one", default => throw new Exception }; return $input;', 0];
        yield 'throwing match arm does not hide the default read' => ['return match (kind()) { 1 => throw new Exception, default => $input };', 0];
        yield 'match arms cannot overwrite each other' => ['return match (kind()) { 1 => ($input = 1), default => $input };', 0];
        yield 'every surviving match arm overwrites input' => ['match (kind()) { 1 => ($input = 1), default => ($input = 2) }; return $input;', 1];
        yield 'throwing arm does not preserve an overwritten input' => ['match (kind()) { 1 => ($input = 1), default => throw new Exception }; return $input;', 1];
        yield 'unmatched match values throw without hiding a continuing arm' => ['match (kind()) { 1 => throw new Exception, 2 => false }; return $input;', 0];
        yield 'default written first is still an alternative' => ['match (kind()) { default => ($input = 1), 1 => "one" }; return $input;', 0];
        yield 'one match arm condition can skip another condition' => ['return match (kind()) { firstCase(), ($input = 1) => $input, default => null };', 0];
        yield 'match condition writes happen before selecting default' => ['match (kind()) { default => "other", ($input = 1) => "one" }; return $input;', 1];
        yield 'empty match still reads its subject' => ['return match ($input) {};', 0];
        yield 'forwarded argument list reads inputs' => ['return forward(func_get_args());', 0];
        yield 'forwarded argument after overwrite' => ['$input = 1; return func_get_args();', 1];
        yield 'argument list in nested closure' => ['return function () { return func_get_args(); };', 1];
        if (class_exists(ArgPlaceholder::class)) {
            yield 'exit placeholder allows later read' => ['exit(?); return $input;', 0];
            yield 'partial pattern captures argument' => ['return preg_match(?, "a", $input);', 0];
            yield 'partial argument lookup' => ['return func_get_arg(?);', 1];
            yield 'partial compact' => ['return compact("input", ?);', 1];
            yield 'partial argument expression still reads' => ['return compact($input, ?);', 0];
        }

        yield 'qualified exit prevents later read' => ['\exit(1); return $input;', 1];
        yield 'status argument is read' => ['exit(status: $input);', 0];
        yield 'exit callable allows later read' => ['exit(...); return $input;', 0];
        yield 'terminal match prevents later read' => ['match (code()) { default => throw new Failure }; return $input;', 1];
        yield 'selected incoming argument' => ['return func_get_arg(0);', 0];
        yield 'another argument position' => ['return func_get_arg(1);', 1];
        yield 'input used by exception recovery' => ['try { return attempt(); } catch (Exception $error) { return $input; }', 0];
        yield 'input used by finally after return' => ['try { return attempt(); } finally { consume($input); }', 0];
        yield 'finally can observe input when a call throws before overwrite' => ['try { attempt(); $input = 1; } finally { consume($input); }', 0];
        yield 'break through finally preserves the input' => ['switch (status()) { default: try { break; } finally { audit(); } } return $input;', 0];
        yield 'finally overwrites before break' => ['switch (status()) { default: try { break; } finally { $input = 2; } } return $input;', 1];
        yield 'break skips later switch assignment' => ['switch (status()) { default: switch (nextValue()) { default: break 2; } $input = 2; } return $input;', 0];
        yield 'inner break does not skip outer assignment' => ['switch (status()) { default: switch (nextValue()) { default: break; } $input = 2; } return $input;', 1];
        yield 'loop exit does not leave switch' => ['switch (status()) { default: foreach (rows() as $row) { break; } $input = 1; } return $input;', 1];
        yield 'loop header initializes before zero iterations' => ['for ($input = 1; ready(); ) {} return $input;', 1];
        yield 'loop header reads before initialization' => ['for ($i = $input; ready(); ) {}', 0];
        yield 'loop condition overwrites before zero iterations' => ['while ($input = nextValue()) {} return $input;', 1];
        yield 'loop condition evaluates every expression' => ['for (; $input = nextValue(), ready(); ) {} return $input;', 1];
        yield 'loop body reads before step' => ['for (; ready(); $input = 1) { consume($input); }', 0];
        yield 'loop body writes before step' => ['for (; ready(); consume($input)) { $input = 1; }', 1];
        yield 'loop body can be skipped' => ['for (; ready(); ) { $input = 1; } return $input;', 0];
        yield 'loop step skipped by break' => ['for (; ready(); consume($input)) { break; }', 1];
        yield 'loop step skipped by return' => ['for (; ready(); consume($input)) { return; }', 1];
        yield 'loop step reached by continue' => ['for (; ready(); consume($input)) { continue; }', 0];
        yield 'loop step reached through switch' => ['for (; ready(); consume($input)) { switch (status()) { default: continue 2; } }', 0];
        yield 'loop step after conditional continue' => ['for (; ready(); consume($input)) { if (skip()) { continue; } $input = 1; }', 0];
        yield 'loop step after overwrite and continue' => ['for (; ready(); consume($input)) { $input = 1; continue; }', 1];
        yield 'loop step skipped by outer break' => ['for (; ready(); consume($input)) { switch (status()) { default: break 2; } }', 1];
        yield 'loop condition omitted requires entry' => ['for (;;) { $input = 1; break; } return $input;', 1];
        yield 'loop condition always true requires entry' => ['while (true) { $input = 1; break; } return $input;', 1];
        yield 'loop condition false skips body' => ['while (false) { consume($input); }', 1];
        yield 'loop condition last expression is false' => ['for (; ready(), false; consume($input)) { consume($input); }', 1];
        yield 'loop condition zero skips body' => ['for (; 0; ) { consume($input); }', 1];
        yield 'loop condition string zero skips body' => ['while ("0") { consume($input); }', 1];
        yield 'loop condition empty array skips body' => ['while ([]) { consume($input); }', 1];
        yield 'loop condition nonzero requires entry' => ['while (1) { $input = 1; break; } return $input;', 1];
        yield 'loop condition do repeats until break' => ['do { if (stop()) { $input = 1; break; } } while (true); return $input;', 1];
        yield 'loop condition do tests after body' => ['do { consume($input); } while (false);', 0];
        yield 'finally preserves continue to the loop step' => ['for (; ready(); consume($input)) { try { continue; } finally { audit(); } }', 0];
        yield 'finally cannot revive overwritten input on continue' => ['for (; ready(); consume($input)) { try { $input = 1; continue; } finally { audit(); } }', 1];
        yield 'return in finally cancels continue' => ['for (; ready(); consume($input)) { try { continue; } finally { return; } }', 1];
        yield 'loop step after jump through finally' => ['for (; ready(); consume($input)) { try { continue; } finally { $input = 1; } }', 1];
        yield 'loop step skipped by throw' => ['for (; ready(); consume($input)) { throw new Exception; }', 1];
        yield 'loop step conditional continue bypasses return' => ['for (; ready(); consume($input)) { if (skip()) { $input = 1; continue; } return; }', 1];
        yield 'literal foreach empty skips read' => ['foreach ([] as $item) { consume($input); }', 1];
        yield 'literal foreach empty skips binding' => ['foreach ([] as $input) {} return $input;', 0];
        yield 'literal foreach binding overwrites' => ['foreach ([1] as $input) {} return $input;', 1];
        yield 'literal foreach item reads before binding' => ['foreach ([$input] as $input) {}', 0];
        yield 'literal foreach body always writes' => ['foreach ([1, 2] as $item) { $input = 1; } return $input;', 1];
        yield 'literal foreach conditional break preserves input' => ['foreach ([1] as $item) { if (stop()) { break; } $input = 1; } return $input;', 0];
        yield 'literal foreach unpack alone may be empty' => ['foreach ([...items()] as $input) {} return $input;', 0];
        yield 'literal foreach explicit item after unpack' => ['foreach ([...items(), 1] as $input) {} return $input;', 1];
        yield 'break skips do condition' => ['do { break; } while ($input);', 1];
        yield 'continue crosses switch to do condition' => ['do { switch (status()) { default: continue 2; } } while ($input);', 0];
        yield 'continue reaches do condition' => ['do { continue; } while ($input);', 0];
        yield 'default follows all tests even when first' => ['switch (status()) { default: return $input; case ($input = nextValue()): return null; }', 1];
        yield 'failed case still overwrites input' => ['switch (status()) { case ($input = nextValue()): break; } return $input;', 1];
        yield 'later case reads overwritten value' => ['switch (status()) { case ($input = nextValue()): return null; case $input: return true; }', 1];
        yield 'matching case skips later tests' => ['switch (status()) { case 1: case ($input = nextValue()): return $input; }', 0];
        yield 'fallthrough overwrites on every path' => ['switch (status()) { case 1: logEvent(); default: $input = nextValue(); } return $input;', 1];
        yield 'break preserves original input' => ['switch (status()) { case 1: break; default: $input = nextValue(); } return $input;', 0];
        yield 'conditional break preserves original input' => ['switch (status()) { case 1: if (stop()) { break; } default: $input = nextValue(); } return $input;', 0];
        yield 'case after break is unreachable' => ['switch (status()) { case 1: break; return $input; }', 1];
        yield 'input used by another switch case' => ['switch (status()) { case 1: return null; default: return $input; }', 0];
        yield 'every switch case overwrites input' => ['switch (status()) { case 1: $input = 1; break; default: $input = 2; } return $input;', 1];
        yield 'included file inherits parameters' => ['require "bootstrap.php";', 0];
        yield 'included file after overwrite' => ['$input = 1; require "bootstrap.php";', 1];
        yield 'argument throws before snapshot' => ['return compact(throw new Exception);', 1];
        yield 'argument reads before throw' => ['return compact(throw new Exception($input));', 0];
        yield 'conditional replacement keeps original path' => ['return compact("input", ready() ? ($input = "other") : "other");', 0];
        yield 'compact sees the reassigned name' => ['$other = 42; return compact($input = "other");', 1];
        yield 'later compact argument overwrites the selected input' => ['$other = 42; return compact("input", $input = "other");', 1];
        yield 'compact argument reads before assignment' => ['return compact($input, $input = "other");', 0];
        yield 'argument lookup follows index assignment' => ['return func_get_arg($input = 0);', 1];
        yield 'argument lookup reads the incoming index' => ['return func_get_arg($input);', 0];
        yield 'include evaluates the path before loading' => ['include ($input = "settings.php");', 1];
        yield 'eval evaluates the source before execution' => ['eval($input = "return 1;");', 1];
        yield 'eval source reads before replacement' => ['eval($input = build($input));', 0];
        yield 'compact reads the named input' => ['return compact("input");', 0];
        yield 'compact does not read another input' => ['return compact("other");', 1];
        yield 'compact after overwrite' => ['$input = 1; return compact("input");', 1];
        yield 'compact in closure has a separate scope' => ['return function () { return compact("input"); };', 1];
        yield 'qualified compact reads the input' => ['return \\compact("input");', 0];
        yield 'unrelated qualified compact' => ['return Other\\compact("input");', 1];
        yield 'compact callable is not invoked' => ['return compact(...);', 1];
        yield 'compact accepts nested name arrays' => ['return compact(["other", ["input"]]);', 0];
        yield 'compact array keys are not variable names' => ['return compact(["input" => "other"]);', 1];
        yield 'computed compact name may select input' => ['return compact(variableName());', 0];
        yield 'local variable snapshot' => ['return get_defined_vars();', 0];
        yield 'qualified snapshot' => ['return \\get_defined_vars();', 0];
        yield 'snapshot after overwrite' => ['$input = 1; return get_defined_vars();', 1];
        yield 'snapshot callable is not invoked' => ['return get_defined_vars(...);', 1];
        yield 'snapshot in arrow has its own scope' => ['return fn () => get_defined_vars();', 1];
        yield 'snapshot in closure has its own scope' => ['return function () { return get_defined_vars(); };', 1];
        yield 'unrelated qualified function' => ['return Other\\get_defined_vars();', 1];
        yield 'arrow return does not exit outer function' => ['$later = fn () => 1; return $input;', 0];
        yield 'arrow write does not overwrite outer input' => ['$later = fn () => $input = 1; return $input;', 0];
        yield 'unused'  => ['return 1;', 1];
        yield 'used' => ['return $input;', 0];
        yield 'passed' => ['consume($input);', 0];
        yield 'captured' => ['$later = function () use ($input) { return $input; };', 0];
        yield 'arrow capture' => ['$later = fn () => $input;', 0];
        yield 'shadowed arrow parameter' => ['$later = fn ($input) => $input;', 1];
        yield 'shadowed closure parameter' => ['$later = function ($input) { return $input; };', 1];
        yield 'nested named function' => ['function inner($input) { return $input; }', 1];
        yield 'anonymous object method' => ['$object = new class { function inner($input) { return $input; } };', 1];
    }

    public function testIncomingValueMustSurviveUntilARead(): void
    {
        foreach ([
            '$input = 1; return $input;',
            '$input;',
            'ready() ? ($input = 1) : ($input = 2); return $input;',
            'if (ready()) { $input = 1; } else { $input = 2; } return $input;',
            'if (ready()) { return 1; } $input = 2; return $input;',
        ] as $body) {
            self::assertCount(1, $this->findings('<?php function operation($input) { '.$body.' }'), $body);
        }
        foreach ([
            '$copy = $input; $input = 1; return $copy;',
            'if (ready()) { $input = 1; } return $input;',
            '$input = transform($input); return $input;',
            'ready() && ($input = 1); return $input;',
            'ready() || ($input = 1); return $input;',
            'ready() and ($input = 1); return $input;',
            'ready() or ($input = 1); return $input;',
            'ready() ?? ($input = 1); return $input;',
            'ready() ? ($input = 1) : null; return $input;',
            'ready() ? null : ($input = 1); return $input;',
        ] as $body) {
            self::assertSame([], $this->findings('<?php function operation($input) { '.$body.' }'), $body);
        }
        self::assertCount(1, $this->findings('<?php function fill(&$output) { unset($output); $output = 1; }'));
        self::assertCount(1, $this->findings('<?php function fill(&$output) { $output =& $local; }'));
        self::assertCount(1, $this->findings('<?php function fill(&$output) { foreach (rows() as &$output) {} }'));
        self::assertSame([], $this->findings('<?php function fill(&$output) { [$output] = row(); }'));
        self::assertSame([], $this->findings('<?php function fill(&$output) { foreach (rows() as $output) {} }'));
        self::assertSame([], $this->findings('<?php function fill(&$output) { try { work(); } catch (Exception $output) {} }'));
        self::assertSame([], $this->findings('<?php function fill(&$output) { $output = 1; }'));
    }

    public function testPromotionAndAbstractContractsHaveNoUnusedInput(): void
    {
        self::assertSame([], $this->findings('<?php interface Contract { function run($input); } class Record { function __construct(public string $input) {} }'));
    }

    #[DataProvider('abstractTraitRequirements')]
    public function testAbstractTraitRequirementsAcrossFiles(string $traits, string $declaration, string $method = 'compile', int $requiredCount = 1): void
    {
        $root = sys_get_temp_dir().'/soda-abstract-trait-'.bin2hex(random_bytes(6));
        mkdir($root);
        $contract = $root.'/Contract.php';
        $implementation = $root.'/Implementation.php';
        file_put_contents($contract, '<?php namespace App; '.$traits.' trait Concrete { public function compile($query, $column = null, $aggregate = null) { return $query; } }');
        file_put_contents($implementation, '<?php namespace App; '.$declaration.' class Owned { use Concrete; public function compile($query, $column = null, $aggregate = null, $extra = null) { return $query; } } class Unrelated { public function compile($unused) {} }');

        try {
            foreach ([[new NoUnusedParameters], RuleCatalog::standard()] as $checks) {
                foreach ([[$contract, $implementation], [$implementation, $contract]] as $paths) {
                    $result = (new Runner)->check($paths, $checks);
                    self::assertSame([], $result->violations->filter(static fn ($row): bool => $row->rule === 'parse_error')->all());
                    $findings = $result->violations->filter(static fn ($row): bool => $row->rule === 'no_unused_parameters' && in_array($row->class, ['App\\Contracted', 'App\\Owned', 'App\\Unrelated'], true))->values();
                    self::assertCount($requiredCount + 4, $findings);
                    $required = $findings->filter(static fn ($row): bool => $row->class === 'App\\Contracted')->values();
                    self::assertCount($requiredCount, $required);
                    $inputs = $requiredCount === 1 ? ['extra'] : ['column', 'aggregate', 'extra'];
                    foreach ($inputs as $position => $input) {
                        self::assertSame($method, $required[$position]->method);
                        self::assertStringContainsString('$'.$input, $required[$position]->message);
                    }
                    self::assertCount(3, $findings->filter(static fn ($row): bool => $row->class === 'App\\Owned'));
                    self::assertCount(1, $findings->filter(static fn ($row): bool => $row->class === 'App\\Unrelated'));
                }
            }
        } finally {
            unlink($contract);
            unlink($implementation);
            rmdir($root);
        }
    }

    public static function abstractTraitRequirements(): iterable
    {
        $signature = 'abstract public function compile($query, $column = null, $aggregate = null);';
        $implementation = 'public function compile($query, $column = null, $aggregate = null, $extra = null) { return $query; }';
        yield 'direct requirement' => ['trait Required { '.$signature.' }', 'class Contracted { use Required; '.$implementation.' }'];
        yield 'nested requirement' => ['trait Required { '.$signature.' } trait Nested { use Required; }', 'class Contracted { use Nested; '.$implementation.' }'];
        yield 'case insensitive method' => ['trait Required { '.str_replace('compile', 'COMPILE', $signature).' }', 'class Contracted { use Required; '.$implementation.' }'];
        yield 'abstract constructor requirement' => ['trait Required { '.str_replace('compile', '__construct', $signature).' }', 'class Contracted { use Required; '.str_replace(['compile', 'return $query;'], ['__construct', 'echo $query;'], $implementation).' }', '__construct'];
        yield 'private abstract requirement' => ['trait Required { '.str_replace('public', 'private', $signature).' }', 'class Contracted { use Required; '.$implementation.' }'];
        yield 'visibility adaptation retains requirement' => ['trait Required { '.$signature.' }', 'class Contracted { use Required { compile as private; } '.str_replace('public', 'private', $implementation).' }'];
        yield 'abstract alias adds its own requirement' => ['trait Required { '.$signature.' }', 'class Contracted { use Required { compile as execute; } public function compile($query, $column = null, $aggregate = null) { return [$query, $column, $aggregate]; } '.str_replace('compile', 'execute', $implementation).' }', 'execute'];
        yield 'insteadof cannot remove abstract obligation' => ['trait Required { '.$signature.' } trait Selected { public function compile($query, $column = null, $aggregate = null) { return $query; } }', 'class Contracted { use Required, Selected { Selected::compile insteadof Required; } '.$implementation.' }'];
        yield 'intermediate concrete implementation owns later overrides' => ['trait Required { '.$signature.' } trait Nested { use Required; public function compile($query, $column = null, $aggregate = null) { return $query; } }', 'class Contracted { use Nested; '.$implementation.' }', 'compile', 3];
        yield 'concrete alias does not acquire abstract requirement' => ['trait Required { '.$signature.' } trait Selected { public function compile($query, $column = null, $aggregate = null) { return $query; } }', 'class Contracted { use Required, Selected { Selected::compile insteadof Required; Selected::compile as execute; } '.str_replace('compile', 'execute', $implementation).' }', 'execute', 3];
        yield 'qualified abstract alias across separate use groups' => ['trait Required { '.$signature.' } trait Other { public function compile($query, $column = null, $aggregate = null) { return $query; } }', 'class Contracted { use Required { Required::compile as execute; } use Other; public function compile($query, $column = null, $aggregate = null) { return [$query, $column, $aggregate]; } '.str_replace('compile', 'execute', $implementation).' }', 'execute'];
        yield 'qualified concrete alias across separate use groups' => ['trait Required { '.$signature.' } trait Other { public function compile($query, $column = null, $aggregate = null) { return $query; } }', 'class Contracted { use Other { Other::compile as execute; } use Required; public function compile($query, $column = null, $aggregate = null) { return [$query, $column, $aggregate]; } '.str_replace('compile', 'execute', $implementation).' }', 'execute', 3];
    }

    #[DataProvider('composedParameterRequirements')]
    public function testParameterRequirementsFollowSelectedBodies(string $traits, string $classes, array $expected): void
    {
        $root = sys_get_temp_dir().'/soda-trait-selection-'.bin2hex(random_bytes(6));
        mkdir($root);
        $contract = $root.'/Contract.php';
        $implementation = $root.'/Implementation.php';
        file_put_contents($contract, '<?php namespace App; '.$traits);
        file_put_contents($implementation, '<?php namespace App; '.$classes);

        try {
            foreach ([[new NoUnusedParameters], RuleCatalog::standard()] as $checks) {
                foreach ([[$contract, $implementation], [$implementation, $contract]] as $paths) {
                    $result = (new Runner)->check($paths, $checks);
                    self::assertSame([], $result->violations->filter(static fn ($row): bool => $row->rule === 'parse_error')->all());
                    $findings = $result->violations->filter(static fn ($row): bool => $row->rule === 'no_unused_parameters')->values();
                    self::assertCount(count($expected), $findings);
                    foreach ($expected as $entry) {
                        [$class, $input] = $entry;
                        $method = $entry[2] ?? 'run';
                        $matches = $findings->filter(static fn ($row): bool => $row->class === 'App\\'.$class && $row->method === $method && str_contains($row->message, 'Parameter $'.$input.' '))->values();
                        self::assertCount(1, $matches);
                        self::assertSame(1, $matches[0]->line);
                        self::assertSame(1, $matches[0]->value);
                        self::assertSame(0, $matches[0]->threshold);
                    }
                }
            }
        } finally {
            unlink($contract);
            unlink($implementation);
            rmdir($root);
        }
    }

    public static function composedParameterRequirements(): iterable
    {
        $required = 'trait Required { abstract public function run($first, $second = null); }';
        $body = 'trait Body { public function run($first, $second = null) {} }';
        $base = 'class Base { public function run($first, $second = null) { return 1; } }';
        yield 'override imported under an alias' => [$base.' trait Log { public function write($first = null, $second = null) { echo $second; } }', 'class Child extends Base { use Log { write as run; } }', [['Base', 'first']]];
        yield 'override reads an aliased trait input' => [$body, 'class Base { use Body { run as send; } } class Child extends Base { public function send($first = null, $second = null) { echo $second; } }', [['Body', 'first']]];
        yield 'private alias cannot be overridden' => [$body, 'class Base { use Body { run as private send; } } class Child extends Base { public function send($first, $second) { echo $first, $second; } }', [['Body', 'first'], ['Body', 'second']]];
        yield 'unchanged inherited body owns both inputs' => [$base, 'class Child extends Base {}', [['Base', 'first'], ['Base', 'second']]];
        yield 'descendant interface requires only its own position' => [$base.' interface Task { function run($first); }', 'class Child extends Base {} class Job extends Child implements Task {}', [['Base', 'second']]];
        yield 'inheriting a trait body adds no contract' => [$body, 'class Base { use Body; } class Child extends Base {}', [['Body', 'first'], ['Body', 'second']]];
        yield 'child trait requires only its own position' => [$base.' trait Task { abstract public function run($first); }', 'class Child extends Base { use Task; }', [['Base', 'second']]];
        yield 'selected sibling concrete body satisfies requirement' => [$required.$body, 'class Consumer { use Required, Body; }', []];
        yield 'concrete body fulfills earlier abstract use group' => [$required.$body, 'class Consumer { use Required; use Body; }', []];
        yield 'concrete body fulfills later abstract use group' => [$required.$body, 'class Consumer { use Body; use Required; }', []];
        yield 'concrete body without requirement owns inputs' => [$body, 'class Consumer { use Body; }', [['Body', 'first'], ['Body', 'second']]];
        yield 'replaced sibling body receives no requirement' => [$required.$body, 'class Consumer { use Required, Body; public function run($first, $second = null) {} }', [['Body', 'first'], ['Body', 'second']]];
        yield 'excluded concrete body cannot discharge nested requirement' => [$required.$body.' trait Nested { use Required, Body { Required::run insteadof Body; } }', 'class Consumer { use Nested; public function run($first, $second = null) {} }', [['Body', 'first'], ['Body', 'second']]];
        yield 'private parent implementation discharges obligation' => ['trait Required { abstract private function run($first, $second = null); }', 'class Base { use Required; private function run($first, $second = null) {} } class Child extends Base { private function run($owned) {} }', [['Child', 'owned']]];
        yield 'child abstract requirement does not constrain private parent body' => [$required, 'class Base { private function run($first, $second = null) {} } abstract class Child extends Base { use Required; }', [['Base', 'first'], ['Base', 'second']]];
        yield 'inherited abstract alias preserves only declared positions' => ['trait Required { abstract public function compile($first, $second = null, $third = null); }', 'abstract class Base { use Required { compile as run; } public function compile($first, $second = null, $third = null) {} } class Child extends Base { public function run($first, $second = null, $third = null, $extra = null) {} }', [['Child', 'extra']]];
        yield 'private renamed parent alias keeps child inputs owned' => ['trait Body { public function compile($first, $second = null) {} }', 'class Base { use Body { compile as private run; } } class Child extends Base { public function run($first, $second = null) {} }', [['Body', 'first', 'compile'], ['Body', 'second', 'compile'], ['Child', 'first'], ['Child', 'second']]];
        yield 'private visibility adaptation keeps child inputs owned' => [$body, 'class Base { use Body { run as private; } } class Child extends Base { public function run($first, $second = null) {} }', [['Body', 'first'], ['Body', 'second'], ['Child', 'first'], ['Child', 'second']]];
        yield 'mixed-case private visibility adaptation keeps child inputs owned' => [$body, 'class Base { use Body { RUN as private; } } class Child extends Base { public function run($first, $second = null) {} }', [['Body', 'first'], ['Body', 'second'], ['Child', 'first'], ['Child', 'second']]];
        yield 'public alias of private method preserves only inherited positions' => ['trait Body { private function compile($first, $second = null) {} }', 'class Base { use Body { compile as public run; } } class Child extends Base { public function run($first = null, $second = null, $extra = null) {} }', [['Body', 'first', 'compile'], ['Body', 'second', 'compile'], ['Child', 'extra']]];
        yield 'public alias preserves the position required by a child' => ['trait Body { private function compile($first, $second = null) {} }', 'class Base { use Body { compile as public run; } } class Child extends Base { public function run($first, $second = null, $extra = null) {} }', [['Body', 'second', 'compile'], ['Child', 'extra']]];
    }

    public function testPhpMagicSignaturesPreserveOnlyRequiredPositions(): void
    {
        $source = '<?php class Attributes { public function __call($method, $arguments) {} public static function __callStatic($method, $arguments) {} public function __get($name) {} public function __set($name, $value) {} public function __isset($name) {} public function __unset($name) {} public function __unserialize(array $data): void {} public static function __set_state(array $properties) {} }';
        self::assertSame([], $this->findings($source));
        self::assertSame([], $this->findings('<?php $pool = new class { public function __call($method, $arguments) {} };'));
        self::assertCount(2, $this->findings('<?php class Pool { public function call($method, $arguments) {} }'));
        self::assertCount(2, $this->findings('<?php function __call($method, $arguments) {}'));
        self::assertCount(1, $this->findings('<?php class Pool { public function __invoke($input) {} }'));
        self::assertCount(1, $this->findings('<?php class Pool { public function __construct($input) {} }'));
        self::assertCount(1, $this->findings('<?php class Pool { public function __get($name, $extra = null) {} }'));
    }

    public function testStandardRunnerPreservesImplicitReadsAndAlternativePaths(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-input-contracts-');
        self::assertIsString($path);
        file_put_contents($path, <<<'PHP'
<?php
class NullPool { public function __call($method, $arguments) {} }
function forward($first, $second) { return dispatch(func_get_args()); }
function attributes($name) { return compact('name'); }
function recover($failure) { try { return attempt(); } catch (Exception $error) { return $failure(); } }
function selected($input) { switch (status()) { case 1: return null; default: return $input; } }
function unused($input) { return 1; }
PHP);

        try {
            $result = (new Runner)->check([$path], RuleCatalog::standard());
            $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_unused_parameters')->values();
            self::assertCount(1, $findings);
            self::assertStringContainsString('unused', $findings[0]->message);
        } finally {
            unlink($path);
        }
    }

    public function testStandardRunnerKeepsReadsAfterAThrowingMatchArm(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-match-inputs-');
        self::assertIsString($path);
        file_put_contents($path, '<?php function connect($host, $protocol) { $router = match ($protocol) { "pusher" => router(), default => throw new Exception }; return openSocket($host, $router); } function unused($host, $protocol) { return match ($protocol) { "pusher" => router(), default => throw new Exception }; }');

        try {
            $result = (new Runner)->check([$path], RuleCatalog::standard());
            $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_unused_parameters')->values();
            self::assertCount(1, $findings);
            self::assertStringContainsString('unused', $findings[0]->message);
            self::assertStringContainsString('$host', $findings[0]->message);
        } finally {
            unlink($path);
        }
    }

    public function testKnownInterfacePreservesOnlyDeclaredPositions(): void
    {
        $source = '<?php namespace App; interface Contract { function run($input); } class Worker implements Contract { function run($input) {} }';
        self::assertSame([], $this->findings($source));
        $extra = str_replace('function run($input) {}', 'function run($input, $extra = null) {}', $source);
        $findings = $this->findings($extra);
        self::assertCount(1, $findings);
        self::assertStringContainsString('$extra', $findings[0]->message);
        self::assertSame([], $this->findings($extra, ['App\\Worker::run']));
    }

    public function testNativeContractsPreserveOnlyInheritedPositions(): void
    {
        $source = '<?php namespace App; use ArrayAccess as Indexed; class Answers implements Indexed { public function offsetSet($offset, $value) { throw new \\LogicException; } public function offsetUnset($offset) { throw new \\LogicException; } }';
        self::assertSame([], $this->findings($source));
        self::assertSame([], $this->findings('<?php $answers = new class implements \\ArrayAccess { public function offsetSet($offset, $value) {} };'));
        self::assertSame([], $this->findings('<?php interface Indexed extends \\ArrayAccess {} class Answers implements Indexed { public function offsetSet($offset, $value) {} }'));
        self::assertSame([], $this->findings('<?php class Answers extends \\ArrayObject { public function offsetSet($offset, $value) {} }'));
        self::assertSame([], $this->findings('<?php class Capture extends \\php_user_filter { public function filter($in, $out, &$consumed, $closing) {} }'));
        self::assertCount(1, $this->findings('<?php class Capture extends \\php_user_filter { public function filter($in, $out, &$consumed, $closing, $extra = null) {} }'));
        self::assertSame([], $this->findings('<?php class Sessions implements \\SessionHandlerInterface { public function open($path, $name): bool { return true; } public function close(): bool { return true; } public function read($id): string { return ""; } public function write($id, $data): bool { return true; } public function destroy($id): bool { return true; } public function gc($lifetime): int { return 0; } }'));
        $extra = $this->findings('<?php class Answers implements \\ArrayAccess { public function offsetSet($offset, $value, $extra = null) {} }');
        self::assertCount(1, $extra);
        self::assertStringContainsString('$extra', $extra[0]->message);
        self::assertCount(2, $this->findings('<?php class Answers { public function offsetSet($offset, $value) {} }'));
        self::assertCount(2, $this->findings('<?php namespace App; interface ArrayAccess {} class Answers implements ArrayAccess { public function offsetSet($offset, $value) {} }'));
        self::assertCount(1, $this->findings('<?php namespace PhpParser { interface NodeVisitor {} } namespace App { class Visitor implements \\PhpParser\\NodeVisitor { public function enterNode($node) {} } }'));
        self::assertCount(1, $this->findings('<?php class Answers extends \\ArrayObject { public function __construct($input) {} }'));
    }

    public function testStandardRunnerResolvesNativeContractsAcrossFiles(): void
    {
        $directory = sys_get_temp_dir().'/soda-native-parents-'.bin2hex(random_bytes(6));
        mkdir($directory);
        $contract = $directory.'/Contract.php';
        $implementation = $directory.'/Answers.php';
        file_put_contents($contract, '<?php namespace App; interface Indexed extends \\ArrayAccess {}');
        file_put_contents($implementation, '<?php namespace App; class Answers implements Indexed { public function offsetSet($offset, $value, $extra = null) {} }');

        try {
            foreach ([[$contract, $implementation], [$implementation, $contract]] as $files) {
                $result = (new Runner)->check($files, RuleCatalog::standard());
                $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_unused_parameters')->values();
                self::assertCount(1, $findings);
                self::assertSame($implementation, $findings[0]->file);
                self::assertStringContainsString('$extra', $findings[0]->message);
            }
        } finally {
            unlink($contract);
            unlink($implementation);
            rmdir($directory);
        }
    }

    public function testStandardRunnerResolvesNativeContractsWithoutAutoloadingApplicationCode(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-native-contracts-');
        self::assertIsString($path);
        file_put_contents($path, '<?php class Answers implements \\ArrayAccess { public function offsetSet($offset, $value) { throw new \\LogicException; } public function offsetUnset($offset) { throw new \\LogicException; } } class Local extends SodaUnloadedParent { private function offsetSet($offset, $value) {} }');
        $autoloaded = [];
        $autoload = static function (string $class) use (&$autoloaded): void {
            $autoloaded[] = $class;
        };
        spl_autoload_register($autoload);

        try {
            $result = (new Runner)->check([$path], RuleCatalog::standard());
            $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_unused_parameters')->values();
            self::assertCount(2, $findings);
            self::assertSame('Local', $findings[0]->class);
            self::assertSame('Local', $findings[1]->class);
            self::assertNotContains('SodaUnloadedParent', $autoloaded);
        } finally {
            spl_autoload_unregister($autoload);
            unlink($path);
        }
    }

    public function testAnonymousClassesPreserveOnlyInheritedPositions(): void
    {
        $source = '<?php interface Caster { function get($model, $key); } $caster = new class implements Caster { function get($model, $key) {} };';
        self::assertSame([], $this->findings($source));
        $extra = str_replace('function get($model, $key) {}', 'function get($model, $key, $extra = null) {}', $source);
        $findings = $this->findings($extra);
        self::assertCount(1, $findings);
        self::assertStringContainsString('$extra', $findings[0]->message);
        self::assertSame([], $this->findings('<?php abstract class BaseCaster { abstract function get($input); } $caster = new class extends BaseCaster { function get($input) {} };'));
        self::assertCount(2, $this->findings('<?php $caster = new class { function get($model, $key) {} };'));
        self::assertCount(1, $this->findings('<?php interface Caster { function get($input); } class Outer implements Caster { function get($input) { return new class { function get($input) {} }; } }'));
    }

    public function testStandardRunnerSeparatesAnonymousContractsAcrossFiles(): void
    {
        $directory = sys_get_temp_dir().'/soda-anonymous-contracts-'.bin2hex(random_bytes(6));
        mkdir($directory);
        $contract = $directory.'/Contract.php';
        $first = $directory.'/First.php';
        $second = $directory.'/Second.php';
        file_put_contents($contract, '<?php interface FirstContract { function run($input); } interface OtherContract {}');
        file_put_contents($first, '<?php $item = new class implements FirstContract { function run($input) {} };');
        file_put_contents($second, '<?php $item = new class implements OtherContract { function run($input) {} };');

        try {
            foreach ([[$first, $second, $contract], [$contract, $second, $first]] as $files) {
                $result = (new Runner)->check($files, RuleCatalog::standard());
                $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_unused_parameters')->values();
                self::assertCount(1, $findings);
                self::assertSame($second, $findings[0]->file);
            }
        } finally {
            unlink($contract);
            unlink($first);
            unlink($second);
            rmdir($directory);
        }
    }

    public function testCallbackPositionsBeforeLastReadAreRequired(): void
    {
        foreach ([
            'function ($type, $buffer) { return $buffer; }',
            'fn ($type, $buffer) => $buffer',
            'function ($app, $name, $config) { return $config; }',
        ] as $callback) {
            self::assertSame([], $this->findings('<?php consume('.$callback.');'));
        }
        self::assertCount(1, $this->findings('<?php consume(fn ($first, $used, $last) => $used);'));
        self::assertCount(2, $this->findings('<?php consume(fn ($first, $last) => 1);'));
        self::assertCount(1, $this->findings('<?php function own($unused, $used) { return $used; }'));
        self::assertCount(2, $this->findings('<?php consume(fn ($unused, $overwritten) => $overwritten = 1);'));
    }

    #[TestWith(['dir_opendir', '$path, $options'])]
    #[TestWith(['mkdir', '$path, $mode, $options'])]
    #[TestWith(['rename', '$from, $to'])]
    #[TestWith(['rmdir', '$path, $options'])]
    #[TestWith(['stream_cast', '$type'])]
    #[TestWith(['stream_lock', '$operation'])]
    #[TestWith(['stream_read', '$count'])]
    #[TestWith(['stream_truncate', '$size'])]
    #[TestWith(['stream_write', '$data'])]
    #[TestWith(['unlink', '$path'])]
    public function testStreamHookChecksOnlyAdditionalParameters(string $hook, string $parameters): void
    {
        $source = '<?php class Stream { public function '.$hook.'('.$parameters.', $extra = null) {} }';
        $findings = $this->findings($source.' stream_wrapper_register("demo", Stream::class);');
        self::assertCount(1, $findings);
        self::assertStringContainsString('$extra', $findings[0]->message);
        self::assertCount(substr_count($parameters, '$') + 1, $this->findings($source));
    }

    #[TestWith(['stream_wrapper_register'])]
    #[TestWith(['stream_register_wrapper'])]
    public function testLocalFunctionCannotRegisterAStream(string $register): void
    {
        $source = '<?php namespace App; class Stream { public function stream_read($count) {} }';
        $local = 'function '.$register.'(...$args) { return $args; }';
        $call = $register.'("demo", Stream::class);';

        self::assertCount(1, $this->findings($source.$call.$local));
        self::assertSame([], $this->findings($source.'\\'.$call.$local));
        self::assertSame([], $this->findings($source.$call));
    }

    #[TestWith(['function register() { stream_wrapper_register("demo", __CLASS__); }', 1])]
    #[TestWith(['function register() { stream_wrapper_register("demo", Stream::class); }', 0])]
    #[TestWith(['(static function () { stream_wrapper_register("demo", __CLASS__); })();', 0])]
    public function testStreamRegistrationUsesTheLexicalClassScope(string $registration, int $expected): void
    {
        $source = '<?php class Stream {
            public function stream_read($count) {}
            public static function boot() { '.$registration.' }
        }';

        self::assertCount($expected, $this->findings($source));
    }

    public function testRegisteredNativeStreamHooksPreserveOnlyNativePositions(): void
    {
        $hooks = 'public function stream_open($path, $mode, $options, &$opened) {} public function stream_set_option($option, $one, $two) {} public function url_stat($path, $flags) {}';
        self::assertCount(9, $this->findings('<?php class Stream { '.$hooks.' }'));
        self::assertSame([], $this->findings('<?php class Stream { '.$hooks.' public static function register() { stream_wrapper_register("test", __CLASS__); } }'));
        self::assertCount(1, $this->findings('<?php class Stream { public function url_stat($path, $flags, $extra) {} public static function register() { stream_wrapper_register("test", __CLASS__); } }'));
        self::assertCount(2, $this->findings('<?php class Stream { public function url_stat($path, $flags) {} public function other() { return new class { public function register() { stream_wrapper_register("test", __CLASS__); } }; } }'));
    }

    public function testPackageInterfaceContractDoesNotNeedAnInstalledAutoloader(): void
    {
        $root = sys_get_temp_dir().'/soda-package-inputs-'.bin2hex(random_bytes(6));
        mkdir($root.'/src', recursive: true);
        $manifest = $root.'/composer.json';
        $scope = $root.'/src/Scope.php';
        $own = $root.'/src/OwnScope.php';
        file_put_contents($manifest, json_encode(['autoload' => ['psr-4' => ['App\\' => 'src/']]], JSON_THROW_ON_ERROR));
        file_put_contents($scope, '<?php namespace App; throw new \\RuntimeException("Must not execute"); interface Scope { public function apply($value); }');
        file_put_contents($own, '<?php namespace App; class OwnScope implements Scope { public function apply($value, $extra = null) {} }');

        try {
            $result = (new Runner)->check([$own], [new NoUnusedParameters]);
            self::assertCount(1, $result->violations);
            self::assertStringContainsString('$extra', $result->violations[0]->message);
        } finally {
            foreach ([$manifest, $scope, $own] as $path) {
                unlink($path);
            }
            rmdir($root.'/src');
            rmdir($root);
        }
    }

    public function testOnlyConfiguredContractsSurviveAcrossProjects(): void
    {
        $rule = new NoUnusedParameters(contracts: ['APP\JOB::HANDLE', 'app\job::handle']);
        foreach ([' extends MissingBase' => [], '' => ['run']] as $parent => $expected) {
            $source = '<?php namespace App; class Job'.$parent.' {
                public function handle($event) {}
                public function run($input) {}
            }';
            $file = new FileFacts('job.php', $source, $this->parsePhpFile($source), []);
            self::assertSame($expected, array_column([...$rule->checkFile($file)], 'method'));
        }
    }

    public function testStandardRunnerRequiresCompleteInheritedContracts(): void
    {
        $root = sys_get_temp_dir().'/soda-unknown-inputs-'.bin2hex(random_bytes(6));
        mkdir($root);
        $contract = $root.'/Contracts.php';
        $own = $root.'/Workers.php';
        file_put_contents($contract, '<?php namespace App; interface EmptyContract {} interface KnownContract { public function run($value); } interface UnresolvedContract extends \Missing\Protocol {} trait SharedWorker { public function shared($value) {} }');
        file_put_contents($own, '<?php namespace App; class UnknownWorker implements UnresolvedContract { use SharedWorker; public function run($value) {} private function own($private) {} } class OwnWorker implements EmptyContract { public function run($owned) {} } class KnownWorker implements KnownContract { public function run($value, $extra = null) {} } class UnknownConstructor extends \Missing\ParentType { public function __construct($input) {} } class OwnConstructor { public function __construct($input) {} }');
        $autoloaded = [];
        $autoload = static function (string $class) use (&$autoloaded): void {
            $autoloaded[] = $class;
        };
        spl_autoload_register($autoload);

        try {
            foreach ([[$contract, $own], [$own, $contract]] as $paths) {
                $result = (new Runner)->check($paths, RuleCatalog::standard());
                self::assertSame([], $result->violations->filter(static fn ($violation): bool => $violation->rule === 'parse_error')->all());
                $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_unused_parameters')->values();
                self::assertCount(4, $findings);
                self::assertSame(['own', 'run', 'run', '__construct'], $findings->map(static fn ($violation): ?string => $violation->method)->all());
                self::assertStringContainsString('$extra', $findings[2]->message);
            }
            self::assertSame([], $autoloaded);
        } finally {
            spl_autoload_unregister($autoload);
            unlink($contract);
            unlink($own);
            rmdir($root);
        }
    }

    #[DataProvider('inheritedCompleteness')]
    public function testMissingDeclarationsDoNotProveOwnedSignatures(string $source, int $expected): void
    {
        self::assertCount($expected, $this->findings('<?php '.$source));
    }

    public static function inheritedCompleteness(): iterable
    {
        yield 'unknown interface constructor' => ['class Record implements ExternalContract { public function __construct($input) {} }', 0];
        yield 'unknown parent constructor' => ['class Record extends ExternalRecord { public function __construct($input) {} }', 0];
        yield 'private constructor remains owned' => ['class Record extends ExternalRecord { private function __construct($input) {} }', 1];
        yield 'unknown parent through a known ancestor' => ['class Base extends ExternalRecord {} class Record extends Base { protected function run($input) {} }', 0];
        yield 'unknown trait requirement' => ['class Record { use ExternalTrait; public function run($input) {} }', 0];
        yield 'same method on an independent class remains owned' => ['class Unknown implements ExternalContract { public function run($input) {} } class Own { public function run($input) {} }', 1];
        yield 'known empty interface constructor remains owned' => ['interface Contract {} class Record implements Contract { public function __construct($input) {} }', 1];
        yield 'known empty parent remains owned' => ['class Base {} class Record extends Base { protected function run($input) {} }', 1];
        yield 'known empty cyclic ancestry remains owned' => ['interface First extends Second {} interface Second extends First {} class Record implements First { public function run($input) {} }', 1];
        yield 'cycle with missing ancestor is incomplete' => ['interface First extends Second {} interface Second extends First, ExternalContract {} class Record implements First { public function run($input) {} }', 0];
        yield 'anonymous unknown interface' => ['$record = new class implements ExternalContract { public function run($input) {} };', 0];
        yield 'trait input required by one unresolved consumer' => ['trait Shared { public function run($input) {} } class Unknown implements ExternalContract { use Shared; } class Own { use Shared; }', 0];
        yield 'private trait input remains owned' => ['trait Shared { private function run($input) {} } class Unknown implements ExternalContract { use Shared; }', 1];
    }

    #[DataProvider('factoryReturnDeclarations')]
    public function testObservedFactoryDispatchPreservesOnlyItsFamilyAndSlots(string $declaration, string $imports = 'use Contracts\\Handler as Selected;'): void
    {
        $root = sys_get_temp_dir().'/soda-dispatch-inputs-'.bin2hex(random_bytes(6));
        mkdir($root);
        $base = $root.'/Base.php';
        $dispatch = $root.'/Dispatch.php';
        $handlers = $root.'/Handlers.php';
        file_put_contents($base, '<?php namespace Contracts; abstract class Handler {} abstract class OtherHandler {}');
        file_put_contents($dispatch, '<?php namespace App; '.$imports.' final class Dispatcher { public function dispatch(string $class, object $node) { $handler = $this->make($class); return $handler->resolve($node); } '.$declaration.' { return new $class; } } final class OtherFactory { public function make(string $class): \\Contracts\\OtherHandler { return new $class; } }');
        file_put_contents($handlers, '<?php namespace App; final class Quiet extends \\Contracts\\Handler { public function resolve(object $node, $extra = null) { return 1; } public function own($unused) {} } final class Standalone { public function resolve($input) {} } final class Other extends \\Contracts\\OtherHandler { public function resolve($input) {} }');

        try {
            foreach ([[$base, $dispatch, $handlers], [$handlers, $dispatch, $base]] as $paths) {
                $result = (new Runner)->check($paths, RuleCatalog::standard());
                self::assertSame([], $result->violations->filter(static fn ($violation): bool => $violation->rule === 'parse_error')->all());
                $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_unused_parameters')->values();
                self::assertCount(4, $findings);
                self::assertStringContainsString('$extra', $findings[0]->message);
                self::assertSame(['App\\Quiet', 'App\\Quiet', 'App\\Standalone', 'App\\Other'], $findings->map(static fn ($violation): ?string => $violation->class)->all());
            }
        } finally {
            foreach ([$base, $dispatch, $handlers] as $path) {
                unlink($path);
            }
            rmdir($root);
        }
    }

    public static function factoryReturnDeclarations(): iterable
    {
        yield 'native bound' => ['private function make(string $class): Selected'];
        yield 'Psalm documented bound' => ['/** @psalm-return Selected */ private function make(string $class)'];
        yield 'PHPStan documented bound' => ['/** @phpstan-return Selected */ private function make(string $class)'];
        yield 'aliased documented bound' => ['/** @return Selected */ private function make(string $class)'];
        yield 'qualified documented bound' => ['/** @return \\Contracts\\Handler */ private function make(string $class)'];
        yield 'grouped import' => ['/** @return Selected */ private function make(string $class)', 'use Contracts\\{Handler as Selected};'];
    }

    #[DataProvider('factoryBindingCases')]
    public function testFactoryDispatchBindingBoundaries(string $binding, string $factory, string $invocation, int $expected): void
    {
        $source = '<?php namespace Sample; use Sample\Bound as Основа; abstract class Bound {} class Known extends Bound { public function resolve($input) { return $input; } } class Quiet extends Bound { public function resolve($unused, $extra = null) {} } class Other { public function resolve($input) { return $input; } } final class Dispatch { public function run($class, $node) { '.$binding.' return '.$invocation.'; } '.$factory.' }';
        $path = tempnam(sys_get_temp_dir(), 'soda-dispatch-binding-');
        file_put_contents($path, $source);

        try {
            $result = (new Runner)->check([$path], RuleCatalog::standard());
            self::assertSame([], $result->violations->filter(static fn ($violation): bool => $violation->rule === 'parse_error')->all());
            $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_unused_parameters' && $violation->class === 'Sample\\Quiet')->values();
            self::assertCount($expected, $findings);
            self::assertStringContainsString('$extra', $findings[$expected - 1]->message);
        } finally {
            unlink($path);
        }
    }

    public static function factoryBindingCases(): iterable
    {
        $factory = 'private function make($class): Bound { return new $class; }';
        $binding = '$handler = $this->make($class);';
        $call = '$handler->resolve($node)';
        yield 'comment after open construction' => [$binding, 'private function make($class): Bound { return new $class; /* done */ }', $call, 1];
        yield 'quoted factory' => ['$handler = $this->{"MAKE"}($class);', $factory, $call, 1];
        yield 'quoted receiver method' => [$binding, $factory, '$handler?->{"RESOLVE"}($node)', 1];
        yield 'quoted named argument' => [$binding, $factory, '$handler->{"resolve"}(node: $node)', 2];
        yield 'quoted callable reference' => [$binding, $factory, '$handler->{"resolve"}(...)', 2];
        yield 'nullsafe receiver' => [$binding, $factory, '$handler?->resolve($node)', 1];
        yield 'nullsafe factory' => ['$handler = $this?->make($class);', $factory, $call, 1];
        yield 'nullsafe named argument' => [$binding, $factory, '$handler?->resolve(node: $node)', 2];
        yield 'open dynamic input' => [$binding, $factory, $call, 1];
        yield 'direct finite class' => ['$handler = $this->make(Known::class);', $factory, $call, 2];
        yield 'finite caller alias' => ['$class = Known::class; '.$binding, $factory, $call, 2];
        yield 'finite factory alias chain' => [$binding, 'private function make($class): Bound { $selected = Known::class; $class = $selected; return new $class; }', $call, 2];
        yield 'omitted finite default' => ['$handler = $this->make();', 'private function make($class = Known::class): Bound { return new $class; }', $call, 2];
        yield 'concrete factory' => [$binding, 'private function make($class): Bound { return new Known; }', $call, 2];
        yield 'unreachable computed return' => [$binding, 'private function make($class): Bound { return new Known; return new $class; }', $call, 2];
        yield 'class used as array key' => ['$seen = [$class => true]; '.$binding, $factory, $call, 1];
        yield 'class used as destructuring key' => ['[$class => $entry] = rows(); '.$binding, $factory, $call, 1];
        yield 'class stored by reference' => ['$seen = [&$class]; '.$binding, $factory, $call, 2];
        yield 'receiver copied to array' => [$binding.' $seen = [$handler];', $factory, $call, 1];
        yield 'receiver stored by reference' => [$binding.' $seen = [&$handler];', $factory, $call, 2];
        yield 'receiver overwritten by destructuring' => [$binding.' [$handler] = replacements();', $factory, $call, 2];
        yield 'receiver read by iteration' => [$binding.' foreach ($handler as $entry) {}', $factory, $call, 1];
        yield 'receiver iterated by reference' => [$binding.' foreach ($handler as &$entry) {}', $factory, $call, 2];
        yield 'receiver replaced by loop value' => [$binding.' foreach (rows() as $handler) {}', $factory, $call, 2];
        yield 'receiver replaced by loop key' => [$binding.' foreach (rows() as $handler => $entry) {}', $factory, $call, 2];
        yield 'receiver reassignment' => [$binding.' $handler = new Other;', $factory, $call, 2];
        yield 'conditional receiver reassignment' => [$binding.' if ($node) { $handler = new Other; }', $factory, $call, 2];
        yield 'unknown reference escape' => [$binding.' rebind($handler);', $factory, $call, 2];
        yield 'reference alias' => [$binding.' $alias =& $handler; $alias = new Other;', $factory, $call, 2];
        yield 'reference capture' => [$binding.' $later = function () use (&$handler) { $handler = new Other; }; $later();', $factory, $call, 2];
        yield 'independent nested reference capture' => [$binding.' $object = new class { function operation() { $handler = null; return function () use (&$handler) {}; } };', $factory, $call, 1];
        yield 'shadowed nested reference capture' => [$binding.' $later = function ($handler) { return function () use (&$handler) {}; };', $factory, $call, 1];
        yield 'nested value capture' => [$binding.' $later = function () use ($handler) { return function () use (&$handler) {}; };', $factory, $call, 1];
        yield 'nested reference capture chain' => [$binding.' $later = function () use (&$handler) { return function () use (&$handler) {}; };', $factory, $call, 2];
        yield 'variable variable write' => [$binding.' $name = "handler"; $$name = new Other;', $factory, $call, 2];
        yield 'qualified extraction' => [$binding.' \Library\extract(["handler" => new Other]);', $factory, $call, 1];
        yield 'local symbol-table extraction' => [$binding.' extract(["handler" => new Other]);', $factory, $call, 2];
        yield 'mixed case extraction' => [$binding.' \ExTrAcT(["handler" => new Other]);', $factory, $call, 2];
        yield 'first class extract callable' => [$binding.' extract(...);', $factory, $call, 1];
        yield 'included local scope' => [$binding.' include "binding.php";', $factory, $call, 2];
        yield 'evaluated local scope' => [$binding.' eval($class);', $factory, $call, 2];
        yield 'unrelated nested include' => [$binding.' $later = function () { include "binding.php"; };', $factory, $call, 1];
        yield 'named actual argument' => [$binding, $factory, '$handler->resolve(unused: $node)', 2];
        yield 'unpacked actual arguments' => [$binding, $factory, '$handler->resolve(...[$node])', 2];
        yield 'first-class callable reference' => [$binding, $factory, '$handler->resolve(...)', 2];
        yield 'guard without invocation' => [$binding, $factory, 'method_exists($handler, "resolve")', 2];
        yield 'nested shadowed receiver invocation' => [$binding, $factory, 'function ($handler) use ($node) { return $handler->resolve($node); }', 2];
        yield 'native qualified guard' => [$binding.' \\method_exists($handler, "resolve");', $factory, $call, 1];
        yield 'native fallback guard' => [$binding.' method_exists($handler, "resolve");', $factory, $call, 1];
        yield 'shadowed fallback guard' => [$binding.' method_exists($handler, "resolve");', $factory.' function unrelated() { function method_exists(&$handler, $method) { $handler = new Other; } }', $call, 2];
        yield 'unknown factory result' => [$binding, 'private function make($class) { return new $class; }', $call, 2];
        yield 'spaced union' => [$binding, '/** @phpstan-return Bound | Other */ private function make($class) { return new $class; }', $call, 2];
        yield 'spaced intersection' => [$binding, '/** @psalm-return Bound & Other */ private function make($class) { return new $class; }', $call, 2];
        yield 'CR factory return' => [$binding, "/**\r * @return Bound\r */".' private function make($class) { return new $class; }', $call, 1];
        yield 'multiline union' => [$binding, "/**\n * @return Bound\n * | Other\n */".' private function make($class) { return new $class; }', $call, 2];
        yield 'namespace-relative factory bound' => [$binding, '/** @return namespace\\Bound */ private function make($class) { return new $class; }', $call, 1];
        yield 'namespace-relative name bypasses aliases' => [$binding, '/** @return namespace\\Основа */ private function make($class) { return new $class; }', $call, 2];
        yield 'non-ASCII factory alias' => [$binding, '/** @return Основа */ private function make($class) { return new $class; }', $call, 1];
        yield 'return mentioned before actual tag' => [$binding, "/** See @return Other in the old API.\n * @return Bound\n */".' private function make($class) { return new $class; }', $call, 1];
        yield 'return tag in an example does not set a bound' => [$binding, "/**\n * ```php\n * @return Bound\n * ```\n */".' private function make($class) { return new $class; }', $call, 2];
        yield 'real return tag after an example sets the bound' => [$binding, "/**\n * ~~~text\n * @return Other\n * ~~~~\n * @return Bound\n */".' private function make($class) { return new $class; }', $call, 1];
        yield 'empty return tag still conflicts with a real bound' => [$binding, "/**\n * @return\n * @return Bound\n */".' private function make($class) { return new $class; }', $call, 2];
        yield 'return mentioned in description' => [$binding, '/** @psalm-return Bound See @return Other in the parent. */ private function make($class) { return new $class; }', $call, 1];
        yield 'conflict with compound bound' => [$binding, "/** @return Bound\n * @phpstan-return Other|Bound\n */".' private function make($class) { return new $class; }', $call, 2];
        yield 'conflicting factory declarations' => [$binding, "/**\n * @phpstan-return Bound\n * @return Other\n */".' private function make($class) { return new $class; }', $call, 2];
        yield 'wrong documented family' => [$binding, '/** @return Other */ private function make($class) { return new $class; }', $call, 2];
        yield 'prose is not a return annotation' => [$binding, '/** Mention @return Bound in explanatory prose. */ private function make($class) { return new $class; }', $call, 2];
        yield 'unknown native union' => [$binding, 'private function make($class): Bound|Other { return new $class; }', $call, 2];
    }

    public function testVirtualDocumentedFactoriesPreserveSelectedTraitSlotsAcrossBranches(): void
    {
        $root = sys_get_temp_dir().'/soda-virtual-inputs-'.bin2hex(random_bytes(6));
        mkdir($root);
        $base = $root.'/Contracts.php';
        $dispatch = $root.'/Dispatcher.php';
        $handlers = $root.'/Handlers.php';
        file_put_contents($base, '<?php namespace Contracts; abstract class Handler {}');
        file_put_contents($dispatch, <<<'PHP'
<?php
namespace App;
use Contracts\Handler as Selected;
class Dispatcher {
    public function dispatch(object $node) {
        $handler = $this->make($node);
        try {
            if (condition()) {
                return method_exists($handler, 'resolveForCondition') ? $handler->resolveForCondition($node) : null;
            }
            return $handler->resolve($node);
        } catch (\Throwable $error) {
            return null;
        }
    }
    /** @return Selected */
    protected function make(object $node) {
        $class = $this->choose($node);
        return new $class;
    }
    /** @return class-string<Selected> */
    protected function choose(object $node) { return classNameFor($node); }
}
PHP);
        file_put_contents($handlers, <<<'PHP'
<?php
namespace App;
trait SharedBody { public function resolve($input, $extra = null) {} }
trait ExcludedBody { public function resolve($excluded) {} }
trait HiddenBody { public function resolve($hidden) {} }
trait ReplacedBody { public function resolve($replaced) {} }
class Quiet extends \Contracts\Handler {
    use SharedBody, ExcludedBody {
        SharedBody::resolve insteadof ExcludedBody;
        SharedBody::resolve as resolveForCondition;
    }
}
class Hidden extends \Contracts\Handler { use HiddenBody { resolve as private; } }
class Replaced extends \Contracts\Handler {
    use ReplacedBody;
    public function resolve($input) { return $input; }
}
PHP);
        $autoloaded = [];
        $autoload = static function (string $class) use (&$autoloaded): void {
            $autoloaded[] = $class;
        };
        spl_autoload_register($autoload);

        try {
            foreach ([[$base, $dispatch, $handlers], [$handlers, $dispatch, $base]] as $paths) {
                $result = (new Runner)->check($paths, RuleCatalog::standard());
                self::assertSame([], $result->violations->filter(static fn ($violation): bool => $violation->rule === 'parse_error')->all());
                $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_unused_parameters')->values();
                self::assertCount(4, $findings);
                self::assertSame(['App\\SharedBody', 'App\\ExcludedBody', 'App\\HiddenBody', 'App\\ReplacedBody'], $findings->map(static fn ($violation): ?string => $violation->class)->all());
                self::assertStringContainsString('$extra', $findings[0]->message);
            }
            self::assertSame([], $autoloaded);
        } finally {
            spl_autoload_unregister($autoload);
            foreach ([$base, $dispatch, $handlers] as $path) {
                unlink($path);
            }
            rmdir($root);
        }
    }

    public function testInterpolatedOwnDispatchPreservesOnlySelectedTraitPositions(): void
    {
        $root = sys_get_temp_dir().'/soda-own-inputs-'.bin2hex(random_bytes(6));
        mkdir($root);
        $dispatch = $root.'/Dispatch.php';
        $steps = $root.'/Steps.php';
        file_put_contents($dispatch, '<?php namespace App; trait Dispatch { public function run($kind, $input) { $method = "render{$kind}"; return $this->$method($input); } } class Printer { use Dispatch, Steps; } class Standalone { protected function renderSkip($unrelated) {} }');
        file_put_contents($steps, '<?php namespace App; trait Steps { protected function renderSkip($unused, $extra = null) {} protected function other($unrelated) {} }');

        try {
            foreach ([[$dispatch, $steps], [$steps, $dispatch]] as $paths) {
                $result = (new Runner)->check($paths, RuleCatalog::standard());
                self::assertSame([], $result->violations->filter(static fn ($violation): bool => $violation->rule === 'parse_error')->all());
                $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_unused_parameters')->values();
                self::assertCount(3, $findings);
                $messages = $findings->map(static fn ($violation): string => $violation->message)->all();
                self::assertCount(1, array_filter($messages, static fn (string $message): bool => str_contains($message, '$extra')));
                self::assertCount(2, array_filter($messages, static fn (string $message): bool => str_contains($message, '$unrelated')));
            }
        } finally {
            unlink($dispatch);
            unlink($steps);
            rmdir($root);
        }
    }

    #[DataProvider('collaboratorCases')]
    public function testCollaboratorDispatchFollowsOpenNativeFields(string $caller, int $expected, int $expectedCaller = 0): void
    {
        $root = sys_get_temp_dir().'/soda-collaborator-inputs-'.bin2hex(random_bytes(6));
        mkdir($root);
        $targets = $root.'/Targets.php';
        $dispatch = $root.'/Dispatch.php';
        file_put_contents($targets, '<?php namespace App; abstract class Grammar {} class Known extends Grammar { public function compileSkip($input) { return $input; } } class Quiet extends Grammar { public function compileSkip($unused, $extra = null) {} } class Unrelated { public function compileSkip($unused) {} }');
        file_put_contents($dispatch, '<?php namespace App; '.$caller);

        try {
            foreach ([[$targets, $dispatch], [$dispatch, $targets]] as $paths) {
                $result = (new Runner)->check($paths, RuleCatalog::standard());
                self::assertSame([], $result->violations->filter(static fn ($violation): bool => $violation->rule === 'parse_error')->all());
                $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_unused_parameters' && in_array($violation->class, ['App\\Quiet', 'App\\Unrelated'], true))->values();
                self::assertCount($expected, $findings);
                self::assertCount(1, $findings->filter(static fn ($violation): bool => str_contains($violation->message, '$extra')));
                self::assertCount(1, $findings->filter(static fn ($violation): bool => $violation->class === 'App\\Unrelated'));
                self::assertCount($expectedCaller, $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_unused_parameters' && $violation->class === 'App\\Blueprint' && $violation->method === 'compileSkip'));
            }
        } finally {
            unlink($targets);
            unlink($dispatch);
            rmdir($root);
        }
    }

    public static function collaboratorCases(): iterable
    {
        $field = 'private Grammar $grammar;';
        $constructor = 'public function __construct(Grammar $grammar) { $this->grammar = $grammar; }';
        $call = '$method = "compile".format($kind); return $this->grammar->$method($input);';
        $run = 'public function run($kind, $input) { '.$call.' }';
        yield 'nullsafe collaborator' => ['class Blueprint { '.$field.$constructor.str_replace('->$method', '?->$method', $run).' }', 2];
        yield 'parent field accepts grammar family' => ['class Blueprint extends Grammar { private parent $grammar; '.$constructor.$run.' }', 2];
        yield 'self field excludes sibling implementations' => ['class Blueprint extends Grammar { private self $grammar; '.$constructor.$run.' }', 3];
        yield 'native constructor field' => ['class Blueprint { '.$field.$constructor.$run.' }', 2];
        yield 'empty statement before constructor field assignment' => ['class Blueprint { '.$field.str_replace('{ $this', '{ /* retained */; $this', $constructor).$run.' }', 2];
        yield 'promoted constructor field' => ['class Blueprint { public function __construct(private Grammar $grammar) {} '.$run.' }', 2];
        $withSetter = static fn (string $parameter): string => 'class Source { protected $grammar; public function store(Grammar '.$parameter.') { $this->grammar = $grammar; return $this; } public function grammar() { return $this->grammar; } } class Blueprint { '.$field.' public function __construct(Source $source) { $this->grammar = $source->grammar(); } '.$run.' }';
        $known = 'public function known(Known $grammar) { $this->grammar = $grammar; }';
        $quiet = 'public function quiet(Quiet $grammar) { $this->grammar = $grammar; }';
        $withSetters = static fn (string $methods): string => 'class Source { protected Grammar $grammar; '.$methods.' public function grammar() { return $this->grammar; } } class Blueprint { '.$field.' public function __construct(Source $source) { $this->grammar = $source->grammar(); } '.$run.' }';
        yield 'only a sibling setter' => [$withSetters($known), 3];
        yield 'second setter accepts the receiver' => [$withSetters($known.$quiet), 2];
        yield 'first setter accepts the receiver' => [$withSetters($quiet.$known), 2];
        yield 'empty statement before setter field assignment' => [str_replace(') { $this->grammar = $grammar;', ') { /* retained */; $this->grammar = $grammar;', $withSetter('$grammar')), 2];
        yield 'comments after getter and setter' => [str_replace('; }', '; /* done */ }', $withSetter('$grammar')), 2];
        yield 'quoted getter' => [str_replace('$source->grammar()', '$source->{"GRAMMAR"}()', $withSetter('$grammar')), 2];
        yield 'quoted field' => [str_replace('$this->grammar', '$this->{"grammar"}', $withSetter('$grammar')), 2];
        yield 'quoted field preserves case' => [str_replace('return $this->grammar;', 'return $this->{"GRAMMAR"};', $withSetter('$grammar')), 3];
        yield 'nullsafe getter' => [str_replace('$source->grammar()', '$source?->grammar()', $withSetter('$grammar')), 2];
        yield 'getter backed by public native setter' => [$withSetter('$grammar'), 2];
        yield 'variadic setter cannot prove an object input' => [$withSetter('...$grammar'), 3];
        yield 'reference setter cannot prove an object input' => [$withSetter('&$grammar'), 3];
        yield 'typed backing field accepts native setter family' => ['class Source { protected Grammar $grammar; public function store(Grammar $grammar) { $this->grammar=$grammar; } public function grammar() { return $this->grammar; } } class Blueprint { '.$field.' public function __construct(Source $source) { $this->grammar=$source->grammar(); } '.$run.' }', 2];
        yield 'initialized readonly backing field rejects later setter' => ['class Source { protected readonly Grammar $grammar; public function __construct() { $this->grammar=new Known; } public function store(Grammar $grammar) { $this->grammar=$grammar; } public function grammar() { return $this->grammar; } } class Blueprint { '.$field.' public function __construct(Source $source) { $this->grammar=$source->grammar(); } '.$run.' }', 3];
        yield 'readonly class backing field rejects later setter' => ['readonly class Source { protected Grammar $grammar; public function __construct() { $this->grammar=new Known; } public function store(Grammar $grammar) { $this->grammar=$grammar; } public function grammar() { return $this->grammar; } } class Blueprint { '.$field.' public function __construct(Source $source) { $this->grammar=$source->grammar(); } '.$run.' }', 3];
        yield 'readonly backing constructor accepts open input' => ['class Source { protected readonly Grammar $grammar; public function __construct(Grammar $grammar) { $this->grammar=$grammar; } public function grammar() { return $this->grammar; } } class Blueprint { '.$field.' public function __construct(Source $source) { $this->grammar=$source->grammar(); } '.$run.' }', 2];
        yield 'trait readonly backing field rejects later setter' => ['trait Stored { protected readonly Grammar $grammar; public function __construct() { $this->grammar=new Known; } public function store(Grammar $grammar) { $this->grammar=$grammar; } public function grammar() { return $this->grammar; } } class Source { use Stored; } class Blueprint { '.$field.' public function __construct(Source $source) { $this->grammar=$source->grammar(); } '.$run.' }', 3];
        yield 'inherited readonly backing field rejects later setter' => ['class Stored { protected readonly Grammar $grammar; public function __construct() { $this->grammar=new Known; } public function store(Grammar $grammar) { $this->grammar=$grammar; } public function grammar() { return $this->grammar; } } class Source extends Stored {} class Blueprint { '.$field.' public function __construct(Source $source) { $this->grammar=$source->grammar(); } '.$run.' }', 3];
        yield 'readonly class constructor accepts open input' => ['readonly class Source { protected Grammar $grammar; public function __construct(Grammar $grammar) { $this->grammar=$grammar; } public function grammar() { return $this->grammar; } } class Blueprint { '.$field.' public function __construct(Source $source) { $this->grammar=$source->grammar(); } '.$run.' }', 2];
        yield 'promoted readonly backing constructor accepts open input' => ['class Source { public function __construct(private readonly Grammar $grammar) {} public function grammar() { return $this->grammar; } } class Blueprint { '.$field.' public function __construct(Source $source) { $this->grammar=$source->grammar(); } '.$run.' }', 2];
        yield 'commented promoted constructor' => ['class Source { public function __construct(private readonly Grammar $grammar) { /* wired */ } public function grammar() { return $this->grammar; } } class Blueprint { '.$field.' public function __construct(Source $source) { $this->grammar=$source->grammar(); } '.$run.' }', 2];
        yield 'promoted readonly backing constructor cannot initialize twice' => ['class Source { public function __construct(private readonly Grammar $grammar) { $this->grammar=$grammar; } public function grammar() { return $this->grammar; } } class Blueprint { '.$field.' public function __construct(Source $source) { $this->grammar=$source->grammar(); } '.$run.' }', 3];
        yield 'finite constructor' => ['class Blueprint { '.$field.' public function __construct() { $this->grammar = new Known; } '.$run.' }', 3];
        yield 'finite getter' => ['class Source { public function grammar(): Grammar { return new Known; } } class Blueprint { '.$field.' public function __construct(Source $source) { $this->grammar = $source->grammar(); } '.$run.' }', 3];
        yield 'private finite constructor' => ['class Blueprint { '.$field.' private function __construct(Grammar $grammar) { $this->grammar = $grammar; } public static function create() { return new self(new Known); } '.$run.' }', 3];
        yield 'property overwrite' => ['class Blueprint { '.$field.$constructor.' public function run($kind, $input) { $this->grammar = new Known; '.$call.' } }', 3];
        yield 'untyped field' => ['class Blueprint { private $grammar; '.$constructor.$run.' }', 3];
        yield 'wrong prefix' => ['class Blueprint { '.$field.$constructor.' public function run($kind, $input) { $method = "other".format($kind); return $this->grammar->$method($input); } }', 3];
        yield 'named invocation' => ['class Blueprint { '.$field.$constructor.' public function run($kind, $input) { $method = "compile".format($kind); return $this->grammar->$method(unused: $input); } }', 3];
        yield 'unpacked invocation' => ['class Blueprint { '.$field.$constructor.' public function run($kind, $input) { $method = "compile".format($kind); return $this->grammar->$method(...[$input]); } }', 3];
        yield 'first-class invocation' => ['class Blueprint { '.$field.$constructor.' public function run($kind, $input) { $method = "compile".format($kind); return $this->grammar->$method(...); } }', 3];
        yield 'prior stored-object alias mutation closes getter state' => ['final class Source { protected $grammar; public function store(Grammar $grammar) { $this->grammar=$grammar; } public function clear() { $this->grammar=new Known; return 1; } public function grammar() { return $this->grammar; } }class Blueprint { protected Grammar $grammar; public function __construct(Source $source) { $this->source=$source; $this->nonce=$this->source->clear();$this->grammar=$source->grammar(); } public function run($kind, $input) { $method="compile".format($kind); return $this->grammar->$method($input); } }', 3];
        yield 'narrow setter cannot donate broader siblings' => ['class Source { protected $grammar; public function store(Known $grammar) { $this->grammar=$grammar; } public function grammar() { return $this->grammar; } }class Blueprint { protected Grammar $grammar; public function __construct(Source $source) { $this->grammar=$source->grammar(); } public function run($kind, $input) { $method="compile".format($kind); return $this->grammar->$method($input); } }', 3];
        yield 'narrow constructor cannot donate broader siblings' => ['class Blueprint { private Grammar $grammar; public function __construct(Known $grammar) { $this->grammar=$grammar; } public function run($kind, $input) { $method="compile".format($kind); return $this->grammar->$method($input); } }', 3];
        yield 'collaborator protocol does not donate own caller method' => ['class Source { protected $grammar; public function store(Grammar $grammar) { $this->grammar = $grammar; } public function grammar() { return $this->grammar; } }class Blueprint { protected Grammar $grammar; public function __construct(Source $source) { $this->grammar=$source->grammar(); } public function run($kind, $input) { $method="compile".format($kind); return $this->grammar->$method($input); } public function compileSkip($unused) {} }', 2, 1];
        yield 'private inherited field is not readable in child caller' => ['class Stored { private Grammar $grammar; public function __construct(Grammar $grammar) { $this->grammar=$grammar; } } class Blueprint extends Stored { public function run($kind, $input) { $method="compile".format($kind); return $this->grammar->$method($input); } }', 3];
        yield 'child getter cannot read parent private setter slot' => ['class Stored { private $grammar; public function store(Grammar $grammar) { $this->grammar=$grammar; } } class Source extends Stored { public function grammar() { return $this->grammar; } }class Blueprint { protected Grammar $grammar; public function __construct(Source $source) { $this->grammar=$source->grammar(); } public function run($kind, $input) { $method="compile".format($kind); return $this->grammar->$method($input); } }', 3];
        yield 'child setter does not write inherited getter private slot' => ['class Stored { private $grammar; public function grammar() { return $this->grammar; } } class Source extends Stored { public function store(Grammar $grammar) { $this->grammar=$grammar; } }class Blueprint { protected Grammar $grammar; public function __construct(Source $source) { $this->grammar=$source->grammar(); } public function run($kind, $input) { $method="compile".format($kind); return $this->grammar->$method($input); } }', 3];
        yield 'required getter input cannot be omitted' => ['class Source { protected $grammar; public function store(Grammar $grammar) { $this->grammar=$grammar; } public function grammar($required) { return $this->grammar; } }class Blueprint { protected Grammar $grammar; public function __construct(Source $source) { $this->grammar=$source->grammar(); } public function run($kind, $input) { $method="compile".format($kind); return $this->grammar->$method($input); } }', 3];
        yield 'inherited caller retains original private field scope' => ['class Stored { private Grammar $grammar; public function __construct(Grammar $grammar) { $this->grammar=$grammar; } public function run($kind, $input) { $method="compile".format($kind); return $this->grammar->$method($input); } } class Blueprint extends Stored {}', 2];
        yield 'inherited getter and setter share parent private storage' => ['class Stored { private $grammar; public function store(Grammar $grammar) { $this->grammar=$grammar; } public function grammar() { return $this->grammar; } } class Source extends Stored {}class Blueprint { protected Grammar $grammar; public function __construct(Source $source) { $this->grammar=$source->grammar(); } public function run($kind, $input) { $method="compile".format($kind); return $this->grammar->$method($input); } }', 2];
        yield 'trait private backing field shares consuming scope' => ['trait Stored { private $grammar; public function store(Grammar $grammar) { $this->grammar=$grammar; } public function grammar() { return $this->grammar; } } class Source { use Stored; }class Blueprint { protected Grammar $grammar; public function __construct(Source $source) { $this->grammar=$source->grammar(); } public function run($kind, $input) { $method="compile".format($kind); return $this->grammar->$method($input); } }', 2];
        yield 'trait private collaborator field shares consuming scope' => ['class Source { protected $grammar; public function store(Grammar $grammar) { $this->grammar = $grammar; } public function grammar() { return $this->grammar; } }trait Stored { private Grammar $grammar; } class Blueprint { use Stored; public function __construct(Source $source) { $this->grammar=$source->grammar(); } public function run($kind, $input) { $method="compile".format($kind); return $this->grammar->$method($input); } }', 2];
        yield 'public setter still permits injection after finite construction' => ['class Source { protected $grammar; public function __construct() { $this->grammar=new Known; } public function store(Grammar $grammar) { $this->grammar=$grammar; } public function grammar() { return $this->grammar; } }class Blueprint { protected Grammar $grammar; public function __construct(Source $source) { $this->grammar=$source->grammar(); } public function run($kind, $input) { $method="compile".format($kind); return $this->grammar->$method($input); } }', 2];
        yield 'native prefix field narrows dependency to finite override' => ['class Source { protected $grammar; public function store(Grammar $grammar) { $this->grammar = $grammar; } public function grammar() { return $this->grammar; } }final class FiniteSource extends Source { public function grammar() { return new Known; } } class Blueprint { private FiniteSource $source; private Grammar $grammar; public function __construct(Source $source) { $this->source=$source; $this->grammar=$source->grammar(); } public function run($kind, $input) { $method="compile".format($kind); return $this->grammar->$method($input); } }', 3];
        yield 'matching native prefix field preserves dependency family' => ['class Source { protected $grammar; public function store(Grammar $grammar) { $this->grammar = $grammar; } public function grammar() { return $this->grammar; } }class Blueprint { private Source $source; private Grammar $grammar; public function __construct(Source $source) { $this->source=$source; $this->grammar=$source->grammar(); } public function run($kind, $input) { $method="compile".format($kind); return $this->grammar->$method($input); } }', 2];
        yield 'union prefix field narrows dependency to finite overrides' => ['class Source { protected $grammar; public function store(Grammar $grammar) { $this->grammar = $grammar; } public function grammar() { return $this->grammar; } }final class FiniteSource extends Source { public function grammar() { return new Known; } } final class OtherFiniteSource extends Source { public function grammar() { return new Known; } } class Blueprint { private FiniteSource|OtherFiniteSource $source; private Grammar $grammar; public function __construct(Source $source) { $this->source=$source; $this->grammar=$source->grammar(); } public function run($kind, $input) { $method="compile".format($kind); return $this->grammar->$method($input); } }', 3];
        yield 'duplicate prefix field cannot hide earlier narrowing' => ['class Source { protected $grammar; public function store(Grammar $grammar) { $this->grammar = $grammar; } public function grammar() { return $this->grammar; } }final class FiniteSource extends Source { public function grammar() { return new Known; } } class Blueprint { private FiniteSource $source; private Grammar $grammar; public function __construct(Source $source, FiniteSource $other) { $this->source=$source; $this->source=$other; $this->grammar=$source->grammar(); } public function run($kind, $input) { $method="compile".format($kind); return $this->grammar->$method($input); } }', 3];
        yield 'typed union backing field narrows public setter input' => ['class OtherKnown extends Grammar {} class Source { protected Known|OtherKnown $grammar; public function store(Grammar $grammar) { $this->grammar=$grammar; } public function grammar() { return $this->grammar; } }class Blueprint { protected Grammar $grammar; public function __construct(Source $source) { $this->grammar=$source->grammar(); } public function run($kind, $input) { $method="compile".format($kind); return $this->grammar->$method($input); } }', 3];
        $normal = 'if (method_exists($this->grammar, $method) || unknownRhs($method)) { return $this->grammar->$method($input); }';
        $guardCases = [
            'existing field contract without OR'             => ['return $this->grammar->$method($input);', false, '', 2],
            'nullsafe guarded collaborator'                  => [str_replace('->$method', '?->$method', $normal), true],
            'native exact receiver and selector'             => [$normal, true],
            'keyword OR skips fallback'                      => [str_replace(' || ', ' or ', $normal), true],
            'keyword AND evaluates fallback'                 => [str_replace(' || ', ' and ', $normal), false],
            'keyword XOR evaluates fallback'                 => [str_replace(' || ', ' xor ', $normal), false],
            'explicit global native exact guard'             => [str_replace('method_exists(', '\\method_exists(', $normal), true],
            'unknown RHS can throw or rebind but is skipped' => [str_replace('unknownRhs($method)', 'unknownRhs($method, function () use (&$method) { $method = "outside"; })', $normal), true],
            'different receiver'                             => [str_replace('method_exists($this->grammar,', 'method_exists($other,', $normal), false],
            'different selector'                             => [str_replace('method_exists($this->grammar, $method)', 'method_exists($this->grammar, $other)', $normal), false],
            'false branch invocation'                        => ['if (method_exists($this->grammar, $method) || unknownRhs($method)) {} else { return $this->grammar->$method($input); }', false],
            'escape before if'                               => ['unknownBefore($method); '.$normal, false],
            'escape inside then before invocation'           => [str_replace('{ return', '{ unknownBefore($method); return', $normal), false],
            'escape after invocation remains unsupported'    => [str_replace('return $this->grammar->$method($input);', '$result = $this->grammar->$method($input); unknownAfter($method); return $result;', $normal), false],
            'shadowed unqualified guard'                     => [$normal, false, 'function method_exists($object, &$method) { $method="outside"; return false; }'],
            'explicit custom guard'                          => [str_replace('method_exists(', '\\App\\method_exists(', $normal), false, 'function method_exists($object, &$method) { $method="outside"; return false; }'],
            'negated native guard'                           => [str_replace('if (method_exists(', 'if (! method_exists(', $normal), false],
            'AND requires RHS evaluation'                    => [str_replace(' || ', ' && ', $normal), false],
            'fallback is first operand'                      => ['if (unknownRhs($method) || method_exists($this->grammar, $method)) { return $this->grammar->$method($input); }', false],
            'named native guard arguments unsupported'       => [str_replace('method_exists($this->grammar, $method)', 'method_exists(object_or_class: $this->grammar, method: $method)', $normal), false],
            'unpacked native guard arguments unsupported'    => [str_replace('method_exists($this->grammar, $method)', 'method_exists(...[$this->grammar, $method])', $normal), false],
            'receiver overwritten before guard'              => ['$this->grammar = new Known; '.$normal, false],
        ];
        foreach ($guardCases as $name => $case) {
            [$body, $qualifies] = $case;
            $caller = ($case[2] ?? '').' class Blueprint { '.$field.$constructor.' public function run($kind, $input, $other) { $method="compile".format($kind); '.$body.' } }';
            yield 'short-circuit '.$name => [$caller, $case[3] ?? ($qualifies ? 2 : 3)];
        }

        yield 'source input overwritten' => ['class Source { protected $grammar; public function store(Grammar $grammar) { $this->grammar = $grammar; } public function grammar() { return $this->grammar; } } class Blueprint { '.$field.' public function __construct(Source $source) { $source = new Source; $this->grammar = $source->grammar(); } '.$run.' }', 3];
        yield 'setter input overwritten' => ['class Source { protected $grammar; public function store(Grammar $grammar) { $grammar = new Known; $this->grammar = $grammar; } public function grammar() { return $this->grammar; } } class Blueprint { '.$field.' public function __construct(Source $source) { $this->grammar = $source->grammar(); } '.$run.' }', 3];
        yield 'getter returns another field' => ['class Source { protected $grammar; protected $other; public function store(Grammar $grammar) { $this->grammar = $grammar; } public function grammar() { return $this->other; } } class Blueprint { '.$field.' public function __construct(Source $source) { $this->grammar = $source->grammar(); } '.$run.' }', 3];
    }

    #[DataProvider('nativeSelectorCases')]
    public function testNativeComputedDispatchPreservesOnlyInheritedPositions(string $body): void
    {
        $root = sys_get_temp_dir().'/soda-native-inputs-'.bin2hex(random_bytes(6));
        mkdir($root);
        $dispatch = $root.'/Grammar.php';
        $steps = $root.'/UuidGrammar.php';
        file_put_contents($dispatch, '<?php namespace App; abstract class Grammar { protected function getType($column) { '.$body.' } }');
        file_put_contents($steps, '<?php namespace App; class UuidGrammar extends Grammar { protected function typeUuid($unused, $extra = null) {} protected function other($unrelated) {} } class Standalone { protected function typeUuid($unrelated) {} }');

        try {
            foreach ([[$dispatch, $steps], [$steps, $dispatch]] as $paths) {
                $result = (new Runner)->check($paths, RuleCatalog::standard());
                self::assertSame([], $result->violations->filter(static fn ($violation): bool => $violation->rule === 'parse_error')->all());
                $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_unused_parameters')->values();
                self::assertCount(3, $findings);
                $messages = $findings->map(static fn ($violation): string => $violation->message)->all();
                self::assertCount(1, array_filter($messages, static fn (string $message): bool => str_contains($message, '$extra')));
                self::assertCount(2, array_filter($messages, static fn (string $message): bool => str_contains($message, '$unrelated')));
            }
        } finally {
            unlink($dispatch);
            unlink($steps);
            rmdir($root);
        }
    }

    public static function nativeSelectorCases(): iterable
    {
        yield 'direct concatenation' => ["return \$this->{'type'.ucfirst(\$column->type)}(\$column);"];
        yield 'opaque formatter' => ["return \$this->{'type'.unknownFormatter(\$column->type)}(\$column);"];
        yield 'direct interpolation' => ['return $this->{"type{$column->type}"}($column);'];
        yield 'concatenated binding' => ["\$method = 'type'.ucfirst(\$column->type); return \$this->\$method(\$column);"];
        yield 'guarded concatenated binding' => ["if (method_exists(\$this, \$method = 'type'.ucfirst(\$column->type))) { return \$this->\$method(\$column); }"];
        yield 'nested statement-list binding' => ["foreach (\$column->types as \$type) { if (isset(\$column->\$type)) { \$method = 'type'.ucfirst(\$type); return \$this->\$method(\$column); } }"];
    }

    #[DataProvider('ownSelectorCases')]
    public function testOwnSelectorBoundaries(string $body, int $expected, string $consumers = 'class Printer { use Dispatch, Steps; }'): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-selector-inputs-');
        file_put_contents($path, '<?php namespace App; trait Dispatch { public function run($kind, $input, $other) { '.$body.' } } trait Steps { protected function renderSkip($unused, $extra = null) {} } '.$consumers);

        try {
            $result = (new Runner)->check([$path], RuleCatalog::standard());
            self::assertSame([], $result->violations->filter(static fn ($violation): bool => $violation->rule === 'parse_error')->all());
            $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_unused_parameters' && $violation->class === 'App\\Steps')->values();
            self::assertCount($expected, $findings);
            if ($expected !== 0) {
                self::assertStringContainsString('$extra', $findings[$expected - 1]->message);
            }
        } finally {
            unlink($path);
        }
    }

    public static function ownSelectorCases(): iterable
    {
        $binding = '$method = "render{$kind}";';
        $call = 'return $this->$method($input);';
        yield 'direct concatenation' => ["return \$this->{'render'.format(\$kind)}(\$input);", 1];
        yield 'nullsafe selector' => [$binding.' return $this?->$method($input);', 1];
        yield 'nullsafe unpacked selector' => [$binding.' return $this?->$method(...[$input]);', 2];
        yield 'direct wrong prefix' => ["return \$this->{'other'.format(\$kind)}(\$input);", 2];
        yield 'direct named invocation' => ["return \$this->{'render'.format(\$kind)}(unused: \$input);", 2];
        yield 'direct unpacked invocation' => ["return \$this->{'render'.format(\$kind)}(...[\$input]);", 2];
        yield 'first-class reference cannot form string suffix' => ["return \$this->{'render'.suffix(...)}(\$input);", 2];
        yield 'direct first-class reference' => ["return \$this->{'render'.format(\$kind)}(...);", 2];
        yield 'direct foreign receiver' => ["return \$other->{'render'.format(\$kind)}(\$input);", 2];
        yield 'direct nested invocation' => ["return function () use (\$kind, \$input) { return \$this->{'render'.format(\$kind)}(\$input); };", 2];
        yield 'closed concatenation' => ["return \$this->{'render'.'Other'}(\$input);", 2];
        yield 'closed numeric concatenation' => ["return \$this->{'render'. 1}(\$input);", 2];
        yield 'closed named constant input' => ['$kind = FIXED_KIND; return $this->{"render".$kind}($input);', 2];
        yield 'closed class constant input' => ['$kind = Options::FIXED_KIND; return $this->{"render".$kind}($input);', 2];

        yield 'closed concatenation input' => ["\$kind = 'Other'; return \$this->{'render'.\$kind}(\$input);", 2];
        yield 'closed concatenation alias' => ["\$suffix = 'Other'; \$kind = \$suffix; return \$this->{'render'.\$kind}(\$input);", 2];
        yield 'closed cast suffix' => ["return \$this->{'render'.(string)'Other'}(\$input);", 2];
        yield 'closed native choice' => ["return \$this->{'render'.(\$kind ? 'Other' : 'Also')}(\$input);", 2];
        yield 'goto bypasses binding' => ['goto invoke; '.$binding.' invoke: '.$call, 2];
        yield 'conditional literal keeps incoming selection open' => ["if (condition()) { \$kind = 'Other'; } return \$this->{'render'.\$kind}(\$input);", 1];
        yield 'later conditional write keeps selection open' => ["\$kind = 'Other'; if (condition()) { \$kind = \$other; } return \$this->{'render'.\$kind}(\$input);", 1];
        yield 'closed cast through binding' => ["\$kind = (string)'Other'; return \$this->{'render'.\$kind}(\$input);", 2];
        yield 'closed choice through binding' => ["\$kind = \$other ? 'Other' : 'Also'; return \$this->{'render'.\$kind}(\$input);", 2];
        yield 'closed native suffix binding' => ["\$kind = 'Al'.'so'; return \$this->{'render'.\$kind}(\$input);", 2];
        yield 'closed inline assignment' => ["return \$this->{'render'.(\$kind = 'Other')}(\$input);", 2];
        yield 'for initializer selects the method before the body' => ['for ($other = "render{$kind}"; $kind;) { return $this->$other($input); }', 1];
        yield 'for update does not select the method before the first iteration' => ['for (; $kind; $other = "render{$kind}") { return $this->$other($input); }', 2];
        yield 'same-block assignment' => ['if (condition()) { '.$binding.$call.' }', 1];
        yield 'assignment dominates nested later statement' => ['if (condition()) { '.$binding.' if (other()) { '.$call.' } }', 1];
        yield 'sibling branches do not dominate' => ['if (condition()) { '.$binding.' } else { '.$call.' }', 2];
        yield 'nested block overwrite' => ['if (condition()) { '.$binding.' $method = $kind; '.$call.' }', 2];
        yield 'block assignment after invocation' => ['if (condition()) { '.$call.$binding.' }', 2];
        yield 'bounded interpolation' => [$binding.$call, 1];
        yield 'native guard assignment' => ['if (method_exists($this, $method = "render{$kind}")) { '.$call.' }', 1];
        yield 'missing guard receiver' => ['if (method_exists($method = "render{$kind}")) { '.$call.' }', 2];
        yield 'extra guard argument' => ['if (method_exists($this, $method = "render{$kind}", true)) { '.$call.' }', 2];
        yield 'unknown named guard argument' => ['if (method_exists($this, name: $method = "render{$kind}")) { '.$call.' }', 2];
        yield 'repeated guard argument' => ['if (method_exists(method: "other", method: $method = "render{$kind}")) { '.$call.' }', 2];
        yield 'mixed guard arguments' => ['if (method_exists($this, method: $method = "render{$kind}")) { '.$call.' }', 1];
        yield 'named guard assignment' => ['if (method_exists(method: $method = "render{$kind}", object_or_class: $this)) { '.$call.' }', 1];
        yield 'native elseif guard assignment' => ['if (condition()) { return null; } elseif (method_exists($this, $method = "render{$kind}")) { '.$call.' }', 1];
        yield 'failed native guard body' => ['if (method_exists($this, $method = "render{$kind}")) { return null; } else { '.$call.' }', 2];
        yield 'wrong prefix' => ['$method = "other{$kind}";'.$call, 2];
        yield 'closed literal suffix' => ['$kind = "Other";'.$binding.$call, 2];
        yield 'closed aliased suffix' => ['$suffix = "Other"; $kind = $suffix;'.$binding.$call, 2];
        yield 'unbounded selector' => ['$method = $kind;'.$call, 2];
        yield 'selector overwrite' => [$binding.' $method = $kind;'.$call, 2];
        yield 'unknown selector escape' => [$binding.' change($method);'.$call, 2];
        yield 'selector reference capture' => [$binding.' $later = function () use (&$method) { $method = "other"; };'.$call, 2];
        yield 'selector symbol-table write' => [$binding.' extract($input);'.$call, 2];
        yield 'selector include scope' => [$binding.' include "selector.php";'.$call, 2];
        yield 'nested assignment is not an outer binding' => ['$later = function () use ($kind) { '.$binding.' };'.$call, 2];
        yield 'nested invocation is not an outer protocol' => [$binding.'return function () use ($method, $input) { '.$call.' };', 2];
        yield 'conditional binding does not dominate' => ['if (condition()) { '.$binding.' }'.$call, 2];
        yield 'assignment after call' => [$call.$binding, 2];
        yield 'another receiver' => [$binding.'return $other->$method($input);', 2];
        yield 'named invocation' => [$binding.'return $this->$method(unused: $input);', 2];
        yield 'unpacked invocation' => [$binding.'return $this->$method(...[$input]);', 2];
        yield 'first-class reference' => [$binding.'return $this->$method(...);', 2];
        yield 'guard without invocation' => ['return method_exists($this, $method = "render{$kind}");', 2];
        yield 'two observed slots' => [$binding.'return $this->$method($input, $kind);', 0];
        yield 'excluded caller body' => [$binding.$call, 2, 'class Printer { use Dispatch, Steps; public function run($kind, $input, $other) { return $input; } }'];
        yield 'excluded caller trait' => [$binding.$call, 2, 'trait OtherDispatch { public function run($kind, $input, $other) { return $input; } } class Printer { use Dispatch, OtherDispatch, Steps { OtherDispatch::run insteadof Dispatch; } }'];
        yield 'replaced target body' => [$binding.$call, 2, 'class Printer { use Dispatch, Steps; protected function renderSkip($input) { return $input; } }'];
        yield 'private selected target' => [$binding.$call, 2, 'class Printer { use Dispatch, Steps { renderSkip as private; } }'];
        yield 'selected alias name' => ['$method = "present{$kind}";'.$call, 1, 'class Printer { use Dispatch, Steps { renderSkip as presentSkip; } }'];
        yield 'unrelated trait consumers' => [$binding.$call, 2, 'class Printer { use Steps; } class OtherPrinter { use Dispatch; }'];
        yield 'shadowed native guard' => ['if (method_exists($this, $method = "render{$kind}")) { '.$call.' }', 2, 'function method_exists($object, &$name) { $name = "other"; return true; } class Printer { use Dispatch, Steps; }'];
    }

    private function findings(string $source, array $contracts = []): array
    {
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse($source);
        $nodes = (new NodeTraverser(new NameResolver, new ParentConnectingVisitor))->traverse($nodes);

        return iterator_to_array((new NoUnusedParameters($contracts))->checkFile(new FileFacts('/project/input.php', $source, $nodes, [])));
    }

    #[DataProvider('pipelineRegressions')]
    public function testPipelinePreservesValidCodeAndDetectsControl(string $valid, string $invalid): void
    {
        $this->assertRulePipeline('no_unused_parameters', $valid, $invalid);
    }

    public static function pipelineRegressions(): iterable
    {
        yield 'Prompts: parameters forwarded by variable snapshot' => [
            'function prompt(string $label, string $hint): array { return get_defined_vars(); }',
            'function prompt(string $label, string $hint): array { return []; }',
        ];
        yield 'Sanctum: third positional callback argument' => [
            'register(function ($app, $name, array $config) { return $config; });',
            'register(function ($app, $name, array $config, $unused) { return $config; });',
        ];
        yield 'Pail and Sail: second positional callback argument' => [
            'run(fn (string $type, string $buffer) => trim($buffer));',
            'run(fn (string $type, string $buffer, string $unused) => trim($buffer));',
        ];
        yield 'Serializable Closure: native stream registration' => [
            'class Stream { public function stream_open($path, $mode, $options, &$opened) {} public static function register() { stream_wrapper_register("test", __CLASS__); } }',
            'class Stream { public function stream_open($path, $mode, $options, &$opened) {} }',
        ];
    }
}
