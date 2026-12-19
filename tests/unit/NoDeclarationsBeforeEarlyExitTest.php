<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Complexity\NoDeclarationsBeforeEarlyExit;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\PropertyHook;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NoDeclarationsBeforeEarlyExitTest extends TestCase
{
    public function testExpressionSetterHasNoDeclarationsToMove(): void
    {
        $hook = new PropertyHook('set', new Variable('value'));
        $file = new FileFacts('example.php', '', [$hook], []);

        self::assertSame([], [...(new NoDeclarationsBeforeEarlyExit)->checkFile($file)]);
    }

    #[DataProvider('bodies')]
    public function testDeclarationsBehindGuards(string $source, int $count): void
    {
        self::assertCount($count, $this->findings($source));
    }

    public static function bodies(): iterable
    {
        yield 'unmatched input can throw before guard' => ['function run($n, $ready) { $v = match ($n) { 1 => 2 }; if (!$ready) { return; } save($v); }', 0];
        yield 'match with a default is total' => ['function run($n, $ready) { $v = match ($n) { 1 => 2, default => 0 }; if (!$ready) { return; } save($v); }', 1];
        yield 'match in arrow is deferred' => ['function run($n, $ready) { $v = fn () => match ($n) { 1 => 2 }; if (!$ready) { return; } save($v); }', 1];
        yield 'nested jump stays in closure' => ['function run($ready) { defer(function () { goto done; done: return; }); $v = 1; if (!$ready) { return; } save($v); }', 1];
        yield 'local jump changes control flow' => ['function run($ready) { if ($ready) { goto done; } $v = 1; if (!$ready) { return; } done: save($v); }', 0];
        yield 'terminal assignment in guard' => ['function run($ready) { $value = 1; if (!$ready) { $failure = throw new Failure; } save($value); }', 1];
        yield 'short circuit assignment can complete' => ['function run($ready) { $value = 1; if (!$ready) { $failure = $ready && throw new Failure; } save($value); }', 0];
        yield 'terminal alternatives' => ['function run($ready) { $value = 1; if (!$ready) { fatal() ? exit : throw new Failure; } save($value); }', 1];
        yield 'finally always exits' => ['function run($ready) { $value = 1; if (!$ready) { try { logFailure(); } finally { throw new Failure; } } save($value); }', 1];
        yield 'property hook may change state' => ['class State { public int $value { get { audit(); return 42; } } } function run(State $state, bool $ready) { $snapshot = $state->value; if (!$ready) { return; } save($snapshot); }', 0];
        yield 'static snapshot precedes an explicit field write' => ['function run($ready) { $snapshot = State::$value; State::$value = 42; if (!$ready) { return; } save($snapshot); }', 0];
        yield 'property getter may change state' => ['function run($state, $field, $ready) { $snapshot = $state->value; if (!$ready) { return; } save($snapshot); }', 0];
        yield 'nullsafe property getter may change state' => ['function run($state, $field, $ready) { $snapshot = $state?->value; if (!$ready) { return; } save($snapshot); }', 0];
        yield 'dynamic property getter may change state' => ['function run($state, $field, $ready) { $snapshot = $state->{$field}; if (!$ready) { return; } save($snapshot); }', 0];
        yield 'property snapshot precedes a mutating call' => ['function run($state, $field, $ready) { $snapshot = $state->value; $state->advance(); if (!$ready) { return; } save($snapshot); }', 0];
        yield 'static property snapshot precedes mutation' => ['function run($state, $field, $ready) { $snapshot = State::$value; State::advance(); if (!$ready) { return; } save($snapshot); }', 0];
        yield 'array element can invoke its property getter' => ['function run($state, $field, $ready) { $snapshot = $state->values[0]; if (!$ready) { return; } save($snapshot); }', 0];
        yield 'closure property read is deferred' => ['function run($state, $field, $ready) { $snapshot = function () use ($state) { return $state->value; }; if (!$ready) { return; } save($snapshot); }', 1];
        yield 'arrow property read is deferred' => ['function run($state, $field, $ready) { $snapshot = fn () => $state->value; if (!$ready) { return; } save($snapshot); }', 1];
        yield 'function may change state' => ['function run($worker, $callback, $enabled, $ready) { $result = perform(); if (!$ready) { return; } save($result); }', 0];
        yield 'namespaced function may change state' => ['function run($worker, $callback, $enabled, $ready) { $result = \App\perform(); if (!$ready) { return; } save($result); }', 0];
        yield 'indirect function may change state' => ['function run($worker, $callback, $enabled, $ready) { $result = $callback(); if (!$ready) { return; } save($result); }', 0];
        yield 'method may change state' => ['function run($worker, $callback, $enabled, $ready) { $result = $worker->perform(); if (!$ready) { return; } save($result); }', 0];
        yield 'nullsafe method may change state' => ['function run($worker, $callback, $enabled, $ready) { $result = $worker?->perform(); if (!$ready) { return; } save($result); }', 0];
        yield 'static method may change state' => ['function run($worker, $callback, $enabled, $ready) { $result = Worker::perform(); if (!$ready) { return; } save($result); }', 0];
        yield 'constructor may change state' => ['function run($worker, $callback, $enabled, $ready) { $result = new Worker(); if (!$ready) { return; } save($result); }', 0];
        yield 'anonymous constructor may change state' => ['function run($worker, $callback, $enabled, $ready) { $result = new class { function __construct() { notify(); } }; if (!$ready) { return; } save($result); }', 0];
        yield 'clone hook may change state' => ['function run($worker, $callback, $enabled, $ready) { $result = clone $worker; if (!$ready) { return; } save($result); }', 0];
        yield 'shell command must execute before the exit' => ['function run($worker, $callback, $enabled, $ready) { $result = `command`; if (!$ready) { return; } save($result); }', 0];
        yield 'call in an array remains eager' => ['function run($worker, $callback, $enabled, $ready) { $result = [perform()]; if (!$ready) { return; } save($result); }', 0];
        yield 'conditional call remains eager' => ['function run($worker, $callback, $enabled, $ready) { $result = $enabled ? perform() : null; if (!$ready) { return; } save($result); }', 0];
        yield 'callable reference may evaluate an eager receiver' => ['function run($worker, $callback, $enabled, $ready) { $result = factory()->perform(...); if (!$ready) { return; } save($result); }', 0];
        yield 'closure body call remains deferred' => ['function run($worker, $callback, $enabled, $ready) { $result = function () { return perform(); }; if (!$ready) { return; } save($result); }', 1];
        yield 'arrow body call remains deferred' => ['function run($worker, $callback, $enabled, $ready) { $result = fn () => perform(); if (!$ready) { return; } save($result); }', 1];
        yield 'prefix increment remains before the exit' => ['function run(&$counter, $ready) { $label = "item-".++$counter; if (!$ready) { return; } save($label); }', 0];
        yield 'postfix increment remains before the exit' => ['function run(&$counter, $ready) { $number = $counter++; if (!$ready) { return; } save($number); }', 0];
        yield 'prefix decrement remains before the exit' => ['function run(&$counter, $ready) { $number = --$counter; if (!$ready) { return; } save($number); }', 0];
        yield 'postfix decrement remains before the exit' => ['function run(&$counter, $ready) { $number = $counter--; if (!$ready) { return; } save($number); }', 0];
        yield 'property write remains before the exit' => ['function run($state, $ready) { $number = ($state->number = 10); if (!$ready) { return; } save($number); }', 0];
        yield 'compound write remains before the exit' => ['function run(&$counter, $ready) { $number = ($counter += 10); if (!$ready) { return; } save($number); }', 0];
        yield 'reference write remains before the exit' => ['function run(&$state, &$input, $ready) { $number = ($state =& $input); if (!$ready) { return; } save($number); }', 0];
        yield 'conditional write may run before the exit' => ['function run(&$counter, $enabled, $ready) { $number = $enabled ? ++$counter : 0; if (!$ready) { return; } save($number); }', 0];
        yield 'call argument write remains before the exit' => ['function run(&$counter, $ready) { $number = format(++$counter); if (!$ready) { return; } save($number); }', 0];
        yield 'yield remains before the exit' => ['function run($ready) { $result = yield "step"; if (!$ready) { return; } save($result); }', 0];
        yield 'yield delegation remains before the exit' => ['function run($steps, $ready) { $result = yield from $steps; if (!$ready) { return; } save($result); }', 0];
        yield 'output remains before the exit' => ['function run($ready) { $result = print "step"; if (!$ready) { return; } save($result); }', 0];
        yield 'included code remains before the exit' => ['function run($path, $ready) { $result = include $path; if (!$ready) { return; } save($result); }', 0];
        yield 'evaluated code remains before the exit' => ['function run($code, $ready) { $result = eval($code); if (!$ready) { return; } save($result); }', 0];
        yield 'throwing expression remains before the exit' => ['function run($error, $ready) { $result = throw $error; if (!$ready) { return; } save($result); }', 0];
        yield 'termination remains before the exit' => ['function run($ready) { $result = exit(1); if (!$ready) { return; } save($result); }', 0];
        yield 'closure body is deferred' => ['function run(&$counter, $ready) { $task = function () use (&$counter) { return ++$counter; }; if (!$ready) { return; } save($task); }', 1];
        yield 'arrow body is deferred' => ['function run($counter, $ready) { $task = fn () => ++$counter; if (!$ready) { return; } save($task); }', 1];
        yield 'closure containing an anonymous class is deferred' => ['function run($ready) { $task = function () { return new class { function next() { return ++$this->count; } }; }; if (!$ready) { return; } save($task); }', 1];
        yield 'anonymous class argument is eager' => ['function run(&$counter, $ready) { $task = new class(++$counter) {}; if (!$ready) { return; } save($task); }', 0];
        yield 'snapshot before removing an array key' => ['function run(array $options, $ready) { $trial = $options["trial"] ?? null; unset($options["trial"]); if (!$ready) { return; } save($trial); }', 0];
        yield 'snapshot before overwriting an input' => ['function run($input, $ready) { $original = $input; $input = normalize($input); if (!$ready) { return; } save($original); }', 0];
        yield 'snapshot before a guard assignment' => ['function run($input) { $original = $input; if (($input = nextInput()) === null) { return; } save($original); }', 0];
        yield 'snapshot before incrementing an input' => ['function run($input, $ready) { $original = $input; ++$input; if (!$ready) { return; } save($original); }', 0];
        yield 'snapshot before destructuring overwrites an input' => ['function run($input, $ready) { $original = $input; [$input] = nextInputs(); if (!$ready) { return; } save($original); }', 0];
        yield 'snapshot before a loop binding overwrites an input' => ['function run($input, $ready, $items) { $original = $input; foreach ($items as $input) {} if (!$ready) { return; } save($original); }', 0];
        yield 'unrelated mutation permits moving the declaration' => ['function run($input, $ready, $other) { $original = $input; unset($other["trial"]); if (!$ready) { return; } save($original); }', 1];
        yield 'input used as an index is not overwritten' => ['function run($input, $ready, $other) { $original = $input; $other[$input] = true; if (!$ready) { return; } save($original); }', 1];
        yield 'write confined to the exiting path does not change the surviving input' => ['function run($input, $ready) { $original = $input; if (!$ready) { $input = null; return; } save($original); }', 1];
        yield 'switch cases have separate statement lists' => ['function run($status, $ready) { switch ($status) { case 1: $result = 42; if (!$ready) { return; } useIt($result); break; case 2: useOther(); break; } }', 1];
        yield 'switch does not merge declarations across cases' => ['function run($status, $ready) { switch ($status) { case 1: $result = 42; break; case 2: if (!$ready) { return; } useIt($result); break; } }', 0];
        yield 'JSON error guard observes the decoding operation' => ['function decode($json) { $data = json_decode($json, true); if (json_last_error() !== JSON_ERROR_NONE) { return null; } return $data; }', 0];
        yield 'unrelated guard can precede a local snapshot' => ['function decode($json, $ready) { $data = $json; if (!$ready) { return null; } return $data; }', 1];
        yield 'JSON error message observes the encoding operation' => ['function encode($data) { $json = json_encode($data); if (json_last_error_msg() !== "No error") { throw new RuntimeException(); } return $json; }', 0];
        yield 'retry jump must not restart the clock' => ['function retry($callback) { $start = time(); beginning: if ($output = $callback()) { return $output; } if (time() - $start < 10) { goto beginning; } return null; }', 0];
        yield 'reference assignment establishes an observable binding' => ['function run(&$target, &$source, $ready) { $target = &$source; if (!$ready) { return; } consume($target); }', 0];
        yield 'nested closure checked once' => ['function outer() { register(function ($items) { foreach ($items as $item) { $prepared = $item; if ($item->skip) { continue; } save($prepared); } }); }', 1];
        yield 'nested named function checked once' => ['function outer() { function inner($items) { foreach ($items as $item) { $prepared = $item; if ($item->skip) { continue; } save($prepared); } } }', 1];
        yield 'anonymous class method checked once' => ['function outer() { return new class { function run($items) { foreach ($items as $item) { $prepared = $item; if ($item->skip) { continue; } save($prepared); } } }; }', 1];
        yield 'arrow returning a closure checked once' => ['$callback = fn () => function ($items) { foreach ($items as $item) { $prepared = $item; if ($item->skip) { continue; } save($prepared); } };', 1];
        yield 'separate closures retain both findings' => ['function outer() { register(function ($items) { foreach ($items as $item) { $prepared = $item; if ($item->skip) { continue; } save($prepared); } }); register(function ($items) { foreach ($items as $item) { $prepared = $item; if ($item->skip) { continue; } save($prepared); } }); }', 2];
        yield 'interface method without a body' => ['interface Contract { public function run(): void; }', 0];
        yield 'abstract method without a body' => ['abstract class Worker { abstract public function run(): void; }', 0];
        yield 'work skipped by the guard' => ['function run(bool $ready, array $items): void { $result = $items; if (!$ready) { return; } useIt($result); }', 1];
        yield 'throw guard' => ['function run(bool $ready): int { $result = 42; if (!$ready) { throw new \RuntimeException("not ready"); } return $result; }', 1];
        yield 'continue guard inside a loop' => ['function run(array $items): void { foreach ($items as $item) { $prepared = $item; if ($item->skip) { continue; } save($prepared); } }', 1];
        yield 'break guard inside a loop' => ['function run(array $items): void { while ($item = nextItem($items)) { $prepared = $item; if ($item->done) { break; } save($prepared); } }', 1];
        yield 'value is read by the guard condition' => ['function run(bool $ready): int { $result = 42; if ($result === null) { return 0; } return $result; }', 0];
        yield 'value is read before the guard' => ['function run(bool $ready): void { $result = 42; audit($result); if (!$ready) { return; } useIt($result); }', 0];
        yield 'value is read inside the guarded branch' => ['function run(bool $ready): void { $result = 42; if (!$ready) { logIt($result); return; } useIt($result); }', 0];
        yield 'value is not used after the guard' => ['function run(bool $ready): void { $result = 42; if (!$ready) { return; } useOther(); }', 0];
        yield 'nested local write' => ['function run($input, $ready) { $copy = $input; defer(function () { $input = 1; }); if (!$ready) { return; } save($copy); }', 1];
        yield 'captured snapshot write' => ['function run($input, $ready) { $copy = $input; defer(function () use ($input) { $input = 1; }); if (!$ready) { return; } save($copy); }', 1];
        yield 'reference capture write' => ['function run($input, $ready) { $copy = $input; defer(function () use (&$input) { $input = 1; }); if (!$ready) { return; } save($copy); }', 0];
        yield 'shadowed arrow write' => ['function run($input, $ready) { $copy = $input; defer(fn ($input) => $input++); if (!$ready) { return; } save($copy); }', 1];
        yield 'nested parameter is not a later read' => ['function run($ready) { $copy = 1; if (!$ready) { return; } defer(fn ($copy) => save($copy)); }', 0];
        yield 'nested parameter is not an earlier read' => ['function run($ready) { $copy = 1; defer(fn ($copy) => save($copy)); if (!$ready) { return; } save($copy); }', 1];
        yield 'arrow capture is a later read' => ['function run($ready) { $copy = 1; if (!$ready) { return; } defer(fn () => save($copy)); }', 1];
        yield 'explicit capture is a later read' => ['function run($ready) { $copy = 1; if (!$ready) { return; } defer(function () use ($copy) { save($copy); }); }', 1];
        yield 'closure capture counts as a use' => ['function run(bool $ready): void { $result = 42; register(function () use ($result) { save($result); }); if (!$ready) { return; } flush(); }', 0];
        yield 'assigned closure is a skipped declaration' => ['function run(bool $ready): void { $result = 42; $task = function () use ($result) { save($result); }; if (!$ready) { return; } $task(); }', 1];
        yield 'branching guard keeps the path open' => ['function run(bool $ready): void { $result = 42; if (!$ready) { return; } else { audit(); } useIt($result); }', 0];
        yield 'declaration belongs after the guard' => ['function run(bool $ready): void { if (!$ready) { return; } $result = 42; useIt($result); }', 0];
        yield 'second guard is reported once' => ['function run(bool $ready, bool $done): void { $result = 42; if (!$ready) { return; } if (!$done) { return; } useIt($result); }', 1];
        yield 'guarded branch with assignment stays outside' => ['function run(bool $ready): void { if (!$ready) { $result = 42; return; } useOther(); }', 0];
    }

    public function testReportsTheVariableAndTheGuardLine(): void
    {
        $findings = $this->findings(<<<'PHP'
<?php

function run(bool $ready, array $items): int
{
    $result = $items;
    if (! $ready) {
        return 0;
    }

    return $result;
}
PHP);
        self::assertCount(1, $findings);
        self::assertSame('no_declarations_before_early_exit', $findings[0]->rule);
        self::assertSame(5, $findings[0]->line);
        self::assertSame(1, $findings[0]->value);
        self::assertSame(0, $findings[0]->threshold);
        self::assertStringContainsString('$result', $findings[0]->message);
        self::assertStringContainsString('line 6', $findings[0]->message);
    }

    public function testStandardRunnerEnablesTheRule(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-declarations-');
        self::assertIsString($path);
        file_put_contents($path, '<?php function run(bool $ready): int { $result = 42; if (!$ready) { return 0; } return $result; }');

        try {
            $result = (new Runner)->check([$path], Soda::configure()->with(RuleCatalog::standard())->checks());
            $findings = $result->violations->filter(fn ($item): bool => $item->rule === 'no_declarations_before_early_exit')->values()->all();
            self::assertCount(1, $findings);
            self::assertSame($path, $findings[0]->file);
        } finally {
            unlink($path);
        }
    }

    public function testStandardRunnerPreservesSnapshotsBeforeInputMutation(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-guard-snapshots-');
        self::assertIsString($path);
        file_put_contents($path, '<?php function snapshot(array $options, bool $ready) { $trial = $options["trial"] ?? null; unset($options["trial"]); if (!$ready) { return; } save($trial); } function movable(array $options, bool $ready) { $trial = $options["trial"] ?? null; if (!$ready) { return; } save($trial); }');

        try {
            $result = (new Runner)->check([$path], RuleCatalog::standard());
            $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_declarations_before_early_exit')->values();
            self::assertCount(1, $findings);
            self::assertSame($path, $findings[0]->file);
        } finally {
            unlink($path);
        }
    }

    public function testStandardRunnerPreservesEffectsBeforeAnExit(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-guard-effects-');
        self::assertIsString($path);
        file_put_contents($path, <<<'PHP'
<?php
function countAttempt(&$attempts, bool $ready) {
    $label = "attempt-".++$attempts;
    if (!$ready) { return; }
    save($label);
}
function movable($attempt, bool $ready) {
    $label = "attempt-".$attempt;
    if (!$ready) { return; }
    save($label);
}
PHP);

        try {
            $result = (new Runner)->check([$path], RuleCatalog::standard());
            $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_declarations_before_early_exit')->values();
            self::assertCount(1, $findings);
            self::assertSame($path, $findings[0]->file);
            self::assertSame(8, $findings[0]->line);
            self::assertStringContainsString('line 9', $findings[0]->message);
        } finally {
            unlink($path);
        }
    }

    public function testStandardRunnerPreservesInvocationsBeforeAnExit(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-guard-calls-');
        self::assertIsString($path);
        file_put_contents($path, <<<'PHP'
<?php
class Browser {
    public function query($name, $value = null) {
        $output = $this->assertPresent($name);
        if ($value === null) { return; }
        consume($output);
    }
    private function assertPresent($name) {
        if ($name === '') { throw new RuntimeException(); }
        return ['name' => $name];
    }
}
function command($cli, bool $silent) {
    $output = $cli->run();
    if ($silent) { return; }
    consume($output);
}
function movable($input, bool $ready) {
    $output = $input;
    if (!$ready) { return; }
    consume($output);
}
PHP);

        try {
            $result = (new Runner)->check([$path], RuleCatalog::standard());
            $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_declarations_before_early_exit')->values();
            self::assertCount(1, $findings);
            self::assertSame($path, $findings[0]->file);
            self::assertSame(19, $findings[0]->line);
            self::assertStringContainsString('line 20', $findings[0]->message);
        } finally {
            unlink($path);
        }
    }

    public function testStandardRunnerPreservesPropertySnapshotsAndGetters(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-guard-properties-');
        self::assertIsString($path);
        file_put_contents($path, <<<'PHP'
<?php
class Transport {
    public ?string $session = null;
    public function send(bool $unauthorized) {
        $hadSession = $this->session !== null;
        $this->captureSession();
        if ($unauthorized) { return; }
        consume($hadSession);
    }
    private function captureSession() { $this->session = 'next'; }
}
class Record {
    public function __get($name) { audit($name); return 42; }
}
function readRecord(Record $record, bool $ready) {
    $value = $record->answer;
    if (!$ready) { return; }
    consume($value);
}
function movable(array $record, bool $ready) {
    $value = $record['answer'];
    if (!$ready) { return; }
    consume($value);
}
PHP);

        try {
            $result = (new Runner)->check([$path], RuleCatalog::standard());
            $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_declarations_before_early_exit')->values();
            self::assertCount(1, $findings);
            self::assertSame($path, $findings[0]->file);
            self::assertSame(21, $findings[0]->line);
            self::assertStringContainsString('line 22', $findings[0]->message);
        } finally {
            unlink($path);
        }
    }

    private function findings(string $source): array
    {
        $source = str_starts_with($source, '<?php') ? $source : '<?php '.$source;
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse($source);

        return iterator_to_array((new NoDeclarationsBeforeEarlyExit)->checkFile(new FileFacts('/declarations.php', $source, $nodes, [])), false);
    }
}
