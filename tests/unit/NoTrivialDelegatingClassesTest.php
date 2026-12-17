<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\ForwardedCall;
use Cosmira\Soda\Rules\Structure\Delegation\TrivialDelegatingClassAnalyzer;
use Cosmira\Soda\Rules\Structure\Delegation\TrivialDelegatingClassFinding;
use Cosmira\Soda\Rules\Structure\NoTrivialDelegatingClasses;
use Cosmira\Soda\Tests\FiveRuleFixture;
use Cosmira\Soda\Tests\ParsesPhpSnippets;
use PhpParser\Node;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NoTrivialDelegatingClassesTest extends TestCase
{
    use ParsesPhpSnippets;

    #[TestWith(['$repository', ['Plain', 'Combined', 'Derived']])]
    #[TestWith(['$$key', []])]
    #[TestWith(['$_SESSION', []])]
    #[TestWith(['$this', []])]
    #[TestWith(['$undefined', []])]
    public function testOnlyConstructorInputsProveSimpleWiring(string $value, array $expected): void
    {
        $body = 'private $next;
            function __construct($key, $repository) { $this->next = '.$value.'; }
            function saveOrder() { return $this->next->saveOrder(); }';
        $findings = FiveRuleFixture::findings(new NoTrivialDelegatingClasses, '<?php
            class Plain { '.$body.' }
            trait Forward { '.$body.' }
            class Combined { use Forward; }
            class Derived extends Plain {}
        ');

        self::assertSame($expected, array_column($findings, 'class'));
        foreach ($findings as $finding) {
            self::assertSame('saveOrder', $finding->method);
            self::assertStringContainsString('saveOrder', $finding->message);
        }
    }

    #[TestWith(['function __construct(Repo $next { set => wrap($value); }) {}'])]
    #[TestWith(['function __construct(public Repo $next { set => wrap($value); }) {}'])]
    #[TestWith(['public Repo $next { get => resolve(); }'])]
    #[TestWith(['public static Repo $next;'])]
    public function testOnlyPlainInstancePropertiesProveWiring(string $property): void
    {
        $body = $property.' function save() { $this->next->save(); }';
        self::assertSame([], FiveRuleFixture::findings(new NoTrivialDelegatingClasses, '<?php
            class Plain { '.$body.' }
            trait Forward { '.$body.' }
            class Combined { use Forward; }
            class Derived extends Plain {}
        '));
    }

    public function testQuotedMembersStillForwardToTheSameDependency(): void
    {
        $this->assertRulePipeline(
            'no_trivial_delegating_classes',
            'class Saver { function __construct(private Repo $repo) {} function save() { $this->{"repo"}->{$this->action}(); } }',
            'class Saver { function __construct(private Repo $repo) {} function save() { $this->{"repo"}->{"save"}(); } }',
        );
    }

    public function testTrailingCommentsDoNotAddDelegateWork(): void
    {
        $this->assertRulePipeline(
            'no_trivial_delegating_classes',
            'class Saver { function __construct(private Repo $repo) { verify(); } function save() { $this->repo->save(); } }',
            'class Saver { function __construct(private Repo $repo) { /* promoted */ } function save() { $this->repo->save(); /* done */ } }',
        );
    }

    #[TestWith(['use LeftSide, RightSide;'])]
    #[TestWith(['use LeftSide; use RightSide;'])]
    public function testDiamondImportsRequireTheSameImplementationAndVisibility(string $imports): void
    {
        $source = <<<'PHP'
            trait SavesOrders { public function save(Order $order): void { $this->repository->save($order); } }
            trait LeftSide { use SavesOrders; }
            trait RightSide { %s }
            final class OrderSaver {
                %s
                public function __construct(private OrderRepository $repository) {}
            }
            PHP;

        $this->assertRulePipeline(
            'no_trivial_delegating_classes',
            sprintf($source, 'use SavesOrders { save as private; }', $imports),
            sprintf($source, 'use SavesOrders;', $imports),
        );
    }

    #[TestWith(['$_SESSION = $input; return $this->next->save($_SESSION);'])]
    #[TestWith(['$_ENV = $this->next->save($input); return $_ENV;'])]
    #[TestWith(['$unused = $undefined; return $this->next->save($input);'])]
    public function testObservableAssignmentsAreNotTransparent(string $body): void
    {
        $class = '<?php final class Store { function __construct(private Repository $next) {} public function save($input) { %s } }';
        self::assertSame([], $this->analyze(sprintf($class, $body)));
    }

    public function testForwardingUsesArgumentOrderWithoutChangingTheOriginalCall(): void
    {
        $class = $this->firstStatement('class Store { function save($input) { $copy = $input; return $this->{"next"}->{"save"}(data: $copy); } }');
        $method = $class->getMethod('save');
        $method->params = [3 => $method->params[0]];
        $original = $method->stmts[1]->expr;
        $original->args = [7 => $original->args[0]];

        $call = (new ForwardedCall)->of($method);
        self::assertSame('input', $call->args[0]->value->name);
        self::assertSame('data', $call->args[0]->name->toString());
        self::assertSame('next', $original->var->name->value);
        self::assertSame('save', $original->name->value);
        self::assertSame('copy', $original->args[7]->value->name);
    }

    public function testReportsPromotedDependencyPassThrough(): void
    {
        $source = <<<'PHP'
<?php
final class OrderSaver
{
    public function __construct(private OrderRepository $repository) {}

    public function save(Order $order): void
    {
        $this->repository->save($order);
    }
}
PHP;

        $findings = $this->analyze($source);

        $this->assertCount(1, $findings);
        $this->assertSame('OrderSaver', $findings[0]->class);
        $this->assertSame(['save'], $findings[0]->methods);
        $this->assertSame('repository', $findings[0]->delegate);
        $this->assertSame(2, $findings[0]->line);
    }

    public function testReportsTraditionalConstructorWiringAndReturnedDelegation(): void
    {
        $source = <<<'PHP'
<?php
final class UserFinder
{
    private UserRepository $repository;

    public function __construct(UserRepository $repository)
    {
        $this->repository = $repository;
    }

    public function find(UserId $id): User
    {
        return $this->repository->find($id);
    }
}
PHP;

        $findings = $this->analyze($source);

        $this->assertCount(1, $findings);
        $this->assertSame('UserFinder', $findings[0]->class);
        $this->assertSame(['find'], $findings[0]->methods);
    }

    public function testRuleBuildsActionableClassAndMethodViolation(): void
    {
        $source = <<<'PHP'
<?php
final class OrderSaver
{
    public function __construct(private OrderRepository $repository) {}

    public function save(Order $order): void
    {
        $this->repository->save($order);
    }
}
PHP;
        $nodes = $this->parse($source);

        $violations = (new NoTrivialDelegatingClasses)->checkFile(new FileFacts('/project/src/OrderSaver.php', $source, $nodes, []));

        $this->assertCount(1, $violations);
        $this->assertSame('no_trivial_delegating_classes', $violations[0]->rule);
        $this->assertSame('OrderSaver', $violations[0]->class);
        $this->assertSame('save', $violations[0]->method);
        $this->assertSame(2, $violations[0]->line);
        $this->assertStringContainsString('only forwards unchanged arguments', (string) $violations[0]->message);
        $this->assertStringContainsString('adding an interface alone does not simplify it', (string) $violations[0]->message);
    }

    public function testProductionPipelineLoadsRuleFromConfigAndReportsQualifiedClass(): void
    {
        $directory = sys_get_temp_dir().'/soda-trivial-delegation-'.uniqid();
        mkdir($directory, 0700, true);
        $sourcePath = $directory.'/OrderSaver.php';
        $configPath = $directory.'/soda.php';

        file_put_contents($sourcePath, <<<'PHP'
<?php
namespace App\Order;

final class OrderSaver
{
    public function __construct(private OrderRepository $repository) {}
    public function save(Order $order): void { $this->repository->save($order); }
}
PHP);
        file_put_contents($configPath, <<<'PHP'
<?php
return \Cosmira\Soda\Config\Soda::configure()->with([
    new \Cosmira\Soda\Rules\Structure\NoTrivialDelegatingClasses(),
]);
PHP);

        try {
            $result = Analyzer::analyze([$sourcePath], $configPath);

            $this->assertCount(1, $result->violations);
            $this->assertSame('no_trivial_delegating_classes', $result->violations[0]->rule);
            $this->assertSame('App\Order\OrderSaver', $result->violations[0]->class);
        } finally {
            unlink($sourcePath);
            unlink($configPath);
            rmdir($directory);
        }
    }

    public function testReportsAllTransparentOperationsOncePerClass(): void
    {
        $source = <<<'PHP'
<?php
final class OrderGateway
{
    public function __construct(private OrderRepository $repository) {}
    public function save(Order $order): void { $this->repository->save($order); }
    public function delete(Order $order): void { $this->repository->delete($order); }
}
PHP;
        $findings = $this->analyze($source);
        self::assertCount(1, $findings);
        self::assertSame(['save', 'delete'], $findings[0]->methods);
        self::assertSame('repository', $findings[0]->delegate);
        $violations = (new NoTrivialDelegatingClasses)->checkFile(new FileFacts('/project/OrderGateway.php', $source, $this->parse($source), []));
        self::assertCount(1, $violations);
        self::assertSame(1, $violations[0]->value);
        self::assertNull($violations[0]->method);
        self::assertStringContainsString('save, delete', $violations[0]->message);
    }

    public function testDecorationsAndRenamingDoNotAuthorizePassThrough(): void
    {
        foreach (['implements SavesOrders', ''] as $contract) {
            $source = '<?php #[Boundary] class Wrapper '.$contract.' {
                const MARKER = 1;
                public function __construct(private Repository $repository) {}
                #[Operation] public function renamed($order) { return $this->repository->save(order: $order); }
            }';
            self::assertCount(1, $this->analyze($source));
        }
    }

    #[DataProvider('legitimateSmallClassProvider')]
    public function testAllowsSmallClassWithIndependentReasonToExist(string $source): void
    {
        $this->assertSame([], $this->analyze($source));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function legitimateSmallClassProvider(): iterable
    {
        yield 'specialized subtype' => [<<<'PHP'
<?php
final class DomainFailure extends RuntimeException
{
    public function message(string $key): string { return $this->translator->message($key); }
}
PHP];

        yield 'value object exposes state' => [<<<'PHP'
<?php
final readonly class UserId
{
    public function __construct(private string $value) {}
    public function value(): string { return $this->value; }
}
PHP];

        yield 'method adds a policy decision' => [<<<'PHP'
<?php
final class OrderSaver
{
    public function __construct(private OrderRepository $repository) {}
    public function save(Order $order): void
    {
        if ($order->isValid()) {
            $this->repository->save($order);
        }
    }
}
PHP];

        yield 'adapter transforms an argument' => [<<<'PHP'
<?php
final class OrderSaver
{
    public function __construct(private OrderRepository $repository) {}
    public function save(Order $order): void { $this->repository->save($order->normalized()); }
}
PHP];

        yield 'class owns additional state' => [<<<'PHP'
<?php
final class RetryingOrderSaver
{
    public function __construct(
        private OrderRepository $repository,
        private int $attempts,
    ) {}
    public function save(Order $order): void { $this->repository->save($order); }
}
PHP];

        yield 'constructor establishes an invariant' => [<<<'PHP'
<?php
final class OrderSaver
{
    public function __construct(private OrderRepository $repository)
    {
        assert($repository->isWritable());
    }
    public function save(Order $order): void { $this->repository->save($order); }
}
PHP];

        yield 'second method owns behavior' => [<<<'PHP'
<?php
final class OrderGateway
{
    public function __construct(private OrderRepository $repository) {}
    public function save(Order $order): void { $this->repository->save($order); }
    public function delete(Order $order): void { $this->repository->delete($order->identifier()); }
}
PHP];

        yield 'operations use different collaborators' => [<<<'PHP'
<?php
final class OrderGateway
{
    public function __construct(private OrderRepository $repository, private Logger $logger) {}
    public function save(Order $order): void { $this->repository->save($order); }
    public function log(Order $order): void { $this->logger->log($order); }
}
PHP];

        yield 'trait provides domain behavior' => [<<<'PHP'
<?php
trait ArchivesOrders { public function archive(Order $order): void { $this->repository->markArchived($order); } }
final class OrderGateway
{
    use ArchivesOrders;
    public function __construct(private OrderRepository $repository) {}
    public function save(Order $order): void { $this->repository->save($order); }
    public function delete(Order $order): void { $this->repository->delete($order); }
}
PHP];

        yield 'fluent builder returns its owner' => [<<<'PHP'
<?php
final class OrderQuery
{
    public function __construct(private Query $query) {}
    public function where(string $value): self { $this->query->where($value); return $this; }
    public function get(): array { return $this->query->get(); }
}
PHP];

        yield 'constructor without operations' => [<<<'PHP'
<?php
final readonly class OrderGateway
{
    public function __construct(public OrderRepository $repository) {}
}
PHP];

        yield 'named contract without forwarding' => [<<<'PHP'
<?php
final class MaxItems extends Check
{
    public function id(): string { return 'max_items'; }
}
PHP];

        yield 'anonymous class' => [<<<'PHP'
<?php
$saver = new class($repository) {
    public function __construct(private OrderRepository $repository) {}
    public function save(Order $order): void { $this->repository->save($order); }
};
PHP];
    }

    /**
     * @return list<TrivialDelegatingClassFinding>
     */
    private function analyze(string $source): array
    {
        return (new TrivialDelegatingClassAnalyzer)->analyze($this->parse($source));
    }

    /**
     * @return list<Node>
     */
    private function parse(string $source): array
    {
        return (new ParserFactory)->createForNewestSupportedVersion()->parse($source) ?? [];
    }
}
