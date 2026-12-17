<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\Composition\BehaviorComposition;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Architecture\NoModeParameters;
use Cosmira\Soda\Rules\Structure\MaxArguments;
use Cosmira\Soda\Rules\Usage\NoUnusedParameters;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ModeContractsTest extends TestCase
{
    private array $files = [];

    public function testLocalAndGlobalConstantsCanSelectDifferentOperations(): void
    {
        $this->source(<<<'PHP'
            namespace { const MODE = 1; }
            namespace App {
                const MODE = 2;
                function run($mode) { return match ($mode) { MODE => start(), \MODE => stop() }; }
            }
            PHP);

        $hits = (new Runner)->check($this->files, [new NoModeParameters])->violations;
        self::assertSame(['no_mode_parameters'], $hits->pluck('rule')->all());
    }

    public function testOnlyPositionsFromTheInheritedSignatureAreFixed(): void
    {
        $this->source(<<<'PHP'
            namespace Contracts;
            interface Stream {
                public function seek(int $offset, int $origin): void;
            }
            interface Seekable extends Stream {}
            PHP);
        $this->source(<<<'PHP'
            namespace App;
            use Contracts\Seekable as Cursor;
            final class Buffer implements Cursor {
                public function seek(int $offset, int $whence, bool $flush = false): void {
                    match ($whence) { SEEK_SET => absolute(), SEEK_CUR => relative() };
                    $flush ? flushBuffer() : discardBuffer();
                }
            }
            PHP);

        foreach ([[new NoModeParameters], RuleCatalog::standard()] as $rules) {
            foreach ([$this->files, array_reverse($this->files)] as $paths) {
                $results = (new Runner)->check($paths, $rules)->violations;
                self::assertFalse($results->contains('rule', 'parse_error'));
                $modes = $results->where('rule', 'no_mode_parameters');
                self::assertCount(1, $modes);
                self::assertStringContainsString('$flush', $modes->first()->message);
            }
        }
    }

    public function testUnrelatedPrivateAndMissingMethodsCannotProtectAFlag(): void
    {
        $this->source(<<<'PHP'
            class Base {
                private function run(bool $queued) {}
            }
            interface Unrelated {
                public function run(bool $queued);
            }
            class Mailer extends Base implements Missing {
                public function run(bool $queued) {
                    return $queued ? enqueue() : send();
                }
            }
            PHP);

        $modes = (new Runner)->check($this->files, [new NoModeParameters])->violations;
        self::assertCount(1, $modes);
        self::assertStringContainsString('$queued', $modes->first()->message);
    }

    public function testFixedCallbackInputsDoNotHideLocalDispatch(): void
    {
        $this->source(<<<'PHP'
            namespace Laravel\Prompts;
            class Input {
                public function listen() {
                    $this->on('key', function ($key) {
                        match ($key) { 'up' => previous(), 'down' => nextItem() };
                        function publish(bool $later) { $later ? queue() : send(); }
                    });
                }
            }
            $choose = fn ($action) => match ($action) { 'draft' => save(), 'live' => publishNow() };
            $choose('draft');
            PHP);

        $modes = (new Runner)->check($this->files, [new NoModeParameters])->violations;
        self::assertCount(2, $modes);
        self::assertStringContainsString('$later', $modes[0]->message);
        self::assertStringContainsString('$action', $modes[1]->message);
    }

    public function testAProvidedBaseCanSelectModificationInsteadOfCreation(): void
    {
        $this->source(<<<'PHP'
            function resolve(?DateTimeInterface $base, string $input): DateTimeImmutable {
                if ($base === null) {
                    $date = new DateTimeImmutable($input);
                    checkErrors();
                } else {
                    $date = DateTimeImmutable::createFromInterface($base);
                    $date = $date->modify($input);
                }

                return $date;
            }
            PHP);

        $modes = (new Runner)->check($this->files, [new NoModeParameters])->violations;
        self::assertCount(1, $modes);
        self::assertStringContainsString('$base', $modes[0]->message);
    }

    public function testAddingAnEmptySubclassDoesNotExemptTheParentOrItsTrait(): void
    {
        $this->source(<<<'PHP'
            trait Delivers {
                public function deliver($to, $body, $from, bool $later) {
                    $later ? queue($to, $body, $from) : send($to, $body, $from);
                }
            }
            class Mailer {
                use Delivers;
                public function publish($to, $body, $from, bool $now) {
                    $now ? send($to, $body, $from) : queue($to, $body, $from);
                }
            }
            PHP);
        $source = $this->files;
        $this->source('class AppMailer extends Mailer {}');

        foreach ([$source, $this->files, array_reverse($this->files)] as $paths) {
            $results = (new Runner)->check($paths, [new NoModeParameters])->violations;
            self::assertCount(2, $results->where('rule', 'no_mode_parameters'));
        }
    }

    public function testAnInheritedBodyDoesNotSetItsOwnArgumentLimit(): void
    {
        $this->source(<<<'PHP'
            trait Delivers {
                public function deliver($to, $body, $trace, $extra = null) { send($to, $body); }
            }
            class Mailer { use Delivers; }
            PHP);
        $this->source('class AppMailer extends Mailer {}');
        $rules = [new MaxArguments(3)];
        $results = (new Runner)->check($this->files, $rules)->violations;
        self::assertSame(['Delivers::deliver'], $results->pluck('method')->all());

        $this->source('interface Transport { public function deliver($to, $body, $trace); } class Relay extends AppMailer implements Transport {}');
        $results = (new Runner)->check(array_reverse($this->files), $rules)->violations;
        self::assertSame(['Delivers::deliver'], $results->pluck('method')->all());
    }

    public function testAnOverrideKeepsOnlyTheSharedTraitSignature(): void
    {
        $this->source(<<<'PHP'
            trait Shared { public function run($input) { return $input; } }
            trait LeftSide { use Shared; }
            trait RightSide { use Shared; }
            class Base { use LeftSide, RightSide; }
            PHP);
        $this->source('class Child extends Base { public function run($input, $extra = null) {} }');
        $results = (new Runner)->check($this->files, [new NoUnusedParameters])->violations;
        self::assertCount(1, $results);
        self::assertStringContainsString('$extra', $results[0]->message);
    }

    public function testAnInheritedImplementationCanFulfilANewInterfaceOnTheChild(): void
    {
        $this->source(<<<'PHP'
            class BaseMailer {
                public function deliver($to, $body, $trace, bool $later) {
                    $later ? queue($to, $body) : send($to, $body);
                }
            }
            interface Transport { public function deliver($to, $body, $trace, bool $queued); }
            interface Mailer extends Transport {}
            PHP);
        $this->source('class AppMailer extends BaseMailer implements Mailer {}');

        $rules = [new NoModeParameters, new MaxArguments(3), new NoUnusedParameters];
        $results = (new Runner)->check($this->files, $rules)->violations;
        self::assertCount(0, $results);
    }

    public function testTheImplementingClassCanSupplyTheContractForAnAliasedTraitMethod(): void
    {
        $this->source(<<<'PHP'
            interface Stream { public function seek(int $whence); }
            trait Positions {
                public function move(int $direction, bool $flush = false) {
                    match ($direction) { SEEK_SET => absolute(), SEEK_CUR => relative() };
                    $flush ? flushBuffer() : discardBuffer();
                }
            }
            PHP);
        $this->source('class Buffer implements Stream { use Positions { move as seek; } }');

        $modes = (new Runner)->check($this->files, [new NoModeParameters])->violations;
        self::assertCount(1, $modes);
        self::assertStringContainsString('$flush', $modes[0]->message);
    }

    public function testMagicDispatchAndAnOrdinaryMethodWithTheSameBody(): void
    {
        $this->source(<<<'PHP'
            class Proxy {
                public function __call($method, $arguments) {
                    match ($method) { 'get' => read(), 'set' => write() };
                }
                public function run($action) {
                    match ($action) { 'get' => read(), 'set' => write() };
                }
            }
            PHP);
        $modes = (new Runner)->check($this->files, [new NoModeParameters])->violations;
        self::assertCount(1, $modes);
        self::assertStringContainsString('$action', $modes[0]->message);
    }

    public function testDirectInvocationPassesAnExplicitChoiceToTheCallback(): void
    {
        $this->source(<<<'PHP'
            call_user_func(fn ($mode) => match ($mode) { 'save' => save(), 'send' => send() }, 'save');
            PHP);

        self::assertCount(1, (new Runner)->check($this->files, [new NoModeParameters])->violations);
    }

    public function testAnExcludedPathDoesNotHideTheSameFlagElsewhere(): void
    {
        $this->source('function run(bool $later) { $later ? queue() : send(); }');
        $this->source('function publish(bool $later) { $later ? queue() : send(); }');

        $rule = (new NoModeParameters)->exclude([$this->files[0]]);
        $modes = (new Runner)->check($this->files, [$rule])->violations;
        self::assertCount(1, $modes);
        self::assertSame($this->files[1], $modes[0]->file);
    }

    public function testOnlyTheRegisteredStreamReceivesProtocolOptions(): void
    {
        $this->source(<<<'PHP'
            namespace App;
            use App\Stream as Files;
            class Stream {
                public function stream_metadata($path, $option, $values, bool $log = false) {
                    match ($option) { STREAM_META_TOUCH => touch($path), STREAM_META_ACCESS => chmod($path, $values) };
                    $log ? record() : discard();
                }
            }
            class Other {
                public function stream_metadata($path, $choice, $values) {
                    match ($choice) { 'file' => readFileData($path), 'text' => readText($values) };
                }
            }
            \stream_wrapper_register('example', Files::class);
            PHP);

        $modes = (new Runner)->check($this->files, [new NoModeParameters])->violations;
        self::assertCount(2, $modes);
        self::assertStringContainsString('$log', $modes[0]->message);
        self::assertStringContainsString('$choice', $modes[1]->message);
    }

    public function testAnonymousImplementationsWithTheSameOffsetBelongToTheirOwnFiles(): void
    {
        $this->source('return new class implements Job { function run(bool $later) { $later ? queue() : send(); } }; interface Job { function run(bool $later); }');
        $this->source('return new class { function run(bool $now) { $now ? queue() : send(); } };');
        foreach ([$this->files, array_reverse($this->files)] as $paths) {
            $modes = (new Runner)->check($paths, [new NoModeParameters])->violations;
            self::assertCount(1, $modes);
            self::assertSame($this->files[1], $modes[0]->file);
            self::assertStringContainsString('$now', $modes[0]->message);
        }
    }

    public function testAnonymousConsumersCanBindAnAliasedTraitToAnInterface(): void
    {
        $this->source(<<<'PHP'
            interface Job { public function run(bool $later); }
            trait Dispatch {
                public function deliver(bool $later, bool $log = false) {
                    $later ? queue() : send();
                    $log ? record() : discard();
                }
            }
            return new class implements Job { use Dispatch { deliver as run; } };
            PHP);

        $modes = (new Runner)->check($this->files, [new NoModeParameters])->violations;
        self::assertCount(1, $modes);
        self::assertStringContainsString('$log', $modes[0]->message);
    }

    public function testEnumsKeepTheirInterfacePositions(): void
    {
        $this->source(<<<'PHP'
            interface Job { public function run(bool $later); }
            enum Task implements Job {
                case Publish;

                public function run(bool $later, bool $log = false) {
                    $log ? record() : discard();
                    $later ? queue() : send();
                }
            }
            PHP);

        $modes = (new Runner)->check($this->files, [new NoModeParameters])->violations;
        self::assertCount(1, $modes);
        self::assertStringContainsString('$log', $modes[0]->message);
    }

    public function testImportingTheSameBodyTwiceCreatesNoContract(): void
    {
        $this->source(<<<'PHP'
            trait Delivery {
                public function run($to, $body, $trace, bool $later) {
                    $later ? queue($to, $body) : send($to, $body);
                }
            }
            class Mailer { use Delivery; }
            class AppMailer extends Mailer { use Delivery; }
            PHP);
        $results = (new Runner)->check($this->files, [new NoModeParameters])->violations;
        self::assertCount(1, $results);
        self::assertStringContainsString('$later', $results[0]->message);
    }

    public function testOverridesCanReadParentInputsThroughImportedBodies(): void
    {
        $this->source(<<<'PHP'
            class Base { public function run($trace) {} }
            class Middle extends Base {}
            trait Log { public function record($trace) { echo $trace; } }
            class Worker extends Middle { use Log { record as run; } }
            trait Hooks { public function notify($channel) {} }
            class Mailer { use Hooks; }
            class DefaultMailer extends Mailer {}
            class AppMailer extends DefaultMailer { public function notify($channel) { echo $channel; } }
            PHP);
        self::assertCount(0, (new Runner)->check($this->files, [new NoUnusedParameters])->violations);
    }

    public function testTheCallerCanPassAnExplicitChoiceAlongsideACallback(): void
    {
        $this->source(<<<'PHP'
            $container->call(fn ($mode) => match ($mode) { 'save' => save(), 'send' => send() }, ['mode' => 'save']);
            $container?->call(fn ($mode) => match ($mode) { 'save' => save(), 'send' => send() }, ['mode' => 'save']);
            PHP);
        self::assertCount(2, (new Runner)->check($this->files, [new NoModeParameters])->violations);
    }

    public function testAnOnCallWithAnExplicitInputIsNotAnEventRegistration(): void
    {
        $this->source(<<<'PHP'
            $runner->on($state, fn ($mode) => match ($mode) { 'save' => save(), 'send' => send() });
            $runner->on('save', fn ($mode) => match ($mode) { 'save' => save(), 'send' => send() }, $options);
            PHP);

        self::assertCount(2, (new Runner)->check($this->files, [new NoModeParameters])->violations);
    }

    public function testOnlyThePromptsKeyListenerReceivesItsSelectorFromTheDispatcher(): void
    {
        $this->source(<<<'PHP'
            namespace Laravel\Prompts;
            class Input {
                public function listen($router, $options) {
                    $this?->on('key', fn ($key) => match ($key) { 0 => save(), 1 => send() });
                    $router->on('key', fn ($target) => match ($target) { 0 => save(), 1 => send() });
                    $this->on('other', fn ($action) => match ($action) { 0 => save(), 1 => send() });
                    $this->on('key', fn ($route) => match ($route) { 0 => save(), 1 => send() }, $options);
                }
            }
            PHP);

        $modes = (new Runner)->check($this->files, [new NoModeParameters])->violations;
        self::assertCount(3, $modes);
        self::assertStringContainsString('$target', $modes[0]->message);
        self::assertStringContainsString('$action', $modes[1]->message);
        self::assertStringContainsString('$route', $modes[2]->message);
    }

    public function testOnlyTheKeySlotIsFixedWhenPromptsArgumentsAreNamed(): void
    {
        $this->source(<<<'PHP'
            namespace Laravel\Prompts;
            class Input {
                public function listen() {
                    $this->on(callback: fn ($key) => match ($key) { 0 => save(), 1 => send() }, event: 'key');
                    $this?->on(event: 'key', callback: fn ($key, $mode = 0) => match ($mode) { 0 => save(), 1 => send() });
                    $this->on('key', callback: fn ($key) => match ($key) { 0 => save(), 1 => send() });
                    $this->on(callback: fn ($action) => match ($action) { 0 => save(), 1 => send() }, event: 'other');
                }
            }
            PHP);

        $modes = (new Runner)->check($this->files, [new NoModeParameters])->violations;
        self::assertCount(2, $modes);
        self::assertStringContainsString('$mode', $modes[0]->message);
        self::assertStringContainsString('$action', $modes[1]->message);
    }

    public function testInvalidArgumentOrderCannotEstablishAPromptContract(): void
    {
        $this->source(<<<'PHP'
            namespace Laravel\Prompts;
            class Input {
                public function listen() {
                    $this->on(event: 'key', fn ($key) => match ($key) { 0 => save(), 1 => send() });
                }
            }
            PHP);

        $modes = (new Runner)->check($this->files, [new NoModeParameters])->violations;
        self::assertCount(1, $modes);
        self::assertStringContainsString('$key', $modes[0]->message);
    }

    public function testQuotedPromptListenerPreservesOnlyTheKey(): void
    {
        $this->source(<<<'PHP'
            namespace Laravel\Prompts;
            class Prompt {
                public function listen() {
                    $this?->{"ON"}('key', fn ($key) => match ($key) { 0 => save(), 1 => send() });
                    $this->{"on"}('other', fn ($action) => match ($action) { 0 => save(), 1 => send() });
                }
            }
            PHP);

        $modes = (new Runner)->check($this->files, [new NoModeParameters])->violations;
        self::assertCount(1, $modes);
        self::assertStringContainsString('$action', $modes[0]->message);
    }

    public function testStreamLockOperationIsFixedByTheProtocol(): void
    {
        $this->source(<<<'PHP'
            class Stream {
                public function stream_lock($operation, bool $log = false) {
                    $log ? record() : discard();
                    return match ($operation) { LOCK_EX => writer(), LOCK_SH => reader() };
                }
            }
            stream_register_wrapper('demo', Stream::class);
            PHP);

        $modes = (new Runner)->check($this->files, [new NoModeParameters])->violations;
        self::assertCount(1, $modes);
        self::assertStringContainsString('$log', $modes[0]->message);
    }

    public function testStreamSeekIsBoundOnlyToTheRegisteredWrapper(): void
    {
        $this->source(<<<'PHP'
            class Stream {
                public static function register() { stream_wrapper_register(class: self::class, protocol: 'demo'); }
                public function stream_seek($offset, $whence) {
                    match ($whence) { SEEK_SET => absolute($offset), SEEK_CUR => relative($offset) };
                }
            }
            class Other {
                public function stream_seek($offset, $mode) {
                    match ($mode) { SEEK_SET => absolute($offset), SEEK_CUR => relative($offset) };
                }
            }
            PHP);
        $modes = (new Runner)->check($this->files, [new NoModeParameters])->violations;
        self::assertCount(1, $modes);
        self::assertStringContainsString('$mode', $modes[0]->message);
    }

    public function testExcludingInterfaceDiagnosticsKeepsItsSignature(): void
    {
        $this->source('interface Job { function run(bool $later); }');
        $this->source('class Worker implements Job { function run(bool $later) { $later ? queue() : send(); } }');
        $rule = (new NoModeParameters)->exclude([$this->files[0]]);

        self::assertCount(0, (new Runner)->check($this->files, [$rule])->violations);
    }

    #[TestWith(['stream_open'])]
    #[TestWith(['::stream_open'])]
    #[TestWith(['Stream::'])]
    #[TestWith(['Stream::stream_open::extra'])]
    public function testRejectsMalformedStreamContracts(string $identity): void
    {
        $project = new ProjectFacts;
        $project->add(new FileFacts('stream.php', '', [], ['argumentContracts' => [$identity => 4]]));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid argument contract '$identity' in stream.php");
        (new BehaviorComposition)->project($project);
    }

    public function testARegistrationCannotBindAnotherAnonymousStreamInTheSameFile(): void
    {
        $this->source(<<<'PHP'
            $registered = new class {
                function bind() { stream_wrapper_register('demo', self::class); }
                function stream_seek($offset, $whence) {
                    match ($whence) { SEEK_SET => absolute(), SEEK_CUR => relative() };
                }
            };
            $other = new class {
                function stream_seek($offset, $choice) {
                    match ($choice) { SEEK_SET => absolute(), SEEK_CUR => relative() };
                }
            };
            PHP);

        $modes = (new Runner)->check($this->files, [new NoModeParameters])->violations;
        self::assertCount(1, $modes);
        self::assertStringContainsString('$choice', $modes[0]->message);
    }

    public function testMagicAliasesUseTheNameSeenByTheCaller(): void
    {
        $this->source(<<<'PHP'
            trait Calls {
                function dispatch($method, $args) {
                    match ($method) { 'read' => read(), 'write' => write() };
                }
            }
            class Proxy {
                use Calls { dispatch as __call; }
                function dispatch() {}
            }
            trait Operations {
                function __call($action, $args) {
                    match ($action) { 'read' => read(), 'write' => write() };
                }
            }
            class Controller {
                use Operations { __call as dispatch; }
                function __call($method, $args) {}
            }
            PHP);

        $modes = (new Runner)->check($this->files, [new NoModeParameters])->violations;
        self::assertCount(1, $modes);
        self::assertStringContainsString('$action', $modes[0]->message);
    }

    public function testAnOnMethodCanPassTheFirstArgumentToTheCallback(): void
    {
        $this->source(<<<'PHP'
            class Router {
                public function on(string $action, callable $handler) { return $handler($action); }
            }
            (new Router)->on('save', fn ($mode) => match ($mode) { 'save' => save(), 'send' => send() });
            PHP);

        self::assertCount(1, (new Runner)->check($this->files, [new NoModeParameters])->violations);
    }

    public function testTheStreamCanImportItsHookFromATrait(): void
    {
        $this->source(<<<'PHP'
            trait Seeking {
                function stream_seek($offset, $whence) {
                    match ($whence) { SEEK_SET => absolute(), SEEK_CUR => relative() };
                }
            }
            class Wrapper { use Seeking; }
            stream_wrapper_register('demo', Wrapper::class);
            PHP);

        self::assertCount(0, (new Runner)->check($this->files, [new NoModeParameters])->violations);
    }

    #[TestWith(['Stream::class', 'final', 0])]
    #[TestWith(['static::class', 'final', 0])]
    #[TestWith(['static::class', '', 6])]
    #[TestWith(['"App\Stream"', '', 0])]
    #[TestWith(['"\APP\STREAM"', '', 0])]
    #[TestWith(['"Stream"', '', 6])]
    #[TestWith(['"\\\\\\\\App\Stream"', '', 6])]
    public function testStreamRegistrationUsesTheSameContractAcrossRules(string $owner, string $modifier, int $count): void
    {
        $this->source('namespace App; '.$modifier.' class Stream {
            static function bind() { stream_register_wrapper("demo", '.$owner.'); }
            function stream_open($a, $b, $c, &$d) {}
            function stream_lock($operation) { return match ($operation) { 1 => read(), 2 => write() }; }
        }');
        $hits = (new Runner)->check($this->files, [new MaxArguments(3), new NoUnusedParameters, new NoModeParameters])->violations;
        self::assertCount($count, $hits);
    }

    #[TestWith(['public', 0])]
    #[TestWith(['protected', 6])]
    #[TestWith(['public static', 6])]
    public function testStreamContractsFollowEffectiveHookVisibility(string $modifier, int $count): void
    {
        $this->source('trait Hooks {
            '.$modifier.' function stream_open($a, $b, $c, &$d) {}
            '.$modifier.' function stream_lock($operation) { return match ($operation) { 1 => read(), 2 => write() }; }
        }');
        $this->source('class Stream { use Hooks; } stream_wrapper_register("demo", Stream::class);');
        $hits = (new Runner)->check($this->files, [new MaxArguments(3), new NoUnusedParameters, new NoModeParameters])->violations;
        self::assertCount($count, $hits);
    }

    public function testInheritedStreamHooksWorkWithEachRuleAlone(): void
    {
        $this->source('class Base {
            function stream_open($a, $b, $c, &$d) {}
            function stream_lock($operation) { return match ($operation) { 1 => read(), 2 => write() }; }
        }');
        $this->source('class Stream extends Base {} stream_wrapper_register("demo", Stream::class);');
        foreach ([new MaxArguments(3), new NoUnusedParameters, new NoModeParameters] as $rule) {
            self::assertCount(0, (new Runner)->check($this->files, [$rule])->violations);
        }
    }

    public function testStreamAliasPreservesOnlyRequiredParameters(): void
    {
        $this->source('trait Hooks { protected function open($a, $b, $c, &$d, $extra = null) {} }');
        $this->source('class Stream { use Hooks { open as public stream_open; } } stream_wrapper_register("demo", Stream::class);');
        $hits = (new Runner)->check($this->files, [new MaxArguments(3), new NoUnusedParameters])->violations;
        self::assertCount(2, $hits);
        self::assertSame(5, $hits->firstWhere('rule', 'max_arguments')->value);
        self::assertStringContainsString('$extra', $hits->firstWhere('rule', 'no_unused_parameters')->message);
    }

    private function source(string $body): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-mode-');
        self::assertIsString($path);
        file_put_contents($path, "<?php\n".$body);
        $this->files[] = $path;
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->files);
    }
}
