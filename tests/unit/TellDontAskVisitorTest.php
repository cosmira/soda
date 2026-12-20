<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Analysis\Structure\TellDontAskVisitor;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Structure\NoAskThenTellPatterns;
use Cosmira\Soda\Tests\ParsesPhpSnippets;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class TellDontAskVisitorTest extends TestCase
{
    use ParsesPhpSnippets;

    private function parseAndCollect(string $code): array
    {
        $visitor = new TellDontAskVisitor();
        $this->traversePhpFile($code, $visitor);

        return $visitor->violations();
    }

    #[TestWith(['$user->isActive() || $user->activate();', ['isActive']])]
    #[TestWith(['namespace App; $ready = $user->isReady(); function f($user, $ready) { if ($ready) { $user->save(); } } if ($ready) { $user->save(); }', ['isReady']])]
    #[TestWith(['if ($user->isReady()) { $user = $other; $user->save(); }', []])]
    #[TestWith(['$ready = $user->isReady(); $user = $other; if ($ready) { $user->save(); }', []])]
    #[TestWith(['if ($user->isReady()) { $GLOBALS["user"] = $other; $user->save(); }', []])]
    #[TestWith(['if ($user->isReady()) { $GLOBALS[$key] = $other; $user->save(); }', []])]
    #[TestWith(['if ($user->isReady()) { $GLOBALS["logger"] = $other; $user->save(); }', ['isReady']])]
    #[TestWith(['if ($THIS->isReady()) { $THIS->save(); }', ['isReady']])]
    public function testFileScopeReceiverBindings(string $body, array $expected): void
    {
        $hits = $this->parseAndCollect('<?php '.$body);
        self::assertSame($expected, array_column($hits, 'question'));
        self::assertSame(array_fill(0, count($expected), null), array_column($hits, 'method'));
    }

    public function testNestedFunctionRestoresTheMethodAndItsAliases(): void
    {
        $hits = $this->parseAndCollect('<?php
            class Owner {
                public function run($service) {
                    $ready = $service->isReady();
                    function nested($service, $ready) {
                        if ($ready) { $service->notify(); }
                        if ($service->isPending()) { $service->reset(); }
                    }
                    if ($ready) { $service->notify(); }
                    if ($service->isActive()) { $service->start(); }
                }
            }');
        self::assertSame(['isPending', 'isReady', 'isActive'], array_column($hits, 'question'));
        self::assertSame(['nested', 'Owner::run', 'Owner::run'], array_column($hits, 'method'));
        self::assertSame([null, 'Owner', 'Owner'], array_column($hits, 'class'));
    }

    #[TestWith(['function ($service, $ready)', '', 0])]
    #[TestWith(['function ($service) use ($ready)', '', 0])]
    #[TestWith(['function ($ready) use ($service)', '', 0])]
    #[TestWith(['function () use (&$ready, $service)', '', 0])]
    #[TestWith(['function () use ($ready, &$service)', '', 0])]
    #[TestWith(['function () use ($ready, $service)', '$ready = false;', 0])]
    #[TestWith(['function () use ($ready, $service)', '', 1])]
    #[TestWith(['function ($service) use ($ready)', '', 0, '$service = null;'])]
    public function testOnlyCapturedQuestionsAndReceiversCrossClosures(string $closure, string $before, int $count, string $after = ''): void
    {
        $hits = $this->parseAndCollect('<?php function run($service) {
            $ready = $service->isReady();
            $callback = '.$closure.' { '.$before.' if ($ready) { $service->notify(); } '.$after.' };
        }');
        self::assertCount($count, $hits);
    }

    #[TestWith(['?\\ReflectionProperty'])]
    #[TestWith(['\\ReflectionProperty|null'])]
    #[TestWith(['null|\\ReflectionProperty'])]
    public function testNullableNativeReceiversRetainTheirTypeUntilReplaced(string $type): void
    {
        $hits = $this->parseAndCollect('<?php
            function run('.$type.' $native, '.$type.' $replaced, Field|\ReflectionProperty $mixed) {
                if ($native?->getAttributes()) { $native->setValue(null, 1); }
                $replaced = new Field();
                if ($replaced->getAttributes()) { $replaced->setValue(null, 1); }
                if ($mixed->getAttributes()) { $mixed->setValue(null, 1); }
            }');
        self::assertSame(['$replaced', '$mixed'], array_column($hits, 'receiver'));
    }

    #[TestWith(['(new \ReflectionClass($field))->{"getProperties"}()', 0])]
    #[TestWith(['(new \ReflectionObject($field))->{"GETPROPERTIES"}()', 0])]
    #[TestWith(['(new Schema($field))->{"getProperties"}()', 1])]
    #[TestWith(['(new \ReflectionClass($field))->$method()', 1])]
    public function testOnlyKnownReflectionListsExemptPropertyReceivers(string $source, int $count): void
    {
        $hits = $this->parseAndCollect('<?php
            function run($field, $method) {
                foreach ('.$source.' as $property) {
                    if ($property->getAttributes()) { $property->setValue(null, 1); }
                }
            }');
        self::assertCount($count, $hits);
    }

    #[TestWith([''])]
    #[TestWith(['/* prepare metadata */;'])]
    public function testInternalReceiversDoNotOwnApplicationPolicy(string $separator): void
    {
        $hits = $this->parseAndCollect('<?php
            function run(\ReflectionProperty $native, Field $field) {
                $callback = function (\ReflectionProperty $native) {
                    if ($native->getAttributes()) { $native->setValue(null, 1); }
                };
                $properties = (new \ReflectionClass($field))->getProperties();
                '.$separator.'
                foreach ($properties as $property) {
                    if ($property->getAttributes()) { $property->setValue(null, 1); }
                }
                if ($native->getAttributes()) { $native->setValue(null, 1); }
                if ($field->getAttributes()) { $field->setValue(null, 1); }
            }');
        self::assertSame(['$field'], array_column($hits, 'receiver'));
    }

    public function testCollectsAskThenTellPattern(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class Order {
    public function finalize(): void {
        if ($this->customer->isActive()) {
            $this->customer->notify();
        }
    }
}
PHP;

        $result = $this->parseAndCollect($code);

        $this->assertCount(1, $result);
        $this->assertSame(5, $result[0]['line']);
        $this->assertSame('$this->customer', $result[0]['receiver']);
        $this->assertSame('isActive', $result[0]['question']);
        $this->assertSame('notify', $result[0]['command']);
        $this->assertSame('App\Order::finalize', $result[0]['method']);
    }

    public function testIgnoresWhenCommandTargetsDifferentReceiver(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class Order {
    public function finalize(Customer $customer, Logger $logger): void {
        if ($customer->isActive()) {
            $logger->info('active');
        }
    }
}
PHP;

        $this->assertSame([], $this->parseAndCollect($code));
    }

    // ---------------- Новые тесты ----------------

    public function testMultipleConditions(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class Order {
    public function finalize(): void {
        if ($this->customer->isActive() && $this->customer->hasEmail()) {
            $this->customer->sendEmail();
        }
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertCount(1, $result);
        $this->assertSame('isActive', $result[0]['question']);
        $this->assertSame('sendEmail', $result[0]['command']);
    }

    public function testElseCondition(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class Payment {
    public function process(): void {
        if ($this->account->isVerified()) {
            $this->account->debit(100);
        } else {
            $this->account->notifyUnverified();
        }
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertCount(2, $result);
        $this->assertSame('isVerified', $result[0]['question']);
        $this->assertSame('debit', $result[0]['command']);
        $this->assertSame('notifyUnverified', $result[1]['command']);
    }

    public function testIgnoresWhenQuestionAndCommandTargetDifferentObjectsViaChain(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class Cart {
    public function checkout(): void {
        if ($this->user->profile()->isAdult()) {
            $this->user->allowPurchase();
        }
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertSame([], $result);
    }

    public function testLocalVariableQuestion(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class Invoice {
    public function send(): void {
        $active = $customer->isActive();
        if ($active) {
            $customer->sendInvoice();
        }
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertCount(1, $result);
        $this->assertSame('isActive', $result[0]['question']);
        $this->assertSame('sendInvoice', $result[0]['command']);
        $this->assertSame('$customer', $result[0]['receiver']);
    }

    public function testIgnoresPlainAssignmentsWithoutCrashing(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class Example {
    public function render(object $user, string $line): void {
        $line = trim($line);
        if ($user->isActive()) {
            $user->notify();
        }
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertCount(1, $result);
        $this->assertSame('isActive', $result[0]['question']);
        $this->assertSame('notify', $result[0]['command']);
    }

    public function testCommandsKeepSourceOrderAcrossNestedBranches(): void
    {
        $hits = $this->parseAndCollect('<?php
            function run($user, $flag) {
                if ($user->isReady()) {
                    $user->start();
                    if ($flag) { $user->save(); }
                    elseif (!$flag) { $user->skip(); }
                    else { $user->reset(); }
                    $user->save();
                }
            }');
        self::assertSame(['start', 'save', 'skip', 'reset', 'save'], array_column($hits, 'command'));
    }

    public function testNestedConditions(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class Subscription {
    public function renew(): void {
        if ($user->isActive()) {
            if ($user->hasValidPaymentMethod()) {
                $user->charge();
            }
        }
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertCount(2, $result);
        $this->assertSame('isActive', $result[0]['question']);
        $this->assertSame('charge', $result[1]['command']);
    }

    public function testMultipleCommandsAfterQuestion(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class Order {
    public function finalize(): void {
        if ($customer->isActive()) {
            $customer->notify();
            $customer->logActivity();
        }
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertCount(2, $result);
        $this->assertSame('notify', $result[0]['command']);
        $this->assertSame('logActivity', $result[1]['command']);
    }

    public function testLoopWithQuestion(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class Group {
    public function notifyAll(): void {
        foreach ($members as $member) {
            if ($member->isSubscribed()) {
                $member->sendNotification();
            }
        }
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertCount(1, $result);
        $this->assertSame('isSubscribed', $result[0]['question']);
        $this->assertSame('sendNotification', $result[0]['command']);
    }

    public function testControllerArgumentQuestion(): void
    {
        $code = <<<'PHP'
<?php
namespace App\Http\Controllers;
class UserController {
    public function updateProfile(User $user): void {
        if ($user->isActive()) {
            $user->sendProfileUpdateEmail();
        }
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertCount(1, $result);
        $this->assertSame('$user', $result[0]['receiver']);
        $this->assertSame('isActive', $result[0]['question']);
        $this->assertSame('sendProfileUpdateEmail', $result[0]['command']);
    }

    public function testMultipleObjectsQuestion(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class Order {
    public function finalize(): void {
        if ($customer->isActive()) {
            $customer->notify();
        }
        if ($supplier->isAvailable()) {
            $supplier->ship();
        }
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertCount(2, $result);
        $this->assertSame('isActive', $result[0]['question']);
        $this->assertSame('notify', $result[0]['command']);
        $this->assertSame('isAvailable', $result[1]['question']);
        $this->assertSame('ship', $result[1]['command']);
    }

    public function testMethodWithReturnQuestion(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class Report {
    public function generate(): string {
        if ($user->isAdmin()) {
            $user->notifyAdmin();
        }
        return 'done';
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertCount(1, $result);
        $this->assertSame('isAdmin', $result[0]['question']);
        $this->assertSame('notifyAdmin', $result[0]['command']);
    }

    public function testChainedMethodCalls(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class Order {
    public function finalize(): void {
        if ($order->getCustomer()->isActive()) {
            $order->getCustomer()->notify();
        }
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertCount(1, $result);
        $this->assertSame('$order->getCustomer()', $result[0]['receiver']);
        $this->assertSame('isActive', $result[0]['question']);
        $this->assertSame('notify', $result[0]['command']);
    }

    public function testLoopWithPropertyAccess(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class OrdersProcessor {
    public function process(): void {
        foreach ($orders as $order) {
            if ($order->customer->isActive()) {
                $order->customer->notify();
            }
        }
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertCount(1, $result);
        $this->assertSame('$order->customer', $result[0]['receiver']);
        $this->assertSame('isActive', $result[0]['question']);
        $this->assertSame('notify', $result[0]['command']);
    }

    #[TestWith(['Alias::', '\Vendor\Service::', 1])]
    #[TestWith(['Alias::$current->', '\Vendor\Service::$current->', 1])]
    #[TestWith(['Alias::current()->', '\Vendor\Service::current()->', 1])]
    #[TestWith(['$services[Alias::class]->', '$services[\Vendor\Service::class]->', 1])]
    #[TestWith(['Alias::', '\Alias::', 0])]
    public function testReceiverImports(string $query, string $command, int $expected): void
    {
        $code = 'namespace App; use Vendor\Service as Alias; if ('.$query.'isReady()) { '.$command.'notify(); }';
        foreach ([true, false] as $replace) {
            $resolver = new NameResolver(null, ['replaceNodes' => $replace]);
            $nodes = (new NodeTraverser($resolver, new ParentConnectingVisitor))->traverse($this->parseSnippet($code));
            $visitor = new TellDontAskVisitor;
            (new NodeTraverser($visitor))->traverse($nodes);

            self::assertCount($expected, $visitor->violations());
        }
    }

    public function testStaticMethodCalls(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class CustomerHelper {
    public function notifyCustomer(): void {
        if (Customer::isActive($customerId)) {
            Customer::notify($customerId);
        }
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertCount(1, $result);
        $this->assertSame('Customer', $result[0]['receiver']);
        $this->assertSame('isActive', $result[0]['question']);
        $this->assertSame('notify', $result[0]['command']);
    }

    #[TestWith(['!$ready', 1])]
    #[TestWith(['$flag xor $ready', 1])]
    #[TestWith(['$$ready', 0])]
    #[TestWith(['$flag + $ready', 0])]
    public function testQuestionAliasesInConditions(string $condition, int $count): void
    {
        $hits = $this->parseAndCollect('<?php function run($service, $flag) {
            $ready = $service->isReady();
            if ('.$condition.') { $service->notify(); }
        }');
        self::assertCount($count, $hits);
    }

    public function testLogicalExpressionInIf(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class UserManager {
    public function notify(): void {
        if ($user->isActive() || $user->isAdmin()) {
            $user->notify();
        }
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertCount(1, $result);
        $this->assertSame('$user', $result[0]['receiver']);
        $this->assertSame('isActive', $result[0]['question']);
        $this->assertSame('notify', $result[0]['command']);
    }

    public function testTernaryOperator(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class UserManager {
    public function notify(): void {
        $user->isActive() ? $user->notify() : null;
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertCount(1, $result);
        $this->assertSame('$user', $result[0]['receiver']);
        $this->assertSame('isActive', $result[0]['question']);
        $this->assertSame('notify', $result[0]['command']);
    }

    public function testClosureFunctionCall(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class UserManager {
    public function notifyAll(array $users): void {
        array_map(fn($u) => $u->isActive() ? $u->notify() : null, $users);
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertSame([], $result);
    }

    public function testObjectMayManageItsOwnState(): void
    {
        foreach ([
            'if ($this->isStale()) { $this->destroy(); }',
            'if (self::isStale()) { self::destroy(); }',
            'if (static::isStale()) { static::destroy(); }',
        ] as $body) {
            self::assertSame([], $this->parseAndCollect('<?php class File { function log() { '.$body.' } }'));
        }
    }

    #[TestWith(['parent'])]
    #[TestWith(['PARENT'])]
    #[TestWith(['SeLf'])]
    #[TestWith(['STATIC'])]
    public function testRelativeClassCallsCanManageTheCurrentInstance(string $receiver): void
    {
        $hits = $this->parseAndCollect('<?php
            class BaseFile {
                protected function isStale(): bool { return true; }
                protected function destroy(): void {}
            }
            class File extends BaseFile {
                public function log(): void {
                    if ('.$receiver.'::isStale()) { '.$receiver.'::destroy(); }
                }
            }');

        self::assertSame([], $hits);
    }

    #[TestWith(['$user->isActive() || $user->activate();'])]
    #[TestWith(['$user->isActive() or $user->activate();'])]
    #[TestWith(['if ($user->isActive()) { $flag || $user->activate(); }'])]
    #[TestWith(['if ($flag) {} elseif ($user->isActive()) { $user->activate(); }'])]
    #[TestWith(['while ($user->isActive()) { $user->activate(); }'])]
    #[TestWith(['for (; $flag, $user->isActive(); ) { $user->activate(); }'])]
    #[TestWith(['$user->isActive() ?: $user->activate();'])]
    #[TestWith(['if ($flag) {} elseif ($user->isActive()) {} else { $user->activate(); }'])]
    #[TestWith(['if ($user->isActive()) { $GLOBALS["user"] = $other; $user->activate(); }'])]
    public function testConditionalCommandUsesTheGuardingQuery(string $body): void
    {
        $hits = $this->parseAndCollect('<?php function run($user, $flag) { '.$body.' }');
        self::assertSame(['isActive'], array_column($hits, 'question'));
        self::assertSame(['activate'], array_column($hits, 'command'));
    }

    #[TestWith(['return $user->isActive() || $user->activate();'])]
    #[TestWith(['$user->isActive() xor $user->activate();'])]
    #[TestWith(['for (; $user->isActive(), $flag; ) { $user->activate(); }'])]
    #[TestWith(['do { $user->activate(); } while ($user->isActive());'])]
    #[TestWith(['if ($user->isActive()) { $user->ISACTIVE(); }'])]
    #[TestWith(['if ($user->isActive()) { $user->hasName() ?: fallback(); }'])]
    #[TestWith(['for (;;) { $user->activate(); break; }'])]
    #[TestWith(['if ($flag) { $user->activate(); } elseif ($user->isActive()) {}'])]
    public function testNoDistinctConditionalCommand(string $body): void
    {
        self::assertSame([], $this->parseAndCollect('<?php function run($user, $flag) { '.$body.' }'));
    }

    public function testConsumedConditionalValuesDoNotProveCommands(): void
    {
        foreach ([
            'return $user->hasName() ? $user->name() : null;',
            '$value = $user->hasName() ? $user->name() : null;',
            'consume($user->hasName() ? $user->name() : null);',
            '$value = ["name" => $user->hasName() ? $user->name() : null];',
        ] as $body) {
            self::assertSame([], $this->parseAndCollect('<?php function read($user) { '.$body.' }'));
        }
    }

    public function testVariableAssignmentThenCommand(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class UserManager {
    public function notify(User $user): void {
        $active = $user->isActive();
        $active && $user->notify();
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertCount(1, $result);
        $this->assertSame('$user', $result[0]['receiver']);
        $this->assertSame('isActive', $result[0]['question']);
        $this->assertSame('notify', $result[0]['command']);
    }

    public function testGuardedDataForwardingDoesNotProveStateDecision(): void
    {
        foreach ([
            '$settings = $engine->configure($input); if ($settings) { $engine->update($settings); }',
            '$settings = $engine->configure($input); $settings && $engine->update(settings: $settings);',
            '$settings = $engine->configure($input); if ($settings) { $engine->update($settings); } if ($engine->isReady()) { $other->update(); }',
        ] as $body) {
            self::assertSame([], $this->parseAndCollect('<?php function sync($engine, $other, $input) { '.$body.' }'));
        }
    }

    public function testForwardingExclusionAppliesOnlyToTheMatchingCommand(): void
    {
        $result = $this->parseAndCollect('<?php function sync($engine, $input) {
            $settings = $engine->configure($input);
            if ($settings) { $engine->update($settings); $engine->reset(); }
        }');
        self::assertCount(1, $result);
        self::assertSame('reset', $result[0]['command']);
    }

    public function testReadingPartOfAResultDoesNotForwardTheResult(): void
    {
        $result = $this->parseAndCollect('<?php function sync($engine) {
            $state = $engine->state();
            if ($state) { $engine->update($state["enabled"]); }
        }');
        self::assertCount(1, $result);
    }

    public function testCreatingAFirstClassCallableDoesNotExecuteACommand(): void
    {
        self::assertSame([], $this->parseAndCollect('<?php function sync($engine) {
            if ($engine->isReady()) { $engine->update(...); }
        }'));
    }

    public function testCreatingAFirstClassCallableDoesNotAskAQuestion(): void
    {
        $source = '<?php ';
        foreach ([
            'if ($service->isReady(...)) { $service->notify(); }',
            '$ready = $service->isReady(...); if ($ready) { $service->notify(); }',
            '$ready = $service->isReady(...); $alias = $ready; if ($alias) { $service->notify(); }',
        ] as $index => $body) {
            $function = 'function target'.$index.'($service) { '.$body.' }';
            self::assertSame([], $this->parseAndCollect('<?php '.$function));
            $source .= $function;
        }
        $source .= 'function genuine($service) { if ($service->isReady()) { $service->notify(); } }';
        $path = tempnam(sys_get_temp_dir(), 'soda-callable-question-');
        self::assertIsString($path);
        file_put_contents($path, $source);

        try {
            foreach ([[new NoAskThenTellPatterns], RuleCatalog::standard()] as $checks) {
                $result = (new Runner)->check([$path], $checks);
                self::assertSame([], $result->violations->filter(static fn ($row): bool => $row->rule === 'parse_error')->all());
                $findings = $result->violations->filter(static fn ($row): bool => $row->rule === 'max_ask_then_tell_patterns')->values();
                self::assertCount(1, $findings);
                self::assertSame('genuine', $findings[0]->method);
            }
        } finally {
            unlink($path);
        }
    }

    public function testEscapedIndexedRootDoesNotCompareUnknownReceiverKeys(): void
    {
        $source = <<<'PHP'
<?php
function target(array &$services) {
    if ($services['first']->isReady()) { $services['first']->notify(); }
}
function genuine(array $services) {
    if ($services['first']->isReady()) { $services['first']->notify(); }
}
PHP;
        $path = tempnam(sys_get_temp_dir(), 'soda-escaped-receiver-');
        self::assertIsString($path);
        file_put_contents($path, $source);

        try {
            foreach ([[new NoAskThenTellPatterns], RuleCatalog::standard()] as $checks) {
                $result = (new Runner)->check([$path], $checks);
                self::assertSame([], $result->violations->filter(static fn ($row): bool => $row->rule === 'parse_error')->all());
                $findings = $result->violations->filter(static fn ($row): bool => $row->rule === 'max_ask_then_tell_patterns')->values();
                self::assertCount(1, $findings);
                self::assertSame('genuine', $findings[0]->method);
                self::assertSame('Asked $services[\'first\'] via isReady(), then told it via notify()', $findings[0]->message);
                self::assertStringNotContainsString("\0", $findings[0]->message);
            }
        } finally {
            unlink($path);
        }
    }

    #[TestWith(['$ready = $service->isReady(); $service = $other;', ''])]
    #[TestWith(['$service = $other; $ready = $service->isReady();', '', 1])]
    #[TestWith(['$ready = $service->isReady();', '', 1])]
    #[TestWith(['$ready = $service->isReady();', '$service = $other;', 1])]
    public function testReceiverIdentityFollowsTheValueCapturedByAClosure(string $before, string $after, int $expected = 0): void
    {
        $source = '<?php class Target { function run($service, $other) {
            '.$before.'
            $run = function () use ($ready, $service) { if ($ready) { $service->notify(); } };
            '.$after.' $run();
        } }';

        self::assertCount($expected, $this->parseAndCollect($source));
    }

    #[TestWith(['', 1])]
    #[TestWith(['$services["current"] = $other;', 0])]
    #[TestWith(['$services["other"] = $other;', 1])]
    public function testClosureCapturesCurrentArrayElements(string $write, int $expected): void
    {
        $source = '<?php class Target { function run($services, $other) {
            $ready = $services["current"]->isReady(); '.$write.'
            $run = function () use ($ready, $services) { if ($ready) { $services["current"]->notify(); } };
            $run();
        } }';

        self::assertCount($expected, $this->parseAndCollect($source));
    }

    #[TestWith(['', 1])]
    #[TestWith(['$this->service = $other;', 0])]
    #[TestWith(['$this->cache = $other;', 1])]
    public function testClosureRetainsTheOwnerPropertyVersionAtCreation(string $write, int $expected): void
    {
        $source = '<?php class Target { function run($other) {
            $ready = $this->service->isReady(); '.$write.'
            $run = function () use ($ready) { if ($ready) { $this->service->notify(); } };
            $run();
        } }';

        self::assertCount($expected, $this->parseAndCollect($source));
    }

    #[DataProvider('receiverIdentities')]
    public function testReceiverIdentity(string $question, string $command, int $expected): void
    {
        $result = $this->parseAndCollect('<?php const FIRST = "first"; const SECOND = "second"; function target($app, array $services, $key, $other, $event) { if ('.$question.') { '.$command.'; } }');
        self::assertCount($expected, $result);
        if ($expected !== 0) {
            self::assertSame('target', $result[0]['method']);
            self::assertSame('isReady', $result[0]['question']);
            self::assertSame('notify', $result[0]['command']);
            if (str_contains($question, '[')) {
                self::assertStringContainsString('[', $result[0]['receiver']);
            }
        }
    }

    #[DataProvider('receiverIdentities')]
    public function testStandardRunnerPreservesReceiverIdentity(string $question, string $command, int $expected): void
    {
        $root = sys_get_temp_dir().'/soda-array-receivers-'.bin2hex(random_bytes(6));
        mkdir($root);
        $target = $root.'/Target.php';
        $control = $root.'/Control.php';
        file_put_contents($target, '<?php const FIRST = "first"; const SECOND = "second"; function target($app, array $services, $key, $other, $event) { if ('.$question.') { '.$command.'; } }');
        file_put_contents($control, '<?php function genuine($service) { if ($service->isReady()) { $service->notify(); } }');

        try {
            foreach ([[new NoAskThenTellPatterns], RuleCatalog::standard()] as $checks) {
                foreach ([[$target, $control], [$control, $target]] as $paths) {
                    $result = (new Runner)->check($paths, $checks);
                    self::assertSame([], $result->violations->filter(static fn ($row): bool => $row->rule === 'parse_error')->all());
                    $findings = $result->violations->filter(static fn ($row): bool => $row->rule === 'max_ask_then_tell_patterns')->values();
                    self::assertCount($expected + 1, $findings);
                    $genuine = $findings->filter(static fn ($row): bool => $row->method === 'genuine')->values();
                    self::assertCount(1, $genuine);
                    self::assertSame($control, $genuine[0]->file);
                    self::assertSame('Asked $service via isReady(), then told it via notify()', $genuine[0]->message);
                    self::assertSame(1, $genuine[0]->value);
                    self::assertSame(0, $genuine[0]->threshold);
                    self::assertSame(1, $genuine[0]->line);
                    $targets = $findings->filter(static fn ($row): bool => $row->method === 'target')->values();
                    self::assertCount($expected, $targets);
                    foreach ($targets as $finding) {
                        self::assertStringNotContainsString("\0", $finding->message);
                        if ($question === '$services[$key]->isReady()') {
                            self::assertSame('Asked $services[$key] via isReady(), then told it via notify()', $finding->message);
                        }
                    }
                }
            }
        } finally {
            unlink($target);
            unlink($control);
            rmdir($root);
        }
    }

    #[DataProvider('receiverBindingLoops')]
    public function testForeachReceiverBindings(string $body): void
    {
        $source = '<?php function target(array $services, $key) { '.$body.' } function genuine($service) { if ($service->isReady()) { $service->notify(); } }';
        $path = tempnam(sys_get_temp_dir(), 'soda-receiver-foreach-');
        self::assertIsString($path);
        file_put_contents($path, $source);

        try {
            foreach ([[new NoAskThenTellPatterns], RuleCatalog::standard()] as $checks) {
                $result = (new Runner)->check([$path], $checks);
                self::assertSame([], $result->violations->filter(static fn ($row): bool => $row->rule === 'parse_error')->all());
                $findings = $result->violations->filter(static fn ($row): bool => $row->rule === 'max_ask_then_tell_patterns')->values();
                self::assertCount(1, $findings);
                self::assertSame('genuine', $findings[0]->method);
                self::assertSame('Asked $service via isReady(), then told it via notify()', $findings[0]->message);
            }
        } finally {
            unlink($path);
        }
    }

    public static function receiverBindingLoops(): iterable
    {
        yield 'iterable is evaluated before key binding' => ['foreach (($ready = $services[$key]->isReady()) ? ["second" => 1] : [] as $key => $value) { if ($ready) { $services[$key]->notify(); } }'];
        yield 'later iteration can change key before loop exit' => ['$ready = null; foreach ($services as $key => $service) { if ($key === "second") { break; } $ready = $services[$key]->isReady(); } if ($ready) { $services[$key]->notify(); }'];
    }

    public static function receiverIdentities(): iterable
    {
        yield 'queried container commanded element' => ['$app->bound("events")', '$app["events"]->notify()', 0];
        yield 'queried element commanded container' => ['$app["events"]->isReady()', '$app->notify()', 0];
        yield 'different literal offsets' => ['$services["first"]->isReady()', '$services["second"]->notify()', 0];
        yield 'different integer offsets' => ['$services[0]->isReady()', '$services[1]->notify()', 0];
        yield 'different constant offsets' => ['$services[FIRST]->isReady()', '$services[SECOND]->notify()', 0];
        yield 'different class name offsets' => ['$services[First::class]->isReady()', '$services[Second::class]->notify()', 0];
        yield 'class name offset values preserve case' => ['$services[Service::class]->isReady()', '$services[service::class]->notify()', 0];
        yield 'different nested offsets' => ['$services["group"]["first"]->isReady()', '$services["group"]["second"]->notify()', 0];
        yield 'different nesting depths' => ['$services["group"]->isReady()', '$services["group"]["first"]->notify()', 0];
        yield 'property and indexed element' => ['$app->events->isReady()', '$app->events["nested"]->notify()', 0];
        yield 'different elements retain distinct property chains' => ['$services["first"]->owner->isReady()', '$services["second"]->owner->notify()', 0];
        yield 'dynamic offsets do not prove identical receivers' => ['$services[$key]->isReady()', '$services[$other]->notify()', 0];
        yield 'same nullsafe property' => ['$app?->service->isReady()', '$app?->service->notify()', 1];
        yield 'ordinary and nullsafe access to the same property' => ['$app?->service->isReady()', '$app->service->notify()', 1];
        yield 'different nullsafe properties' => ['$app?->service->isReady()', '$app?->other->notify()', 0];
        yield 'replaced nullsafe property' => ['$app?->service->isReady()', '$app->service = $other; $app?->service->notify()', 0];
        yield 'same indexed nullsafe property' => ['$app?->services[$key]->isReady()', '$app?->services[$key]->notify()', 1];
        yield 'replaced nullsafe property container' => ['$app?->services[$key]->isReady()', '$app->services = $other; $app?->services[$key]->notify()', 0];
        yield 'replaced receiver' => ['$app->isReady()', '$app = $other; $app->notify()', 0];
        yield 'replaced factory' => ['$app->get("x")->isReady()', '$app = $other; $app->get("x")->notify()', 0];
        yield 'literal query and command' => ['$app->{"isReady"}()', '$app->{"notify"}()', 1];
        yield 'literal property replacement' => ['$app->service->isReady()', '$app->{"service"} = $other; $app->service->notify()', 0];
        yield 'literal property reference' => ['$app->service->isReady()', 'replace($app->{"service"}); $app->service->notify()', 0];
        yield 'literal property read' => ['$app->{"service"}->isReady()', '$app->service->notify()', 1];
        yield 'literal property is not a chain' => ['$app->{"a->b"}->isReady()', '$app->a->b->notify()', 0];
        yield 'replaced property' => ['$app->service->isReady()', '$app->service = $other; $app->service->notify()', 0];
        yield 'different property' => ['$app->service->isReady()', '$app->other = $other; $app->service->notify()', 1];
        yield 'replaced service' => ['$services[$key]->isReady()', '$services[$key] = $other; $services[$key]->notify()', 0];
        yield 'removed service' => ['$services[$key]->isReady()', 'unset($services[$key]); $services[$key]->notify()', 0];
        yield 'nested service replacement' => ['$services[$key]["a"]->isReady()', '$services[$key]["a"] = $other; $services[$key]["a"]->notify()', 0];
        yield 'destructured service' => ['$services[$key]->isReady()', '[[$services[$key]]] = $other; $services[$key]->notify()', 0];
        yield 'dynamic destructured binding' => ['$services[$key]->isReady()', '[$$other] = [$event]; $services[$key]->notify()', 0];
        yield 'service argument may escape' => ['$services[$key]->isReady()', 'replace($services[$key]); $services[$key]->notify()', 0];
        yield 'service reference' => ['$services[$key]->isReady()', '$ref =& $services[$key]; $ref = $other; $services[$key]->notify()', 0];
        yield 'unrelated service array' => ['$services[$key]->isReady()', '$other[$key] = $event; $services[$key]->notify()', 1];
        yield 'distinct literal service' => ['$services["a"]->isReady()', '$services["b"] = $event; $services["a"]->notify()', 1];
        yield 'literal write can replace dynamic lookup' => ['$services[$key]->isReady()', '$services["a[b"] = $event; $services[$key]->notify()', 0];
        yield 'dynamic write can replace literal lookup' => ['$services["a"]->isReady()', '$services[$key] = $event; $services["a"]->notify()', 0];
        yield 'numeric string aliases integer key' => ['$services[1]->isReady()', '$services["1"] = $event; $services[1]->notify()', 0];
        yield 'replaced property element' => ['$app->services[$key]->isReady()', '$app->services[$key] = $event; $app->services[$key]->notify()', 0];
        yield 'direct receiver reference argument' => ['$app->isReady()', 'replace($app); $app->notify()', 0];
        yield 'unchanged variable offset remains genuine' => ['$services[$key]->isReady()', '$services[$key]->notify()', 1];
        yield 'changed variable offset does not prove identical receivers' => ['$services[$key]->isReady()', '$key = $other; $services[$key]->notify()', 0];
        yield 'changed nested variable offset does not prove identical receivers' => ['$services[$key]["first"]->isReady()', '$key = $other; $services[$key]["first"]->notify()', 0];
        yield 'effectful offsets do not prove identical receivers' => ['$services[nextKey()]->isReady()', '$services[nextKey()]->notify()', 0];
        yield 'direct receiver remains genuine' => ['$app->isReady()', '$app->notify()', 1];
        yield 'same literal offset remains genuine' => ['$services["first"]->isReady()', '$services["first"]->notify()', 1];
        yield 'literal quote spelling preserves identity' => ['$services["first"]->isReady()', "\$services['first']->notify()", 1];
        yield 'same integer offset remains genuine' => ['$services[0]->isReady()', '$services[0]->notify()', 1];
        yield 'same negative integer offset remains genuine' => ['$services[-1]->isReady()', '$services[-1]->notify()', 1];
        yield 'explicit plus preserves integer offset' => ['$services[+1]->isReady()', '$services[1]->notify()', 1];
        yield 'different signed offsets are distinct' => ['$services[-1]->isReady()', '$services[1]->notify()', 0];
        yield 'negative slot may be replaced through a numeric string' => ['$services[-1]->isReady()', '$services["-1"] = $other; $services[-1]->notify()', 0];
        yield 'separate negative slot write preserves the receiver' => ['$services[-1]->isReady()', '$services[-2] = $other; $services[-1]->notify()', 1];
        yield 'same nested offset remains genuine' => ['$services["group"]["first"]->isReady()', '$services["group"]["first"]->notify()', 1];
        yield 'same class name offset remains genuine' => ['$services[Service::class]->isReady()', '$services[Service::class]->notify()', 1];
        yield 'same property element remains genuine' => ['$app->events["first"]->isReady()', '$app->events["first"]->notify()', 1];
        yield 'different factory selector arguments' => ['$app->get("first")->isReady()', '$app->get("second")->notify()', 0];
        yield 'different factory selector methods' => ['$app->first()->isReady()', '$app->second()->notify()', 0];
        yield 'literal and class name factory selectors differ' => ['$app->make("config")->isReady()', '$app->make(Service::class)->notify()', 0];
        yield 'same literal factory selector remains genuine' => ['$app->get("first")->isReady()', '$app->get("first")->notify()', 1];
        yield 'effectful factory arguments do not prove identical receivers' => ['$app->get(nextKey())->isReady()', '$app->get(nextKey())->notify()', 0];
        yield 'different static factory methods' => ['Registry::first()->isReady()', 'Registry::second()->notify()', 0];
        yield 'different static factory arguments' => ['Registry::get("first")->isReady()', 'Registry::get("second")->notify()', 0];
        yield 'static class and returned service differ' => ['Registry::isReady()', 'Registry::get("first")->notify()', 0];
        yield 'same static factory selector remains genuine' => ['Registry::get("first")->isReady()', 'Registry::get("first")->notify()', 1];
        yield 'same static factory without arguments remains genuine' => ['Registry::first()->isReady()', 'Registry::first()->notify()', 1];
        yield 'effectful static factory arguments do not prove identical receivers' => ['Registry::get(nextKey())->isReady()', 'Registry::get(nextKey())->notify()', 0];
    }

    public function testIgnoresCommandsForDifferentReceiverAfterSingleQuestion(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class OrderProcessor {
    public function process(): void {
        if ($customer->isActive()) {
            $customer->notify();
            $supplier->ship();
        }
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertCount(1, $result);
        $this->assertSame('$customer', $result[0]['receiver']);
        $this->assertSame('isActive', $result[0]['question']);
        $this->assertSame('notify', $result[0]['command']);
    }

    public function testInterfaceOrAbstractCall(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class PaymentProcessor {
    public function process(Payment $payment): void {
        if ($payment->getAccount()->isVerified()) {
            $payment->getAccount()->debit();
        }
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertCount(1, $result);
        $this->assertSame('$payment->getAccount()', $result[0]['receiver']);
        $this->assertSame('isVerified', $result[0]['question']);
        $this->assertSame('debit', $result[0]['command']);
    }

    public function testMethodCallWithArguments(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class UserManager {
    public function grant(User $user): void {
        if ($user->hasRole('admin')) {
            $user->grantAccess('dashboard');
        }
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertCount(1, $result);
        $this->assertSame('$user', $result[0]['receiver']);
        $this->assertSame('hasRole', $result[0]['question']);
        $this->assertSame('grantAccess', $result[0]['command']);
    }

    public function testAnonymousClassAskThenTellDoesNotLeakIntoOuterMethod(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class UserManager {
    public function build(): object {
        return new class {
            public function ignored(User $user): void {
                if ($user->isActive()) {
                    $user->notify();
                }
            }
        };
    }
}
PHP;

        $this->assertSame([], $this->parseAndCollect($code));
    }

    #[DataProvider('pipelineRegressions')]
    public function testPipelinePreservesValidCodeAndDetectsControl(string $valid, string $invalid): void
    {
        $this->assertRulePipeline('max_ask_then_tell_patterns', $valid, $invalid);
    }

    public static function pipelineRegressions(): iterable
    {
        yield 'Pail and Sail: consumed ternary reads a value' => [
            'function name($user) { return $user->hasName() ? $user->name() : null; }',
            'function notify($user) { if ($user->isActive()) { $user->notify(); } }',
        ];
        yield 'Pail: object owns its state decision' => [
            'class LogFile { function log() { if ($this->isStale()) { $this->destroy(); } } }',
            'class LogFile { function log() { if ($this->file->isStale()) { $this->file->destroy(); } } }',
        ];
        yield 'Scout: prepared settings are guarded and forwarded' => [
            'function sync($engine, array $settings) { $settings = $engine->configureSoftDeleteFilter($settings); if ($settings) { $engine->updateIndexSettings("products", $settings); } }',
            'function sync($engine) { $ready = $engine->isReady(); if ($ready) { $engine->updateIndexSettings("products", []); } }',
        ];
    }
}
