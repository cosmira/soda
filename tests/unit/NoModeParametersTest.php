<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Analysis\Usage\ParameterInputFacts;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Architecture\NoModeParameters;
use Cosmira\Soda\Tests\FiveRuleFixture;
use PhpParser\Node\ArgPlaceholder;
use PhpParser\Node\Stmt\Function_;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NoModeParametersTest extends TestCase
{
    public function testModePositionFollowsTheRemainingDeclarationOrder(): void
    {
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse(
            '<?php function deliver($removed, bool $queued) { return $queued ? enqueue() : send(); }'
        );
        [$function] = $nodes;
        self::assertInstanceOf(Function_::class, $function);
        unset($function->params[0]);

        self::assertSame(['queued' => 0], array_column(ParameterInputFacts::modeSelections($nodes), 'position', 'name'));
    }

    #[DataProvider('cases')]
    public function testSelectorsAndDataBoundaries(string $body, int $expected): void
    {
        $source = '<?php function execute($mode) { '.$body.' }';
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse($source);
        $findings = iterator_to_array((new NoModeParameters)->checkFile(new FileFacts('/project/modes.php', $source, $nodes, [])));
        self::assertCount($expected, $findings);
        if ($expected !== 0) {
            self::assertSame(1, $findings[0]->line);
            self::assertSame(1, $findings[0]->value);
            self::assertSame(0, $findings[0]->threshold);
            self::assertStringContainsString('$mode', $findings[0]->message);
        }
    }

    #[DataProvider('booleanChoices')]
    public function testBooleanChoices(string $body, int $expected): void
    {
        $source = '<?php function deliver(bool $queued, string $address) { '.$body.' }';
        $findings = FiveRuleFixture::findings(new NoModeParameters, $source);

        self::assertCount($expected, $findings);
        if ($expected > 0) {
            self::assertStringContainsString('$queued', $findings[0]->message);
        }
    }

    public function testBooleanVariadicsAreArraysEvenWhenOneFalseValueIsPassed(): void
    {
        $findings = FiveRuleFixture::findings(new NoModeParameters, <<<'PHP'
            <?php
            function run(bool ...$flags) {
                $empty = ! $flags;
                return $empty ? defaults() : combine($flags);
            }
            run(false);
            PHP);

        self::assertSame([], $findings);
    }

    public function testEachLineIsReportedOnceEvenWithTwoChoicesOnIt(): void
    {
        $findings = FiveRuleFixture::findings(new NoModeParameters, <<<'PHP'
            <?php
            function publish(bool $later) {
                $later ? queue() : send(); $later ? deferLog() : logNow();
                $later ? markQueued() : markSent();
            }
            PHP);
        self::assertCount(1, $findings);
        self::assertStringContainsString('at lines 3, 4.', $findings[0]->message);
    }

    public static function booleanChoices(): iterable
    {
        yield 'replacement count replaces flag' => ['str_replace("a", "b", $address, count: $queued); return $queued ? send() : enqueue();', 0];
        yield 'native result replaces flag' => ['parse_str($address, $queued); return $queued ? send() : enqueue();', 0];
        yield 'native result keeps earlier copy' => ['$later = $queued; parse_str($address, $queued); return $later ? send() : enqueue();', 1];
        yield 'comments after choices' => ['if ($queued) { enqueue(); /* deferred */ } else { send(); /* synchronous */ }', 1];
        yield 'loop value replaces flag' => ['foreach (flags() as $queued) { return $queued ? send() : enqueue(); }', 0];
        yield 'initializer replaces flag' => ['for ($queued = false; ready();) {} return $queued ? send() : enqueue();', 0];
        yield 'first condition replaces flag' => ['while ($queued = nextFlag()) { return $queued ? send() : enqueue(); }', 0];
        yield 'conditions run in order' => ['for (; $queued = false, ready();) {} return $queued ? send() : enqueue();', 0];
        yield 'do body always replaces flag' => ['do { $queued = false; } while (ready()); return $queued ? send() : enqueue();', 0];
        yield 'do condition sees replaced flag' => ['do { $queued = false; } while ($queued ? send() : enqueue());', 0];
        yield 'do break skips condition' => ['do { break; } while ($queued ? send() : enqueue());', 0];
        yield 'do continue reaches condition' => ['do { continue; } while ($queued ? send() : enqueue());', 1];
        yield 'conditional do break can preserve flag' => ['do { if (ready()) { break; } $queued = false; } while (ready()); return $queued ? send() : enqueue();', 1];
        yield 'goto can skip do assignment' => ['do { goto done; $queued = false; } while (ready()); done: return $queued ? send() : enqueue();', 1];
        yield 'optional body retains flag' => ['while (ready()) { $queued = false; } return $queued ? send() : enqueue();', 1];
        yield 'update sees body alias' => ['for (; ready(); $now ? send() : enqueue()) { $now = $queued; }', 1];
        yield 'break skips update' => ['for (; ready(); $queued ? send() : enqueue()) { break; }', 0];
        yield 'continue reaches update' => ['for (; ready(); $queued ? send() : enqueue()) { continue; }', 1];
        yield 'return skips update' => ['for (; ready(); $now = $queued) { return $now ? send() : enqueue(); }', 0];
        yield 'next iteration sees update' => ['for (; ready(); $now = $queued) { $now ? send() : enqueue(); }', 1];
        yield 'empty loop retains flag' => ['foreach (flags() as $queued) {} return $queued ? send() : enqueue();', 1];
        yield 'copied flag survives loop binding' => ['$now = $queued; foreach (flags() as $queued) { return $now ? send() : enqueue(); }', 1];
        yield 'caught exception replaces flag' => ['try { work(); } catch (Throwable $queued) { return $queued ? send() : enqueue(); }', 0];
        yield 'omitted slot before flag' => ['[, [$queued]] = flags(); return $queued ? send() : enqueue();', 0];
        yield 'choice after omitted slot' => ['[, $other] = flags(); return $queued ? send() : enqueue();', 1];
        yield 'destructured flag' => ['[$queued] = flags(); return $queued ? send() : enqueue();', 0];
        yield 'detached flag' => ['unset($queued); return $queued ? send() : enqueue();', 0];
        if (class_exists(ArgPlaceholder::class)) {
            yield 'partial applications choose callables' => ['return $queued ? enqueue(?) : send(?);', 0];
        }

        yield 'two operations' => ['if ($queued) { enqueue(); } else { send(); }', 1];
        yield 'repeated negation keeps a flag' => ['$later = !!$queued; return $later ? enqueue() : send();', 1];
        yield 'repeated negation converts text to data' => ['$known = !!$address; return $known ? enqueue() : send();', 0];
        yield 'negated flag' => ['if (! $queued) { return send(); } else { return enqueue(); }', 1];
        yield 'return expression' => ['return $queued ? enqueue() : send();', 1];
        yield 'alias' => ['$later = $queued; return $later ? enqueue() : send();', 1];
        yield 'literal flag name' => ['return ${"queued"} ? enqueue() : send();', 1];
        yield 'literal alias source' => ['$later = ${"queued"}; return $later ? enqueue() : send();', 1];
        yield 'literal alias target' => ['${"later"} = $queued; return $later ? enqueue() : send();', 1];
        yield 'computed flag name' => ['return ${$address} ? enqueue() : send();', 0];
        yield 'literal native output replaces flag' => ['parse_str($address, ${"queued"}); return $queued ? enqueue() : send();', 0];
        yield 'independent literal condition' => ['$later = $queued; if (${"address"}) { $later = 0; } else { $later = 1; } return $later ? enqueue() : send();', 0];
        yield 'identical literal writes' => ['$later = $queued; if ($queued) { ${"later"} = 0; } else { ${"later"} = 0; } return $later ? enqueue() : send();', 0];
        yield 'inverted alias' => ['$now = ! $queued; return $now ? send() : enqueue();', 1];
        yield 'inverted data' => ['$missing = ! $address; return $missing ? skip() : send();', 0];
        yield 'independent policy overwrites both paths' => ['$now = ! $queued; audit($now); if (isLocal($address)) { $now = true; } else { $now = false; } return $now ? send() : enqueue();', 0];
        yield 'direct input still selects overwritten flag' => ['$now = ! $queued; if ($queued) { $now = false; } else { $now = true; } return $now ? send() : enqueue();', 1];
        yield 'dependent alias among other conditions' => ['$now = ! $queued; if ($address && $now) { $now = true; } else { $now = false; } return $now ? send() : enqueue();', 1];
        yield 'only continuing path replaces inverted flag' => ['$now = ! $queued; if (isValid($address)) { $now = available(); } else { return; } return $now ? send() : enqueue();', 0];
        yield 'break preserves the selected alias' => ['switch ($address) { case "mail": $async = $queued; break; default: $async = false; break; } return $async ? enqueue() : send();', 1];
        yield 'loop exit preserves the selected alias' => ['$now = false; foreach (routes($address) as $route) { if ($route->active) { $now = ! $queued; break; } } return $now ? send() : enqueue();', 1];
        yield 'failure returns before the new policy' => ['$now = ! $queued; audit($now); try { $now = available(); } catch (Throwable) { return false; } return $now ? send() : enqueue();', 0];
        yield 'failure keeps the original policy' => ['$now = ! $queued; try { $now = available(); } catch (Throwable $e) { report($e); } return $now ? send() : enqueue();', 1];
        yield 'failure uses the original policy' => ['$now = ! $queued; try { $now = available(); } catch (Throwable) { return $now ? send() : enqueue(); }', 1];
        yield 'policy assigned before failure' => ['try { $now = ! $queued; validate(); } catch (Throwable) { return $now ? send() : enqueue(); }', 1];
        yield 'finally still runs on return' => ['try { return; } finally { $queued ? enqueue() : send(); }', 1];
        yield 'overwritten alias' => ['$now = ! $queued; $now = available(); return $now ? send() : enqueue();', 0];
        yield 'overwritten flag' => ['$queued = available(); return $queued ? enqueue() : send();', 0];
        yield 'data' => ['return $queued ? "later" : "now";', 0];
        yield 'distinct operations on optional receiver' => ['return $queued ? $service?->enqueue() : $service?->send();', 1];
        yield 'quoted method' => ['return $queued ? $service->{"enqueue"}() : $service->send();', 1];
        yield 'quoted optional method' => ['return $queued ? $service?->{"enqueue"}() : $service?->{"send"}();', 1];
        yield 'quoted static method' => ['return $queued ? Mail::{"enqueue"}() : Mail::send();', 1];
        yield 'quoted same method' => ['return $queued ? $service?->{"SEND"}() : $service->send();', 0];
        yield 'quoted same static method' => ['return $queued ? Mail::{"SEND"}() : Mail::send();', 0];
        yield 'quoted callable reference' => ['return $queued ? Mail::{"enqueue"}(...) : Mail::send(...);', 0];
        yield 'quoted computed method' => ['return $queued ? $service->{"send$address"}() : $service->enqueue();', 0];
        yield 'quoted magic target' => ['return $queued ? $service->{"send-now"}() : $service->enqueue();', 0];
        yield 'only receiver check differs' => ['return $queued ? $service?->send() : $service->send();', 0];
        yield 'optional call with dynamic target' => ['return $queued ? $service?->$first() : $service?->$second();', 0];
        yield 'same call' => ['return $queued ? send("later") : send("now");', 0];
        yield 'dynamic call' => ['return $queued ? $send(queueName()) : $send(address());', 0];
        yield 'truthy input' => ['return $address ? send() : skip();', 0];
        yield 'one guard' => ['if ($queued) { enqueue(); }', 0];
        yield 'multiple statements' => ['if ($queued) { validate(); enqueue(); } else { send(); }', 0];
        yield 'callable data' => ['return $queued ? enqueue(...) : send(...);', 0];
        yield 'only the failure differs' => ['throw $queued ? MissingSource::forDiff() : MissingSource::forFile();', 0];
        yield 'returning a result still counts' => ['return $queued ? MissingSource::forDiff() : MissingSource::forFile();', 1];
        yield 'validation' => ['return $queued ? enqueue() : throw new InvalidArgumentException();', 0];
        yield 'callback contract' => ['return function (bool $queued) { return $queued ? enqueue() : send(); };', 0];
        yield 'nested scope' => ['return function ($queued) { return $queued ? enqueue() : send(); };', 0];
    }

    public function testOnlyTheParameterizedTestReceivesScenarioData(): void
    {
        $source = <<<'PHP'
            <?php
            use PHPUnit\Framework\Attributes\DataProvider as Cases;
            class DeliveryTest {
                #[Cases('routes')]
                public function testDelivery(bool $queued) { $queued ? enqueue() : send(); }
                #[\PHPUnit\Framework\Attributes\TestWith([true])]
                #[\PHPUnit\Framework\Attributes\Test]
                public function delivery(bool $queued) { $queued ? enqueue() : send(); }
                #[\App\DataProvider('routes')]
                public function testCustom(bool $custom) { $custom ? enqueue() : send(); }
                private function deliver(bool $later) { $later ? enqueue() : send(); }
            }
            PHP;

        $findings = FiveRuleFixture::findings(new NoModeParameters, $source);
        self::assertCount(2, $findings);
        self::assertStringContainsString('$custom', $findings[0]->message);
        self::assertStringContainsString('$later', $findings[1]->message);
    }

    public function testExplicitOperationSelectionStillMattersInADataSet(): void
    {
        $source = <<<'PHP'
            <?php
            class JobTest {
                #[\PHPUnit\Framework\Attributes\DataProviderExternal(Jobs::class, 'cases')]
                public function testResult(string $operation, bool $queued) {
                    $queued ? enqueue() : send();
                    if ($operation === 'stop') { pollUntilDone(); } else { verifyCookie(); }
                }
            }
            PHP;

        $findings = FiveRuleFixture::findings(new NoModeParameters, $source);
        self::assertCount(1, $findings);
        self::assertStringContainsString('$operation', $findings[0]->message);
    }

    public function testAnInvertedScenarioStillSelectsExplicitLiteralOperations(): void
    {
        $findings = FiveRuleFixture::findings(new NoModeParameters, <<<'PHP'
            <?php
            class BalanceTest {
                #[\PHPUnit\Framework\Attributes\TestWith([true])]
                public function testBalance(bool $credit) {
                    $debit = ! $credit;
                    match ($debit) { true => debit(), false => credit() };
                }
            }
            PHP);

        self::assertCount(1, $findings);
        self::assertStringContainsString('$credit', $findings[0]->message);
    }

    public function testStandardRunnerKeepsValidationSeparateFromWorkingOperations(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-mode-validation-');
        self::assertIsString($path);
        file_put_contents($path, <<<'PHP'
<?php
function router(string $protocol): mixed
{
    return match ($protocol) {
        'pusher' => makeRouter(),
        default => throw new InvalidArgumentException("Unsupported protocol [{$protocol}]."),
    };
}
function execute(string $mode): mixed
{
    return match ($mode) {
        'new' => create(),
        'old' => update(),
        default => throw new InvalidArgumentException(),
    };
}
PHP);

        try {
            $result = (new Runner)->check([$path], RuleCatalog::standard());
            $findings = $result->violations->filter(static fn ($violation): bool => $violation->rule === 'no_mode_parameters')->values();
            self::assertCount(1, $findings);
            self::assertSame($path, $findings[0]->file);
            self::assertSame(11, $findings[0]->line);
            self::assertStringContainsString('$mode', $findings[0]->message);
        } finally {
            unlink($path);
        }
    }

    #[DataProvider('continuingBranchOrigins')]
    public function testOnlyContinuingBranchOriginsSelectOperations(string $body, int $expected): void
    {
        $root = sys_get_temp_dir().'/soda-mode-origins-'.bin2hex(random_bytes(6));
        mkdir($root);
        $target = $root.'/Target.php';
        $control = $root.'/Control.php';
        file_put_contents($target, '<?php function target($mode, $normalize = null) { '.$body.' }');
        file_put_contents($control, '<?php function genuine($mode) { return match ($mode) { 0 => create(), 1 => update() }; }');

        try {
            foreach ([[new NoModeParameters], RuleCatalog::standard()] as $checks) {
                foreach ([[$target, $control], [$control, $target]] as $paths) {
                    $result = (new Runner)->check($paths, $checks);
                    self::assertSame([], $result->violations->filter(static fn ($row): bool => $row->rule === 'parse_error')->all());
                    $findings = $result->violations->filter(static fn ($row): bool => $row->rule === 'no_mode_parameters')->values();
                    $genuine = $findings->filter(static fn ($row): bool => $row->file === $control)->values();
                    self::assertCount(1, $genuine);
                    self::assertSame(1, $genuine[0]->line);
                    self::assertSame(1, $genuine[0]->value);
                    self::assertSame(0, $genuine[0]->threshold);
                    self::assertSame('Parameter $mode selects distinct operations at lines 1. Check for callers that hard-code a choice. If each caller would need the same switch on input data, keep it here.', $genuine[0]->message);
                    $targets = $findings->filter(static fn ($row): bool => $row->file === $target)->values();
                    self::assertCount($expected, $targets);
                    self::assertCount($expected + 1, $findings);
                    if ($expected !== 0) {
                        self::assertSame(1, $targets[0]->line);
                        self::assertSame(1, $targets[0]->value);
                        self::assertSame(0, $targets[0]->threshold);
                        self::assertStringContainsString('Parameter $mode selects distinct operations', $targets[0]->message);
                    }
                }
            }
        } finally {
            unlink($target);
            unlink($control);
            rmdir($root);
        }
    }

    public static function continuingBranchOrigins(): iterable
    {
        $dispatch = 'return match ($mode) { 0 => create(), 1 => update() };';
        $aliasDispatch = 'return match ($selected) { 0 => create(), 1 => update() };';

        yield 'both branches overwrite input' => ['if (choose()) { $mode = 0; } else { $mode = 0; } '.$dispatch, 0];
        yield 'variable condition with uniform overwrite removes input' => ['if ($normalize) { $mode = 0; } else { $mode = 0; } '.$dispatch, 0];
        yield 'input condition with uniform overwrite removes input' => ['if ($mode) { $mode = 0; } else { $mode = 0; } '.$dispatch, 0];
        yield 'missing else preserves input' => ['if (choose()) { $mode = 0; } '.$dispatch, 1];
        yield 'exhaustive elseif overwrites input' => ['if (first()) { $mode = 0; } elseif (second()) { $mode = 1; } else { $mode = 2; } '.$dispatch, 0];
        yield 'elseif without else preserves input' => ['if (first()) { $mode = 0; } elseif (second()) { $mode = 1; } '.$dispatch, 1];
        yield 'returned branch has no continuation' => ['if (choose()) { return null; } else { $mode = 0; } '.$dispatch, 0];
        yield 'terminal match has no continuation' => ['if (choose()) { match (code()) { default => throw new Failure }; } else { $mode = 0; } '.$dispatch, 0];
        yield 'throwing branch has no continuation' => ['if (choose()) { throw new RuntimeException; } else { $mode = 0; } '.$dispatch, 0];
        yield 'named exit branch has no continuation' => ['if (choose()) { exit(status: 1); } else { $mode = 0; } '.$dispatch, 0];
        yield 'exiting branch has no continuation' => ['if (choose()) { exit; } else { $mode = 0; } '.$dispatch, 0];
        yield 'terminal expression still dispatches input' => ['if (choose()) { '.$dispatch.' } else { $mode = 0; } '.$dispatch, 1];
        yield 'input selects operations before overwrites' => ['if ($mode === 0) { $mode = 0; create(); } else { $mode = 0; update(); }', 1];
        yield 'input condition still selects branch assigned operation' => ['if ($mode === \'a\') { $mode = 0; } else { $mode = 1; } '.$dispatch, 1];
        yield 'computed input condition still selects branch assigned operation' => ['$selected = $mode === \'a\'; if ($selected) { $mode = 0; } else { $mode = 1; } '.$dispatch, 1];
        yield 'callback result can still depend on input' => ['if (accepts(fn () => $mode)) { $mode = 0; } else { $mode = 1; } '.$dispatch, 1];
        yield 'saved alias survives input overwrites' => ['$selected = $mode; if (choose()) { $mode = 0; } else { $mode = 1; } '.$aliasDispatch, 1];
        yield 'all branches overwrite saved alias' => ['$selected = $mode; if (choose()) { $selected = 0; } else { $selected = 1; } '.$aliasDispatch, 0];
        yield 'one continuing alias still preserves input' => ['if (choose()) { $selected = $mode; } else { $selected = 0; } '.$aliasDispatch, 1];
        yield 'nested local write cannot overwrite outer input' => ['$callback = function () { $mode = 0; }; '.$dispatch, 1];
    }

    public static function cases(): iterable
    {
        yield 'same boolean in different case' => ['return match ($mode) { TRUE => create(), true => update() };', 0];
        yield 'case-sensitive constants' => ['return match ($mode) { MODE => create(), Mode => update() };', 1];
        yield 'switch' => ['switch ($mode) { case "new": create(); break; case "old": update(); break; }', 1];
        yield 'match' => ['return match ($mode) { 0 => create(), 1 => update() };', 1];
        yield 'quoted match operations' => ['return match ($mode) { 0 => $store->{"создать"}(), 1 => $store->{"обновить"}() };', 1];
        yield 'quoted exception argument' => ['return match ($mode) { 0 => create(), default => throw new RuntimeException($store->{"rollback"}()) };', 1];
        yield 'same class constant' => ['return match ($mode) { Mode::Create => create(), mode::Create => update() };', 0];
        yield 'distinct constant names' => ['return match ($mode) { Mode::Create => create(), Mode::CREATE => update() };', 1];
        yield 'distinct class strings' => ['return match ($mode) { Mode::class => create(), mode::class => update() };', 1];
        yield 'enum' => ['return match ($mode) { Mode::Create => create(), Mode::Update => update() };', 1];
        yield 'if chain' => ['if ($mode === "new") { create(); } elseif ($mode === "old") { update(); }', 1];
        yield 'literal name in reversed inequality' => ['return "new" !== ${"mode"} ? update() : create();', 1];
        yield 'same literal name across branches' => ['if (${"mode"} === 0) { create(); } elseif (${"mode"} === 1) { update(); }', 1];
        yield 'direct and literal names agree' => ['if ($mode === 0) { create(); } elseif (1 === ${"mode"}) { update(); }', 1];
        yield 'different literal names' => ['if (${"Mode"} === 0) { create(); } elseif (${"mode"} === 1) { update(); }', 0];
        yield 'computed variable name' => ['return ${$mode} === 0 ? create() : update();', 0];
        yield 'optional tag name' => ['return null !== $mode ? $definition->getTag($mode) : $definition->getTags();', 0];
        yield 'optional file name' => ['return $mode === NULL ? $this->getBasename() : $this->getName($mode);', 0];
        yield 'optional transport' => ['if (null === $mode) { allTransports(); } else { transport($mode); }', 0];
        yield 'optional limit' => ['if ($mode !== null) { limit($mode); } else { runUntilIdle(); }', 0];
        yield 'optional input selects a workflow' => ['if (null !== $mode) { bindInput($mode); validateInput(); } else { defaults(); }', 1];
        yield 'a separator inside a receiver is data' => ['return $mode === null ? service("|")->defaults() : load($mode);', 0];
        yield 'optional match' => ['return match ($mode) { null => defaults(), default => load($mode) };', 0];
        yield 'optional switch' => ['switch ($mode) { case null: defaults(); break; default: load($mode); }', 0];
        yield 'optional with two explicit modes' => ['return match ($mode) { null => defaults(), "new" => create(), "old" => update() };', 1];
        yield 'string null is a mode' => ['return $mode === "null" ? create() : update();', 1];
        yield 'ternary equality' => ['return $mode === "new" ? create() : update();', 1];
        yield 'reversed loose comparison' => ['return 0 == $mode ? create() : update();', 1];
        yield 'strict inequality' => ['if ($mode !== Mode::Create) { update(); } else { create(); }', 1];
        yield 'reversed inequality' => ['if (0 != $mode) { update(); } else { create(); }', 1];
        yield 'negated ternary comparison' => ['return $mode !== "new" ? update() : create();', 1];
        yield 'ternary alias' => ['$action = $mode; return $action == "new" ? create() : update();', 1];
        yield 'ternary dispatch after overwrite' => ['$mode = currentMode(); return $mode === "new" ? create() : update();', 0];
        yield 'ternary chooses data' => ['return $mode === 0 ? save("draft") : save("final");', 0];
        yield 'ternary chooses references' => ['return $mode !== 0 ? create(...) : update(...);', 0];
        yield 'comparison to another variable' => ['return $mode === $other ? create() : update();', 0];
        yield 'inequality guard' => ['if ($mode !== 0) { update(); }', 0];
        yield 'ternary failure' => ['return $mode === 0 ? create() : throw new InvalidArgumentException();', 0];
        yield 'elvis comparison' => ['return ($mode === 0) ?: create();', 0];
        yield 'inequality in chain' => ['if ($mode !== 0) { create(); } elseif ($mode === 1) { update(); }', 0];
        yield 'reversed equality' => ['if ("new" === $mode) { create(); } else { update(); }', 1];
        yield 'default switch' => ['switch ($mode) { case 0: create(); break; default: update(); }', 1];
        yield 'default match' => ['return match ($mode) { 0 => create(), default => update() };', 1];
        yield 'literal match subject' => ['return match (${"mode"}) { 0 => create(), 1 => update() };', 1];
        yield 'direct aliases' => ['$first = $mode; $second = $first; return match ($second) { 0 => create(), 1 => update() };', 1];
        yield 'branch alias' => ['if (ready()) { $selected = $mode; } else { $selected = "new"; } return match ($selected) { 0 => create(), 1 => update() };', 1];
        yield 'overwritten alias' => ['$selected = $mode; $selected = 0; return match ($selected) { 0 => create(), 1 => update() };', 0];
        yield 'shared preparation' => ['switch ($mode) { case 0: prepare(); create(); break; case 1: prepare(); update(); break; }', 1];
        yield 'different receivers' => ['return match ($mode) { 0 => $sales->save(), 1 => $billing->save() };', 1];
        yield 'scalar data' => ['return match ($mode) { "en" => "Hello", "fr" => "Bonjour" };', 0];
        yield 'same operation different data' => ['return match ($mode) { "en" => format("Hello"), "fr" => format("Bonjour") };', 0];
        yield 'callable selection' => ['return match ($mode) { 0 => create(...), 1 => update(...) };', 0];
        yield 'unknown target' => ['return match ($mode) { 0 => $send(queueName()), 1 => $send(address()) };', 0];
        yield 'validation only' => ['if ($mode === "unknown") { throw new InvalidArgumentException(); } create();', 0];
        yield 'match validation failure' => ['return match ($mode) { "valid" => create(), default => throw new InvalidArgumentException() };', 0];
        yield 'if validation failure' => ['if ($mode === "valid") { create(); } else { throw new InvalidArgumentException(); }', 0];
        yield 'switch validation failure' => ['switch ($mode) { case "valid": create(); break; default: throw new InvalidArgumentException(); }', 0];
        yield 'unknown exception construction' => ['return match ($mode) { "valid" => create(), default => throw new UnknownFailure() };', 0];
        yield 'two operations and validation' => ['return match ($mode) { "new" => create(), "old" => update(), default => throw new InvalidArgumentException() };', 1];
        yield 'operation before failure' => ['if ($mode === "new") { create(); } else { update(); throw new InvalidArgumentException(); }', 1];
        yield 'decreasing recursion budget' => ['--$mode; if ($mode == 1) { leaf(); } else { execute($mode); }', 0];
        yield 'counter passed to a call' => ['logStep(++$mode); if ($mode === 1) { leaf(); } else { branch(); }', 0];
        yield 'counter passed to a method' => ['$log->step(++$mode); if ($mode === 1) { leaf(); } else { branch(); }', 0];
        yield 'a null receiver skips arguments' => ['$log?->step(++$mode); if ($mode === 1) { leaf(); } else { branch(); }', 1];
        yield 'short circuit preserves a possible original' => ['ready() && logStep(++$mode); if ($mode === 1) { leaf(); } else { branch(); }', 1];
        yield 'incremented alias' => ['$level = $mode; $level++; if ($level === 2) { leaf(); } else { branch(); }', 0];
        yield 'computed offset' => ['$mode -= 1; if ($mode === 0) { leaf(); } else { branch(); }', 0];
        yield 'copy retains input' => ['$original = $mode; $mode--; if ($original === 0) { leaf(); } else { branch(); }', 1];
        yield 'conditional decrement' => ['if (isReady()) { --$mode; } if ($mode === 1) { leaf(); } else { branch(); }', 1];
        yield 'fallback assignment can preserve the input' => ['$mode ??= "new"; if ($mode === "new") { create(); } else { update(); }', 1];
        yield 'compound expression selects an operation' => ['$mode += match ($mode) { 0 => read(), default => write() };', 1];
        yield 'a method in an exception argument still does work' => ['return match ($mode) { 0 => create(), default => throw new RuntimeException($store->rollback()) };', 1];
        yield 'negation converts a string to data' => ['$empty = ! $mode; return match ($empty) { true => create(), false => update() };', 0];
        yield 'formatted validation message' => ['if ($mode === "html") { render(); } else { throw new InvalidArgumentException(\sprintf("Bad format %s", $mode)); }', 0];
        yield 'operation inside formatting' => ['return match ($mode) { "new" => create(), default => throw new InvalidArgumentException(\sprintf("%s", update())) };', 1];
        yield 'formatting outside validation' => ['return match ($mode) { "text" => \sprintf("%s", $mode), default => generate() };', 1];
        yield 'custom formatter can perform work' => ['return match ($mode) { "text" => render(), default => throw new RuntimeException(\App\sprintf("%s", $mode)) };', 1];
        yield 'failure constructor argument effect' => ['return match ($mode) { "new" => create(), default => throw new InvalidArgumentException(update()) };', 1];
        yield 'choice of failure' => ['throw match ($mode) { 0 => missing(), default => unsupported() };', 0];
        yield 'choice inside failure context' => ['throw failure(match ($mode) { 0 => read(), 1 => write() });', 1];
        yield 'failure factory invocation' => ['return match ($mode) { "new" => create(), default => throw failure() };', 1];
        yield 'returned construction is an operation' => ['return match ($mode) { "new" => create(), default => new UnknownFailure() };', 1];
        yield 'operation multiplicity is preserved' => ['if ($mode === "single") { charge(); } else { charge(); charge(); }', 1];
        yield 'unrelated local selector' => ['$local = random_int(0, 1); return match ($local) { 0 => create(), 1 => update() };', 0];
        yield 'nested scope isolated' => ['$closure = function () { return match ($mode) { 0 => create(), 1 => update() }; };', 0];
    }
}
