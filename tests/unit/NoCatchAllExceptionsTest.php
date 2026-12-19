<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Architecture\NoCatchAllExceptions;
use Cosmira\Soda\Rules\Structure\NoEmptyCatchBlocks;
use PhpParser\Node;
use PhpParser\Node\ArgPlaceholder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NoCatchAllExceptionsTest extends TestCase
{
    use ParsesPhpSnippets;

    public function testAuxiliaryParserFieldsDoNotChangeCatchOutcomes(): void
    {
        $body = $this->parseSnippet('try { work(); } catch (\Throwable $error) { observe($error); return false; }');
        $catch = $body[0]->catches[0];
        $catch->stmts[0] = new class($catch->stmts[0]->expr) extends Node\Stmt\Expression
        {
            public Node\Stmt\Return_ $metadata;

            public function __construct(Node\Expr $expression)
            {
                parent::__construct($expression);
                $this->metadata = new Node\Stmt\Return_;
            }
        };
        $file = new FileFacts('/handler.php', '', $body, []);

        self::assertSame([], [...(new NoCatchAllExceptions)->checkFile($file)]);
    }

    #[DataProvider('catchBodies')]
    public function testReportsOnlyBroadCatchesWithoutAnExplicitOutcome(string $body, int $expected): void
    {
        $source = 'function run() { try { work(); } catch (\\Throwable $error) { '.$body.' } }';
        $file = new FileFacts('/handler.php', '', $this->parseSnippet($source), []);
        $violations = iterator_to_array((new NoCatchAllExceptions)->checkFile($file));

        $this->assertCount($expected, $violations);
        if ($expected > 0) {
            $this->assertSame('no_catch_all_exceptions', $violations[0]->rule);
            $this->assertSame(1, $violations[0]->line);
        }
    }

    public static function catchBodies(): \Iterator
    {
        yield 'nested failure alternatives' => ['match (code()) { 1 => fatal() ? exit : throw $error, default => throw new Failure };', 0];
        yield 'unmatched values also throw' => ['match (code()) { 1 => throw $error };', 0];
        yield 'one normal arm' => ['match (code()) { 1 => throw $error, default => logFailure() };', 1];
        yield 'short ternary can fall through' => ['valid() ?: throw $error;', 1];
        yield 'deferred failure' => ['match (code()) { default => fn () => throw $error };', 1];
        yield 'named exit' => ['exit(status: 1);', 0];
        yield 'named die' => ['die(status: "failure");', 0];
        yield 'qualified exit' => ['\EXIT(1);', 0];
        yield 'exit unpack' => ['exit(...$args);', 0];
        yield 'exit callable' => ['exit(...);', 1];
        yield 'die callable' => ['\die(...);', 1];
        yield 'namespace exit' => ['Other\exit(1);', 1];
        yield 'explicit failure exit' => ['report($error); exit(1);', 0];
        yield 'explicit success exit is a chosen outcome' => ['exit(0);', 0];
        yield 'explicit exit message' => ['die("Failed");', 0];
        yield 'computed exit status' => ['exit(status($error));', 0];
        yield 'bare exit terminates the process' => ['exit;', 0];
        yield 'conditional exit leaves a continuing path' => ['if (fatal($error)) { exit(1); }', 1];
        yield 'exit and fallback cover both branches' => ['if (fatal($error)) { exit(1); } else { return null; }', 0];
        yield 'exit in closure is not catch outcome' => ['$terminate = function () { exit(1); };', 1];
        yield 'void return before exit still hides failure' => ['if (recoverable($error)) { return; } exit(1);', 1];
        yield 'unreachable bare return after exit' => ['exit(1); return;', 0];
        yield 'unreachable bare return after fallback' => ['return null; return;', 0];
        yield 'unreachable bare return after rethrow' => ['throw $error; return;', 0];
        yield 'dead void return in branch' => ['if (failed()) { throw $error; return; } else { return false; }', 0];
        yield 'dead void return in nested try' => ['try { return recover(); return; } catch (RuntimeException) { return []; }', 0];
        yield 'dead jump in nested catch' => ['try { return recover(); } catch (RuntimeException) { throw $error; goto done; done: logError(); }', 0];
        yield 'dead void return after local break' => ['foreach (items() as $item) { break; return; } return false;', 0];
        yield 'reachable void return in alternative' => ['if (failed()) { throw $error; } else { return; }', 1];
        yield 'unreachable statement in fallback branch' => ['if (failed()) { return false; trace(); } else { throw $error; }', 0];
        yield 'finally always translates failure' => ['try { logFailure(); } finally { throw new Failure; }', 0];
        yield 'finally replaces bare return' => ['try { return; } finally { return false; }', 0];
        yield 'finally rethrows after bare return' => ['try { return; } finally { throw $error; }', 0];
        yield 'finally replaces nested catch return' => ['try { work(); } catch (RuntimeException) { return; } finally { throw $error; }', 0];
        yield 'conditional finally leaves bare return' => ['try { return; } finally { if (failed()) { throw $error; } }', 1];
        yield 'bare return in finally replaces throw' => ['try { throw $error; } finally { return; }', 1];
        yield 'exit in first for initializer skips finally' => ['try { for (exit(1); ready(); step()) {} } finally { return; }', 0];
        yield 'exit in first for condition skips finally' => ['try { for (; exit(1), ready(); step()) {} } finally { return; }', 0];
        yield 'exit after literal initializer skips finally' => ['try { for (0, exit(1); ready(); step()) {} } finally { return; }', 0];
        yield 'exit after literal condition skips finally' => ['try { for (0; 1, exit(1);) {} } finally { return; }', 0];
        yield 'first condition can throw before later exit' => ['try { for (; prepare(), exit(1);) {} } finally { return; }', 1];
        yield 'initialization can throw before for condition exits' => ['try { for (prepare(); exit(1);) {} } finally { return; }', 1];
        yield 'exit in for update can be skipped' => ['try { for (; ready(); exit(1)) {} } finally { return; }', 1];
        yield 'exit in condition skips finally' => ['try { if (exit(1)) {} } finally { return; }', 0];
        yield 'exit in iterable skips finally' => ['try { foreach (exit(1) as $item) {} } finally { return; }', 0];
        yield 'do body runs before condition' => ['try { do { return; } while (exit(1)); } finally { return; }', 1];
        yield 'return exit skips finally' => ['try { return exit(1); } finally { return; }', 0];
        yield 'ordinary call still reaches finally' => ['try { return recover(); } finally { return; }', 1];
        yield 'exit skips finally' => ['try { exit(1); } finally { return; }', 0];
        yield 'conditional exit can reach finally' => ['try { if (failed()) { exit(1); } } finally { return; }', 1];
        yield 'finally only sometimes translates failure' => ['try { logFailure(); } finally { if (failed()) { throw new Failure; } }', 1];
        yield 'nested fallback returns on success and failure' => ['try { return recover($error); } catch (RuntimeException $nested) { return []; }', 0];
        yield 'nested fallback translates failure' => ['try { return recover($error); } catch (RuntimeException $nested) { throw $nested; }', 0];
        yield 'every nested catch has an outcome' => ['try { return recover($error); } catch (LogicException $nested) { return false; } catch (RuntimeException $nested) { return []; }', 0];
        yield 'nested try can still fall through' => ['try { recover($error); } catch (RuntimeException $nested) { return []; }', 1];
        yield 'one nested catch can still fall through' => ['try { return recover($error); } catch (LogicException $nested) { report($nested); } catch (RuntimeException $nested) { return []; }', 1];
        yield 'nested bare return hides failure' => ['try { return recover($error); } catch (RuntimeException $nested) { return; }', 1];
        yield 'finally can override nested outcomes' => ['try { return recover($error); } catch (RuntimeException $nested) { return []; } finally { return; }', 1];
        yield 'closure outcomes do not terminate a nested try' => ['try { $fallback = fn () => null; } catch (RuntimeException $nested) { return []; }', 1];
        yield 'closure jumps do not escape a nested try' => ['try { $callback = function () { foreach ([1] as $item) { break; } }; return recover($error); } catch (RuntimeException $nested) { return []; }', 0];
        yield 'two local levels' => ['foreach ([1] as $entry) { switch ($entry) { case 1: break 2; } } return false;', 0];
        yield 'explicit single level' => ['foreach ([1] as $entry) { continue 1; } return false;', 0];
        yield 'local loop ends before fallback' => ['foreach ([1] as $entry) { break; } return false;', 0];
        yield 'unreachable jump after fallback' => ['return false; goto done; done: report();', 0];
        yield 'empty catch' => ['', 1];
        yield 'logging then continuing' => ['report($error);', 1];
        yield 'void guard before fallback' => ['if (recoverable($error)) { return; } return null;', 1];
        yield 'closure void return does not affect fallback' => ['$callback = function () { return; }; return null;', 0];
        yield 'bare return' => ['return;', 1];
        yield 'null fallback' => ['return null;', 0];
        yield 'false fallback' => ['return false;', 0];
        yield 'structured error' => ['return ["error" => $error->getMessage()];', 0];
        yield 'cleanup then rethrow' => ['cleanup(); throw $error;', 0];
        yield 'translated exception' => ['throw new RuntimeException("Failed", 0, $error);', 0];
        yield 'all branches handled' => ['if (recoverable($error)) { return null; } else { throw $error; }', 0];
        yield 'elseif handled' => ['if (first($error)) { return null; } elseif (second($error)) { return false; } else { throw $error; }', 0];
        yield 'one branch continues' => ['if (recoverable($error)) { return null; } else { report($error); }', 1];
        yield 'conditional return only' => ['if (recoverable($error)) { return null; }', 1];
        yield 'guard then rethrow' => ['if (recoverable($error)) { return null; } throw $error;', 0];
        yield 'closure return is not catch outcome' => ['$fallback = fn () => null;', 1];
        yield 'nested closure return' => ['$fallback = function () { return null; };', 1];
    }

    #[DataProvider('nestedJumps')]
    public function testNestedFallbackCannotHideAnEscapingJump(string $body): void
    {
        $source = 'function run() { foreach ([1] as $item) { try { work(); } catch (\\Throwable $error) { '.$body.' } } done: report(); }';
        $file = new FileFacts('/handler.php', '', $this->parseSnippet($source), []);

        self::assertCount(1, iterator_to_array((new NoCatchAllExceptions)->checkFile($file)));
    }

    public static function nestedJumps(): \Iterator
    {
        yield 'direct break' => ['break; return recover();'];
        yield 'conditional continue' => ['if (retry()) { continue; } return false;'];
        yield 'direct goto' => ['goto done; return false;'];
        yield 'jump beyond local loop' => ['foreach ([1] as $entry) { break 2; } return false;'];
        yield 'break before unreachable return' => ['try { break; return recover(); } catch (RuntimeException $nested) { return []; }'];
        yield 'continue before unreachable return' => ['try { continue; return recover(); } catch (RuntimeException $nested) { return []; }'];
        yield 'conditional break before return' => ['try { if (stop()) { break; } return recover(); } catch (RuntimeException $nested) { return []; }'];
        yield 'goto before unreachable return' => ['try { goto done; return recover(); } catch (RuntimeException $nested) { return []; }'];
        yield 'jump in recovery path' => ['try { return recover(); } catch (RuntimeException $nested) { continue; return []; }'];
    }

    #[DataProvider('contractScopes')]
    public function testContractsExemptOnlyTheNamedDeclaredMethod(string $source, array $contracts, int $expected): void
    {
        $nodes = (new NodeTraverser(
            new NameResolver,
            new ParentConnectingVisitor,
        ))->traverse($this->parseSnippet($source));
        $file = new FileFacts('/handler.php', '', $nodes, []);

        $this->assertCount($expected, iterator_to_array((new NoCatchAllExceptions(contracts: $contracts))->checkFile($file)));
    }

    public static function contractScopes(): \Iterator
    {
        yield 'exact method only' => [
            'namespace App; class Client { function cleanup() { try { work(); } catch (\\Throwable $e) {} } function run() { try { work(); } catch (\\Throwable $e) {} } }',
            ['App\\Client::cleanup'], 1,
        ];
        yield 'case insensitive method identity' => [
            'namespace App; class Client { function cleanup() { try { work(); } catch (\\Throwable $e) {} } }',
            ['app\\client::CLEANUP'], 0,
        ];
        yield 'same name in another class' => [
            'namespace App; class Other { function cleanup() { try { work(); } catch (\\Throwable $e) {} } }',
            ['App\\Client::cleanup'], 1,
        ];
        yield 'overridden method is not exempt' => [
            'namespace App; class Client { function cleanup() { try { work(); } catch (\\Throwable $e) {} } } class Child extends Client { function cleanup() { try { work(); } catch (\\Throwable $e) {} } }',
            ['App\\Client::cleanup'], 1,
        ];
        yield 'wildcards do not exempt methods' => [
            'namespace App; class Client { function cleanup() { try { work(); } catch (\\Throwable $e) {} } }',
            ['App\\*::cleanup'], 1,
        ];
        yield 'anonymous class inside a contract is not exempt' => [
            'namespace App; class Client { function cleanup() { return new class { function cleanup() { try { work(); } catch (\\Throwable $e) {} } }; } }',
            ['App\\Client::cleanup'], 1,
        ];
        yield 'nested closure is not exempt' => [
            'namespace App; class Client { function cleanup() { return function () { try { work(); } catch (\\Throwable $e) {} }; } }',
            ['App\\Client::cleanup'], 1,
        ];
        yield 'named nested function is not exempt' => [
            'namespace App; class Client { function cleanup() { function nested() { try { work(); } catch (\\Throwable $e) {} } } }',
            ['App\\Client::cleanup'], 1,
        ];
    }

    public function testSpecificExceptionsAreAllowedWithoutAnOutcome(): void
    {
        $file = new FileFacts('/handler.php', '', $this->parseSnippet(
            'try { work(); } catch (RuntimeException $error) { report($error); }',
        ), []);

        $this->assertSame([], iterator_to_array((new NoCatchAllExceptions)->checkFile($file)));
    }

    #[DataProvider('sourceTerminalCalls')]
    public function testSourceTerminalCallsRequireAnExactNativeOutcome(string $declarations, string $call, int $expected, bool $classCaller = false, string $other = ''): void
    {
        $root = sys_get_temp_dir().'/soda-terminal-catch-'.bin2hex(random_bytes(6));
        mkdir($root);
        $declaration = $root.'/Declarations.php';
        $caller = $root.'/Caller.php';
        file_put_contents($declaration, '<?php namespace App; '.$declarations);
        $target = 'function target($service, $class, $method) { try { work(); } catch (\\Throwable $error) { '.$call.' } }';
        $target = $classCaller ? 'class Consumer { public '.$target.' }' : $target;
        file_put_contents($caller, '<?php namespace App; use App\\Terminator as Boundary;'."\n".$target.'
            function genuinelyContinues() { try { work(); } catch (\\Throwable $error) { report($error); } }
            function throwsDirectly() { try { work(); } catch (\\Throwable $error) { throw $error; } }'.$other);

        try {
            foreach ([[new NoCatchAllExceptions], RuleCatalog::standard()] as $checks) {
                foreach ([[$declaration, $caller], [$caller, $declaration]] as $paths) {
                    $result = (new Runner)->check($paths, $checks);
                    self::assertSame([], $result->violations->filter(static fn ($row): bool => $row->rule === 'parse_error')->all());
                    $findings = $result->violations->filter(static fn ($row): bool => $row->rule === 'no_catch_all_exceptions')->values();
                    $genuine = $findings->filter(static fn ($row): bool => $row->line === 3)->values();
                    self::assertCount(1, $genuine);
                    self::assertSame($caller, $genuine[0]->file);
                    self::assertNull($genuine[0]->class);
                    self::assertNull($genuine[0]->method);
                    self::assertSame(1, $genuine[0]->value);
                    self::assertSame(0, $genuine[0]->threshold);
                    self::assertSame('A broad catch continues without returning a value or throwing. Make the failure outcome explicit.', $genuine[0]->message);
                    $targets = $findings->filter(static fn ($row): bool => $row->line === 2)->values();
                    self::assertCount($expected, $targets);
                    self::assertCount($expected + 1, $findings);
                    if ($expected !== 0) {
                        self::assertSame([...$genuine[0]->toArray(), 'line' => 2], $targets[0]->toArray());
                    }
                }
            }
        } finally {
            unlink($declaration);
            unlink($caller);
            rmdir($root);
        }
    }

    public static function sourceTerminalCalls(): iterable
    {
        $exit = 'class Terminator { public static function stop($error) { report($error); exit(1); } }';

        $variadic = 'class Terminator { public static function stop(...$errors): never { throw new \RuntimeException; } }';
        yield 'variadic terminal accepts zero arguments' => [$variadic, 'Terminator::stop();', 0];
        yield 'variadic terminal accepts multiple arguments' => [$variadic, 'Terminator::stop($error, 1, 2);', 0];
        yield 'variadic terminal still needs the required prefix' => [str_replace('...$errors', '$failure, ...$errors', $variadic), 'Terminator::stop();', 1];
        yield 'variadic generator does not execute its terminal expression' => ['class Terminator { public static function stop(...$errors) { yield $errors; exit(1); } }', 'Terminator::stop();', 1];

        yield 'named exit in static method' => ['class Terminator { public static function stop($error) { exit(status: 1); } }', 'Terminator::stop($error);', 0];
        yield 'terminal match in static method' => ['class Terminator { public static function stop($error) { match (code()) { 1 => exit, default => throw $error }; } }', 'Terminator::stop($error);', 0];
        yield 'terminal ternary in static method' => ['class Terminator { public static function stop($error) { fatal() ? exit : throw $error; } }', 'Terminator::stop($error);', 0];
        yield 'yield inside a closure does not defer the enclosing throw' => ['class Terminator { public static function stop($error) { throw failure(fn () => yield $error); } }', 'Terminator::stop($error);', 0];
        yield 'yield inside an anonymous method does not defer the enclosing throw' => ['class Terminator { public static function stop($error) { throw failure(new class { function errors() { yield 1; } }); } }', 'Terminator::stop($error);', 0];
        yield 'yield in anonymous constructor arguments defers the enclosing throw' => ['class Terminator { public static function stop($error) { throw failure(new class(yield 1) { function __construct($detail) {} }); } }', 'Terminator::stop($error);', 1];
        yield 'yield in terminal subject defers execution' => ['class Terminator { public static function stop($error) { match (yield 1) { default => throw $error }; } }', 'Terminator::stop($error);', 1];
        yield 'yield from in terminal operand defers execution' => ['class Terminator { public static function stop($error) { exit(yield from errors()); } }', 'Terminator::stop($error);', 1];
        yield 'terminal at the fact limit with trailing comment' => ['class Terminator { public static function stop() { '.str_repeat('report();', 255).'exit; /* unreachable */ } }', 'Terminator::stop();', 0];
        yield 'enum in another file can return' => [$exit, 'Terminator::stop($error);', 1, false, 'enum TERMINATOR { public static function stop($error) {} }'];
        yield 'trait in another file shares the same name' => [$exit, 'Terminator::stop($error);', 1, false, 'trait Terminator {}'];
        yield 'interface in another file shares the same name' => [$exit, 'Terminator::stop($error);', 1, false, 'interface Terminator {}'];
        yield 'unrelated enum has a separate identity' => [$exit, 'Terminator::stop($error);', 0, false, 'enum Other {}'];
        yield 'quoted terminal method' => [$exit, 'Terminator::{"STOP"}($error);', 0];
        yield 'quoted callable reference' => [$exit, 'Terminator::{"STOP"}(...);', 1];
        yield 'explicit class native exit body' => [$exit, 'Terminator::stop($error);', 0];
        yield 'class caller observes exact static terminal' => [$exit, 'Terminator::stop($error);', 0, true];
        yield 'imported alias identifies native exit body' => [$exit, 'Boundary::stop($error);', 0];
        yield 'comment after terminal call' => ['class Terminator { public static function stop($error): never { dispatch($error); } }', 'Terminator::stop($error); /* unreachable */', 0];
        yield 'native never contract' => ['class Terminator { public static function stop($error): never { dispatch($error); } }', 'Terminator::stop($error);', 0];
        yield 'PHPDoc alone cannot terminate catch' => ['class Terminator { /** @return never */ public static function stop($error) { report($error); } }', 'Terminator::stop($error);', 1];
        yield 'unknown class binding' => [$exit, 'UnknownTerminator::stop($error);', 1];
        yield 'unknown selected method' => [$exit, 'Terminator::other($error);', 1];
        yield 'conditional declaration is not an unconditional binding' => ['if (enabled()) { '.$exit.' }', 'Terminator::stop($error);', 1];
        yield 'ambiguous alternatives can select a returning declaration' => ['if (enabled()) { '.$exit.' } else { class Terminator { public static function stop($error) {} } }', 'Terminator::stop($error);', 1];
        yield 'open instance receiver can select a returning method' => ['class Terminator { public function stop($error) { exit(1); } } class Returning extends Terminator { public function stop($error) {} }', '$service->stop($error);', 1];
        yield 'dynamic class is not the declared terminal binding' => [$exit, '$class::stop($error);', 1];
        yield 'dynamic method can select another target' => [$exit, 'Terminator::$method($error);', 1];
        yield 'first class callable creation does not terminate catch' => [$exit, 'Terminator::stop(...);', 1];
        if (class_exists(ArgPlaceholder::class)) {
            yield 'partial application does not terminate catch' => [$exit, 'Terminator::stop(?);', 1];
        }
        yield 'named argument needs a binding proof' => [$exit, 'Terminator::stop(error: $error);', 1];
        yield 'unpacked argument needs a binding proof' => [$exit, 'Terminator::stop(...[$error]);', 1];
        yield 'missing required argument is an unsupported invocation' => [$exit, 'Terminator::stop();', 1];
        yield 'generator body does not execute native exit on call' => ['class Terminator { public static function stop($error) { yield $error; exit(1); } }', 'Terminator::stop($error);', 1];
        yield 'native exit after a possible normal return is insufficient' => ['class Terminator { public static function stop($error) { if (recoverable($error)) { return; } exit(1); } }', 'Terminator::stop($error);', 1];
    }

    #[DataProvider('returnedCatchBindings')]
    public function testAnImmediateReturnPreservesAnExplicitCatchOutcome(string $source, int $expected, bool $namespaced = true): void
    {
        $root = sys_get_temp_dir().'/soda-returned-catch-'.bin2hex(random_bytes(6));
        self::assertTrue(mkdir($root));
        $declaration = $root.'/Declarations.php';
        $caller = $root.'/Caller.php';
        self::assertNotFalse(file_put_contents($declaration, '<?php namespace App; class Outcome { public function __construct(public mixed $result, public mixed $other = null) {} } class Mutator { public function __construct(&$value) { $value = "success"; } }'));
        self::assertNotFalse(file_put_contents($caller, ($namespaced ? '<?php namespace App;' : '<?php')."\n".$source."\n".'function genuinelyContinues() { try { work(); } catch (\\Throwable $error) { report($error); } }'));

        try {
            foreach ([[new NoCatchAllExceptions], RuleCatalog::standard()] as $checks) {
                foreach ([[$declaration, $caller], [$caller, $declaration]] as $paths) {
                    $result = (new Runner)->check($paths, $checks);
                    self::assertSame([], $result->violations->filter(static fn ($row): bool => $row->rule === 'parse_error')->all());
                    $findings = $result->violations->filter(static fn ($row): bool => $row->rule === 'no_catch_all_exceptions')->values();
                    $genuine = $findings->filter(static fn ($row): bool => $row->line === 3)->values();
                    self::assertCount(1, $genuine);
                    self::assertSame([
                        'rule'    => 'no_catch_all_exceptions', 'file' => $caller, 'method' => null, 'class' => null,
                        'line'    => 3, 'value' => 1, 'threshold' => 0,
                        'message' => 'A broad catch continues without returning a value or throwing. Make the failure outcome explicit.',
                    ], $genuine[0]->toArray());
                    $targets = $findings->filter(static fn ($row): bool => $row->line === 2)->values();
                    self::assertCount($expected, $targets);
                    self::assertCount($expected + 1, $findings);
                    foreach ($targets as $target) {
                        self::assertSame([...$genuine[0]->toArray(), 'line' => 2], $target->toArray());
                    }
                }
            }
        } finally {
            unlink($declaration);
            unlink($caller);
            rmdir($root);
        }
    }

    public static function returnedCatchBindings(): iterable
    {
        $try = 'try { $result = work(); } catch (\\Throwable $error) { $result = fallback($error); }';

        yield 'local exception' => ['function target(){try{work();}catch(Exception $e){report($e);}}', 0];
        yield 'imported specific exception' => ['use Domain\Exception; function target(){try{work();}catch(Exception $e){report($e);}}', 0];
        yield 'mixed case global exception' => ['function target(){try{work();}catch(\eXcEpTiOn $e){report($e);}}', 1];
        yield 'imported broad union' => ['use Exception as Failure; function target(){try{work();}catch(Failure|\Error $e){report($e);}}', 1];
        yield 'deferred local exception' => ['function target(){try{work();}catch(Exception $e){Log::report($e);}}', 0];
        yield 'deferred namespaced throwable' => ['function target(){try{work();}catch(\Domain\Throwable $e){Log::report($e);}}', 0];
        yield 'deferred mixed case global throwable' => ['function target(){try{work();}catch(\THROWABLE $e){Log::report($e);}}', 1];
        yield 'deferred imported broad union' => ['use Exception as Failure; function target(){try{work();}catch(Failure|\Error $e){Log::report($e);}}', 1];
        yield 'selector retry with comments' => ['function target($selectors){foreach((array)$selectors as$selector){try{return probe($selector); /* success */}catch(\\Exception $error){/* retry */} /* next */}throw$error;}', 0];
        yield 'selector retry: direct function retry' => ['function target($selectors){foreach((array)$selectors as$selector){try{return probe($selector);}catch(\\Exception $error){}}throw$error;}', 0];
        yield 'selector retry: direct method retry' => ['class Target{function run($selectors){foreach((array)$selectors as$selector){try{return probe($selector);}catch(\\Exception $error){}}throw$error;}}', 0];
        yield 'selector retry: closure scope remains unsupported' => ['function outer($selectors){return function()use($selectors){foreach((array)$selectors as$selector){try{return probe($selector);}catch(\\Exception $error){}}throw$error;};}', 1];
        yield 'selector retry: own anonymous method retry' => ['function outer(){return new class{function run($selectors){foreach((array)$selectors as$selector){try{return probe($selector);}catch(\\Exception $error){}}throw$error;}};}', 0];
        yield 'selector retry: byref parameter error' => ['function target($selectors,&$error){foreach((array)$selectors as$selector){try{return probe($selector);}catch(\\Exception $error){}}throw$error;}', 1];
        yield 'selector retry: byref closure capture error' => ['function outer($selectors,&$error){return function()use($selectors,&$error){foreach((array)$selectors as$selector){try{return probe($selector);}catch(\\Exception $error){}}throw$error;};}', 1];
        yield 'selector retry: prior error reference alias' => ['function target($selectors){$alias=&$error;foreach((array)$selectors as$selector){try{return probe($selector);}catch(\\Exception $error){}}throw$error;}', 1];
        yield 'selector retry: prior global error' => ['function target($selectors){global$error;foreach((array)$selectors as$selector){try{return probe($selector);}catch(\\Exception $error){}}throw$error;}', 1];
        yield 'selector retry: prior static error' => ['function target($selectors){static$error;foreach((array)$selectors as$selector){try{return probe($selector);}catch(\\Exception $error){}}throw$error;}', 1];
        yield 'selector retry: return expression error escape' => ['function target($selectors){foreach((array)$selectors as$selector){try{return probe($error,$selector);}catch(\\Exception$error){}}throw$error;}', 1];
        yield 'selector retry: return expression byref capture' => ['function target($selectors){foreach((array)$selectors as$selector){try{return invoke(function()use(&$error){});}catch(\\Exception$error){}}throw$error;}', 1];
        yield 'selector retry: return expression eval' => ['function target($selectors){foreach((array)$selectors as$selector){try{return eval("probe();");}catch(\\Exception$error){}}throw$error;}', 1];
        yield 'selector retry: return expression include' => ['function target($selectors){foreach((array)$selectors as$selector){try{return include "foreign.php";}catch(\\Exception$error){}}throw$error;}', 1];
        $attempt = 'function target($selectors){foreach((array)$selectors as $selector){try{return probe(extract($selector));}catch(\\Exception $error){}}throw $error;}';
        $snapshot = static fn (string $call): string => str_replace('extract($selector)', $call, $attempt);
        yield 'selector retry: snapshot of previous failure' => [$snapshot('get_defined_vars()'), 1];
        $parameterSnapshot = static fn (string $call): string => str_replace('target($selectors)', 'target($selectors, $error = null)', $snapshot($call));
        yield 'selector retry: all arguments can expose a previous failure' => [$parameterSnapshot('func_get_args()'), 1];
        yield 'selector retry: named argument position can expose a previous failure' => [$parameterSnapshot('func_get_arg(position: 1)'), 1];
        yield 'selector retry: unrelated argument position keeps the failure local' => [$parameterSnapshot('func_get_arg(0)'), 0];
        yield 'selector retry: variadic rebinding does not replace the original arguments' => [str_replace('$error = null', '...$error', $parameterSnapshot('func_get_args()')), 0];
        yield 'selector retry: argument snapshot without a matching parameter' => [$snapshot('func_get_args()'), 0];
        yield 'selector retry: compact previous failure' => [$snapshot('compact("selector", "error")'), 1];
        yield 'selector retry: nested failure name' => [$snapshot('compact([["error"]])'), 1];
        yield 'selector retry: computed local' => [$snapshot('compact($selector)'), 1];
        yield 'selector retry: alias of native compact' => ['use function compact as gather; '.$snapshot('gather("error")'), 1];
        yield 'selector retry: other local' => [$snapshot('compact(["error" => "selector", "Error"])'), 0];
        yield 'selector retry: library compact' => ['use function Library\compact; '.$snapshot('compact("error")'), 0];
        yield 'selector retry: local snapshot' => ['function get_defined_vars() { return []; } '.$snapshot('get_defined_vars()'), 0];
        yield 'selector retry: conditional override' => ['if (enabled()) { function extract($item){return $item;} } '.$attempt, 1];
        yield 'selector retry: catch variable used as input' => ['function target($error){foreach((array)$error as $selector){try{return probe($selector);}catch(\\Exception $error){}}throw $error;}', 1];
        yield 'selector retry: qualified library function' => [str_replace('extract(', '\\Library\\extract(', $attempt), 0];
        yield 'selector retry: imported library function' => ['use function Library\\extract; '.$attempt, 0];
        yield 'selector retry: local function' => ['function extract($item){return $item;} '.$attempt, 0];
        yield 'selector retry: explicit native function' => [str_replace('extract(', '\\ExTrAcT(', $attempt), 1];
        yield 'selector retry: imported native function' => ['use function extract as unpackFields; '.str_replace('extract(', 'unpackFields(', $attempt), 1];
        yield 'selector retry: return expression extract' => ['function target($selectors,$values){foreach((array)$selectors as$selector){try{return extract($values);}catch(\\Exception$error){}}throw$error;}', 1];
        yield 'selector retry: catch writes binding' => ['function target($selectors){foreach((array)$selectors as$selector){try{return probe($selector);}catch(\\Exception$error){$error=null;}}throw$error;}', 1];
        yield 'selector retry: another catch continues' => ['function target($selectors){foreach((array)$selectors as$selector){try{return probe($selector);}catch(\\RuntimeException$other){}catch(\\Exception$error){}}throw$error;}', 1];
        yield 'selector retry: finally overrides failure' => ['function target($selectors){foreach((array)$selectors as$selector){try{return probe($selector);}catch(\\Exception$error){}finally{return;}}throw$error;}', 1];
        yield 'selector retry: outer finally overrides failure' => ['function target($selectors){try{foreach((array)$selectors as$selector){try{return probe($selector);}catch(\\Exception $error){}}throw$error;}finally{return;}}', 1];
        yield 'selector retry: intervening binding rewrite' => ['function target($selectors){foreach((array)$selectors as$selector){try{return probe($selector);}catch(\\Exception$error){}}$error=null;throw$error;}', 1];
        yield 'selector retry: different throw binding' => ['function target($selectors,$other){foreach((array)$selectors as$selector){try{return probe($selector);}catch(\\Exception$error){}}throw$other;}', 1];
        yield 'selector retry: byref foreach target' => ['function target($selectors){foreach((array)$selectors as&$selector){try{return probe($selector);}catch(\\Exception$error){}}throw$error;}', 1];
        yield 'selector retry: goto from catch' => ['function target($selectors){foreach((array)$selectors as$selector){try{return probe($selector);}catch(\\Exception$error){goto end;}}throw$error;end:return;}', 1];
        yield 'selector retry: break from catch' => ['function target($selectors){foreach((array)$selectors as$selector){try{return probe($selector);}catch(\\Exception$error){break;}}throw$error;}', 1];
        yield 'selector retry: nested fallback cannot donate' => ['function target($selectors){foreach((array)$selectors as$selector){try{return probe($selector);}catch(\\Exception$error){$fallback=function()use($error){throw$error;};}}}', 1];
        yield 'selector retry: closure inside finally remains unsupported' => ['function outer($selectors){try{return function()use($selectors){foreach((array)$selectors as$selector){try{return probe($selector);}catch(\\Exception $error){}}throw$error;};}finally{report();}}', 1];
        yield 'selector retry: iterator unknown' => ['function target($selectors){foreach($selectors as$selector){try{return probe($selector);}catch(\\Exception$error){}}throw$error;}', 1];

        yield 'commented empty statement before local return' => ['function target() { '.$try.' /* fallback */ ; return $result; }', 0];
        yield 'commented empty statements at file scope' => [$try.' /* first */ ; /* second */ ; return $result;', 0, false];
        yield 'commented empty statement before work' => ['function target() { '.$try.' /* fallback */ ; record(); return $result; }', 1];
        yield 'literal variable name carries local fallback' => ['function target() { '.$try.' return ${"result"}; }', 0];
        yield 'literal variable name in a returned array carries fallback' => ['function target() { '.$try.' return [${"result"}]; }', 0];
        yield 'literal variable name in a constructor carries fallback' => ['function target() { '.$try.' return new Outcome(${"result"}); }', 0];
        yield 'dynamic variable name remains unknown' => ['function target($name) { '.$try.' return ${$name}; }', 1];
        yield 'direct local fallback' => ['function target() { '.$try.' return $result; }', 0];
        yield 'class caller carries fallback in explicit allocation' => ['class Consumer { public function target() { '.$try.' return new Outcome($result); } }', 0];
        yield 'lexical self carries fallback' => ['final class Result { public function __construct(public mixed $value) {} public static function target() { '.$try.' return new self(value: $result); } }', 0];
        yield 'late static construction stays unresolved' => ['class Result { public function __construct(public mixed $value) {} public static function target() { '.$try.' return new static($result); } }', 1];
        yield 'closure retains lexical self' => ['final class Result { public function __construct(public mixed $value) {} public static function target() { return static function () { '.$try.' return new self($result); }; } }', 0];
        yield 'named constructor value carries fallback' => ['function target() { '.$try.' return new Outcome(value: $result); }', 0];
        yield 'mixed arguments carry nested fallback' => ['function target() { '.$try.' return new Outcome(false, data: ["error" => $result]); }', 0];
        yield 'named argument discards fallback' => ['function target() { '.$try.' return new Outcome(value: null); }', 1];
        yield 'named argument can rebind fallback' => ['function target() { '.$try.' return new Outcome(code: rebind($result), value: $result); }', 1];
        yield 'unpacked argument remains unknown' => ['function target() { '.$try.' return new Outcome(...$result); }', 1];
        yield 'native array value carries fallback' => ['function target() { '.$try.' return ["error" => $result, "other" => null]; }', 0];
        yield 'currently running finally cannot override its own return' => ['function target() { try { work(); } finally { '.$try.' return $result; } }', 0];
        yield 'nested callable separates enclosing finally' => ['function target() { try { return function () { '.$try.' return $result; }; } finally { return; } }', 0];
        yield 'discarded fallback' => ['function target() { try { work(); } catch (\\Throwable $error) { $discarded = fallback($error); } return new Outcome("success"); }', 1];
        yield 'overwritten fallback' => ['function target() { '.$try.' $result = "success"; return $result; }', 1];
        yield 'conditional assignment does not define every path' => ['function target() { try { work(); } catch (\\Throwable $error) { if (recoverable($error)) { $result = fallback($error); } } return $result; }', 1];
        yield 'bare return remains a silent path' => ['function target() { try { work(); } catch (\\Throwable $error) { if (recoverable($error)) { return; } $result = fallback($error); } return $result; }', 1];
        yield 'jump bypasses assignment' => ['function target() { try { work(); } catch (\\Throwable $error) { goto skipped; $result = fallback($error); } return $result; skipped: return "success"; }', 1];
        yield 'own finally can replace binding' => ['function target() { '.$try.' finally { $result = "success"; } return $result; }', 1];
        yield 'enclosing finally can replace outcome' => ['function target() { try { '.$try.' return $result; } finally { return "success"; } }', 1];
        yield 'deferred assignment does not define fallback' => ['function target() { $result = "success"; try { work(); } catch (\\Throwable $error) { $set = function () use (&$result) { $result = fallback(); }; } return $result; }', 1];
        yield 'earlier argument call can rebind fallback' => ['function target() { '.$try.' return new Outcome(rebind($result), $result); }', 1];
        yield 'earlier nested allocation can rebind fallback' => ['function target() { '.$try.' return new Outcome(new Mutator($result), $result); }', 1];
        yield 'returned closure defers value use' => ['function target() { '.$try.' return fn () => $result; }', 1];
        yield 'array reference is unsupported' => ['function target() { '.$try.' return [&$result]; }', 1];
        yield 'negative key keeps fallback' => ['function target() { '.$try.' return [-1 => $result]; }', 0];
        yield 'positive signed key keeps fallback' => ['function target() { '.$try.' return [+1 => $result]; }', 0];
        yield 'negative numeric string replaces fallback' => ['function target() { '.$try.' return [-1 => $result, "-1" => null]; }', 1];
        yield 'duplicate string key erases fallback' => ['function target() { '.$try.' return ["result" => $result, "result" => null]; }', 1];
        yield 'numeric string key collides with integer' => ['function target() { '.$try.' return [1 => $result, "1" => null]; }', 1];
        yield 'boolean key collides with integer' => ['function target() { '.$try.' return [1 => $result, true => null]; }', 1];
        yield 'null key collides with empty string' => ['function target() { '.$try.' return ["" => $result, null => null]; }', 1];
        yield 'explicit key replaces implicit value' => ['function target() { '.$try.' return [$result, 0 => null]; }', 1];
        yield 'duplicate nested array key erases wrapper payload' => ['function target() { '.$try.' return new Outcome(["result" => $result, "result" => null]); }', 1];
        yield 'empty catch immediately returns false' => ['function target() { try { return work(); } catch (\\Throwable $error) {} return false; }', 0];
        yield 'comment-only catch immediately returns false' => ['function target() { try { return work(); } catch (\\Throwable $error) { /* deliberate fallback */ } return false; }', 0];
        yield 'empty catch immediately returns null' => ['function target() { try { return work(); } catch (\\Throwable $error) {} return null; }', 0];
        yield 'empty catch immediately returns native array' => ['function target() { try { return work(); } catch (\\Throwable $error) {} return []; }', 0];
        yield 'empty catch immediately returns explicit allocation' => ['function target() { try { return work(); } catch (\\Throwable $error) {} return new Outcome(null); }', 0];
        yield 'empty catch with following bare return' => ['function target() { try { work(); } catch (\\Throwable $error) {} return; }', 1];
        yield 'empty catch has intervening work' => ['function target() { try { return work(); } catch (\\Throwable $error) {} record(); return false; }', 1];
        yield 'return belongs to a different statement list' => ['function target($enabled) { if ($enabled) { try { return work(); } catch (\\Throwable $error) {} } return false; }', 1];
        yield 'empty catch has own finally' => ['function target() { try { return work(); } catch (\\Throwable $error) {} finally { cleanup(); } return false; }', 1];
        yield 'empty catch has enclosing finally' => ['function target() { try { try { return work(); } catch (\\Throwable $error) {} return false; } finally { return true; } }', 1];
        yield 'empty catch immediately returns an effectful expression' => ['function target() { try { return work(); } catch (\\Throwable $error) {} return recover(); }', 0];
        yield 'empty catch immediately returns the final array value' => ['function target() { try { return work(); } catch (\\Throwable $error) {} return [0 => false, "0" => true]; }', 0];
        yield 'top-level catch immediately returns a value' => ['try { return work(); } catch (\\Throwable $error) {} return false;', 0, false];
        yield 'return in the same conditional branch' => ['function target($enabled) { if ($enabled) { try { return work(); } catch (\\Throwable $error) {} return false; } return true; }', 0];
        yield 'multiple empty catches share explicit fallback' => ['function target() { try { return work(); } catch (\\Exception $error) {} catch (\\Throwable $error) { /* fallback */ } return false; }', 0];
        yield 'empty recovery does not exempt another nonempty catch' => ['function target() { try { return work(); } catch (\\Exception $error) { report($error); } catch (\\Throwable $error) {} return false; }', 1];
    }

    public function testAnExplicitFallbackPreservesTheSeparateEmptyCatchDiagnostic(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-empty-catch-fallback-');
        self::assertIsString($path);
        self::assertNotFalse(file_put_contents($path, '<?php function fallback() { try { return work(); } catch (Throwable $error) {} return false; }'));

        try {
            $result = (new Runner)->check([$path], [new NoCatchAllExceptions, new NoEmptyCatchBlocks]);
            self::assertSame([
                ['rule'    => 'max_empty_catch_blocks', 'file' => $path, 'method' => 'fallback', 'class' => null,
                    'line' => 1, 'value' => 1, 'threshold' => 0, 'message' => 'Empty catch block'],
            ], $result->violations->map(static fn ($row): array => $row->toArray())->all());
        } finally {
            unlink($path);
        }
    }

    public function testStandardRunnerAcceptsACompleteNestedFallback(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-catch-fallback-');
        self::assertIsString($path);
        file_put_contents($path, '<?php function fallback() { try { return load(); } catch (Throwable $error) { try { return recover(); } catch (Throwable $nested) { return []; } } } function swallowed() { try { work(); } catch (Throwable $error) { report($error); } }');

        try {
            $result = (new Runner)->check([$path], RuleCatalog::standard());
            $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_catch_all_exceptions')->values();
            self::assertCount(1, $findings);
            self::assertSame($path, $findings[0]->file);
        } finally {
            unlink($path);
        }
    }

    public function testStandardRunnerAcceptsAnExplicitExitStatus(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-catch-exit-');
        self::assertIsString($path);
        file_put_contents($path, '<?php function terminate() { try { work(); } catch (Throwable $error) { report($error); exit(1); } } function swallowed() { try { work(); } catch (Throwable $error) { report($error); } }');

        try {
            $result = (new Runner)->check([$path], RuleCatalog::standard());
            $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_catch_all_exceptions')->values();
            self::assertCount(1, $findings);
            self::assertSame($path, $findings[0]->file);
        } finally {
            unlink($path);
        }
    }
}
