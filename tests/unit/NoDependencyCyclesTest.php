<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\FactCollector;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Analysis\StronglyConnectedComponents;
use Cosmira\Soda\Rules\Architecture\NoDependencyCycles;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NoDependencyCyclesTest extends TestCase
{
    public function testCycleAnalysisNeedsNoOwnerBehavior(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-cycle-');
        file_put_contents($path, '<?php namespace App; final class Item { public function __construct(self $item) {} }');

        try {
            $rule = new NoDependencyCycles;
            $facts = (new FactCollector)->collect($path, $rule->requiredAnalyses());
            $project = new ProjectFacts;
            $project->add($facts);
            self::assertCount(1, iterator_to_array($rule->checkProject($project)));
            self::assertSame([], $facts->metrics['ownerDesign']);
            self::assertArrayNotHasKey('construction', iterator_to_array($facts->rows('class'))[0]);
        } finally {
            unlink($path);
        }
    }

    public function testTypedConstantsCanCloseAModuleCycle(): void
    {
        $findings = $this->findings([
            '<?php namespace Sales; class Order { public const ?\Billing\Invoice INVOICE = null; }',
            '<?php namespace Billing; class Invoice { function order(\Sales\Order $order) {} }',
        ]);

        self::assertCount(1, $findings);
        self::assertStringContainsString('billing, sales', $findings[0]->message);
    }

    public function testNestedAnonymousBaseDoesNotCloseAModuleCycle(): void
    {
        $findings = $this->findings([
            '<?php namespace Sales; class Order { function make() { return new class { function item() { return new class extends \Billing\Invoice {}; } }; } }',
            '<?php namespace Billing; class Invoice { function order(\Sales\Order $order) {} }',
        ]);

        self::assertCount(0, $findings);
    }

    public function testCrossFileCycleHasEvidence(): void
    {
        $findings = $this->findings([
            '<?php namespace Sales; use Billing\\Invoice as Bill; class Order { function pay(Bill $bill) {} }',
            '<?php namespace Billing; class Invoice { function order(\\Sales\\Order $order) {} }',
        ]);
        self::assertCount(1, $findings);
        self::assertSame(2, $findings[0]->value);
        self::assertSame(0, $findings[0]->threshold);
        self::assertSame(1, $findings[0]->line);
        self::assertStringContainsString('billing, sales', $findings[0]->message);
    }

    public function testConstructorPathShowsMutualDependencyEvenWithASelfLoop(): void
    {
        $findings = $this->findings([
            '<?php namespace App; final class A { function __construct(self $copy, B $b) {} }',
            '<?php namespace App; final class B { function __construct(A $a) {} }',
        ]);

        self::assertCount(1, $findings);
        self::assertSame(2, $findings[0]->value);
        self::assertStringContainsString('App\\A::__construct($b) -> App\\B', $findings[0]->message);
        self::assertStringContainsString('App\\B::__construct($a) -> App\\A', $findings[0]->message);
    }

    public function testAmbiguousDeclarationsCannotProveAModuleCycle(): void
    {
        $sources = [
            '<?php namespace Sales; class Order {}',
            '<?php namespace Sales; class ORDER { function pay(\Billing\Invoice $invoice) {} }',
            '<?php namespace Billing; class Invoice { function order(\Sales\Order $order) {} }',
        ];

        self::assertSame([], $this->findings($sources));
        self::assertSame([], $this->findings(array_reverse($sources)));
    }

    public function testAllNamedTypesParticipateInModuleAndConstructorAmbiguity(): void
    {
        foreach (['class', 'enum', 'interface', 'trait'] as $kind) {
            $other = '<?php namespace App; '.$kind.' A {}';
            $owner = 'final class A { function __construct(B $b) {} }';
            $peer = '<?php namespace App; final class B { function __construct(A $a) {} }';
            self::assertSame([], $this->findings([$other.' '.$owner, $peer]), $kind);
            self::assertSame([], $this->findings(['<?php namespace App; '.$owner, $peer, $other]), $kind);

            $source = 'class A { function run(\Other\B $b) {} }';
            $target = '<?php namespace Other; class B { function run(\App\A $a) {} }';
            self::assertSame([], $this->findings([$other.' '.$source, $target]), $kind);
            self::assertSame([], $this->findings([$target, $other, '<?php namespace App; '.$source]), $kind);
        }
    }

    public function testOneWayAndInternalDependenciesAreAllowed(): void
    {
        self::assertSame([], $this->findings([
            '<?php namespace Sales; class Order { function pay(\\Billing\\Invoice $bill) {} }',
            '<?php namespace Billing; class Invoice {}',
        ]));
        self::assertSame([], $this->findings(['<?php namespace Sales; class Order { function run(Item $item) {} } class Item { function run(Order $order) {} }']));
    }

    public function testConfiguredPrefixGroupsNestedNamespaces(): void
    {
        $sources = [
            '<?php namespace App\\Sales\\Orders; class Order { function run(\\App\\Sales\\Items\\Item $item) {} }',
            '<?php namespace App\\Sales\\Items; class Item { function run(\\App\\Sales\\Orders\\Order $order) {} }',
        ];
        self::assertCount(1, $this->findings($sources));
        self::assertSame([], $this->findings($sources, ['App\\Sales']));
        self::assertCount(1, $this->findings($sources, ['App\\Sales', 'App\\Sales\\Items']));
    }

    public function testCyclePathClosesTheShortestRouteThroughTheStart(): void
    {
        $graph = ['a' => ['b', 'c'], 'b' => ['c'], 'c' => ['a']];
        self::assertSame(['a', 'c', 'a'], StronglyConnectedComponents::cyclePath($graph, ['a', 'b', 'c']));
        self::assertSame(['a', 'a'], StronglyConnectedComponents::cyclePath(['a' => ['a']], ['a']));
    }

    public function testDeepDependencyChainClosesWithoutUsingThePhpCallStack(): void
    {
        $graph = [];
        for ($i = 0; $i < 20000; $i++) {
            $graph['m'.$i] = ['m'.($i + 1)];
        }

        $graph['m20000'] = ['m1'];
        $components = (new StronglyConnectedComponents)->collect($graph);

        self::assertCount(2, $components);
        self::assertCount(20000, $components[0]);
        self::assertCount(20001, StronglyConnectedComponents::cyclePath($graph, $components[0]));
        self::assertSame(['m0'], $components[1]);
    }

    public function testComponentFinderHandlesLongCycleAndResetsBetweenProjects(): void
    {
        $finder = new StronglyConnectedComponents;
        self::assertSame([['a', 'b', 'c'], ['d', 'e']], $finder->collect(['a' => ['b'], 'b' => ['c'], 'c' => ['a'], 'd' => ['e'], 'e' => ['d']]));
        self::assertSame([['x']], $finder->collect(['x' => []]));
    }

    public function testRepeatedConstructorDependencyUsesTheFirstParameter(): void
    {
        $sources = [
            '<?php namespace App; final class Route { public function __construct(Stop $start, Stop $end) {} }',
            '<?php namespace App; final class Stop { public function __construct(Route $route) {} }',
        ];

        $findings = $this->findings($sources);

        self::assertCount(1, $findings);
        self::assertSame(2, $findings[0]->value);
        self::assertStringContainsString('Route::__construct($start)', $findings[0]->message);
        self::assertStringNotContainsString('$end', $findings[0]->message);
    }

    public function testRequiredConstructorCycleWithinOneNamespace(): void
    {
        $sources = [
            '<?php namespace App; final class Checkout { public function __construct(Stock $stock) {} }',
            '<?php namespace App; final class Stock { public function __construct(Checkout $checkout) {} }',
        ];
        $findings = $this->findings($sources);
        self::assertCount(1, $findings);
        self::assertSame('no_dependency_cycles', $findings[0]->rule);
        self::assertSame(2, $findings[0]->value);
        self::assertSame(0, $findings[0]->threshold);
        self::assertStringContainsString('Constructor dependency cycle', $findings[0]->message);
        self::assertStringContainsString('App\\Checkout::__construct($stock)', $findings[0]->message);
        self::assertStringContainsString('App\\Stock::__construct($checkout)', $findings[0]->message);
        self::assertSame(1, $findings[0]->line);
        self::assertCount(1, $this->findings(array_reverse($sources)));
        self::assertCount(1, $this->findings($sources, ['App']));
        self::assertSame([], $this->findings($sources, ['Other']));
    }

    public function testConstructorCycleThroughThreeFilesAndAliases(): void
    {
        $findings = $this->findings([
            '<?php namespace App; use App\\Second as Peer; final class First { public function __construct(Peer $peer) {} }',
            '<?php namespace App; final class Second { public function __construct(Third $next) {} }',
            '<?php namespace App; final class Third { public function __construct(First $first) {} }',
        ]);
        self::assertCount(1, $findings);
        self::assertSame(3, $findings[0]->value);
        foreach (['App\\First', 'App\\Second', 'App\\Third'] as $type) {
            self::assertStringContainsString($type, $findings[0]->message);
        }
    }

    #[TestWith(['PeerAlias&Tagged', 1])]
    #[TestWith(['(PeerAlias&Tagged)|(PeerAlias&Audited)', 1])]
    #[TestWith(['(PeerAlias&Tagged)|null', 0])]
    #[TestWith(['(PeerAlias&Tagged)|Other', 0])]
    public function testCompositeTypesProveOnlyMandatoryConstructorDependencies(string $type, int $count): void
    {
        $findings = $this->findings([
            '<?php namespace App; interface Tagged {} interface Audited {} final class Other {}',
            '<?php namespace App; final class Peer implements Tagged, Audited { public function __construct(Owner $owner) {} }',
            '<?php namespace App; use App\Peer as PeerAlias; final class Owner { public function __construct('.$type.' $peer) {} }',
        ]);

        self::assertCount($count, $findings);
        if ($count > 0) {
            self::assertStringContainsString('App\\Owner::__construct($peer) -> App\\Peer', $findings[0]->message);
        }
    }

    public function testConstructorSelfCycleIsReported(): void
    {
        $findings = $this->findings(['<?php namespace App; final class Chain { public function __construct(self $previous) {} }']);
        self::assertCount(1, $findings);
        self::assertSame(1, $findings[0]->value);
        self::assertStringContainsString('App\\Chain::__construct($previous)', $findings[0]->message);
    }

    public function testConstructorCyclesDoNotDuplicateModuleFindings(): void
    {
        $findings = $this->findings([
            '<?php namespace First; final class A { public function __construct(\\Second\\B $b) {} }',
            '<?php namespace Second; final class B { public function __construct(\\First\\A $a) {} }',
        ]);
        self::assertCount(1, $findings);
        self::assertStringContainsString('Mutually dependent modules', $findings[0]->message);
    }

    public function testPossibleConstructionBreaksRemainAccepted(): void
    {
        foreach ([
            '?A $a', 'A $a = new A()', 'A ...$items', 'A|\\stdClass $a', 'A &$a', '\\Closure $factory',
        ] as $parameter) {
            self::assertSame([], $this->findings([
                '<?php namespace App; final class A { public function __construct(B $b) {} }',
                '<?php namespace App; final class B { public function __construct('.$parameter.') {} }',
            ]), $parameter);
        }
        foreach ([
            'class B { public function __construct(A $a) {} }',
            'abstract class B { public function __construct(A $a) {} }',
            'interface B {}',
            'final class B { private function __construct(A $a) {} }',
            'final class B extends Base { public function __construct(A $a) {} }',
            'final class B { use Concern; public function __construct(A $a) {} }',
        ] as $declaration) {
            self::assertSame([], $this->findings([
                '<?php namespace App; final class A { public function __construct(B $b) {} }',
                '<?php namespace App; '.$declaration,
            ]), $declaration);
        }
    }

    public function testUnusedImportsMethodParametersAndUnknownClassesDoNotCreateConstructionEdges(): void
    {
        self::assertSame([], $this->findings([
            '<?php namespace App; use App\\B; final class A { public function run(B $b) {} }',
            '<?php namespace App; final class B { public function __construct(A $a) {} }',
        ]));
        self::assertSame([], $this->findings([
            '<?php namespace App; final class A { public function __construct(External $dependency) {} }',
        ]));
    }

    public function testGroupingModulesCannotHideARequiredConstructorCycle(): void
    {
        $sources = [
            '<?php namespace App\\Sales; final class Checkout { public function __construct(\\App\\Sales\\Stock\\Inventory $stock) {} }',
            '<?php namespace App\\Sales\\Stock; final class Inventory { public function __construct(\\App\\Sales\\Checkout $checkout) {} }',
        ];
        $moduleFindings = $this->findings($sources);
        self::assertCount(1, $moduleFindings);
        self::assertStringContainsString('Mutually dependent modules', $moduleFindings[0]->message);
        $constructionFindings = $this->findings($sources, ['App\\Sales']);
        self::assertCount(1, $constructionFindings);
        self::assertStringContainsString('Constructor dependency cycle', $constructionFindings[0]->message);
    }

    public function testIndependentCyclesAndPromotedParametersKeepTheirOwnEvidence(): void
    {
        $findings = $this->findings([
            '<?php namespace App; final class A { public function __construct(public B $b) {} }',
            '<?php namespace App; final class B { public function __construct(public A $a) {} }',
            '<?php namespace App; final class C { public function __construct(D $d, External $external) {} }',
            '<?php namespace App; final class D { public function __construct(C $c) {} }',
        ]);
        self::assertCount(2, $findings);
        self::assertSame([2, 2], array_column($findings, 'value'));
        self::assertStringContainsString('App\\A::__construct($b)', $findings[0]->message);
        self::assertStringNotContainsString('App\\C', $findings[0]->message);
        self::assertStringContainsString('App\\C::__construct($d)', $findings[1]->message);
        self::assertStringNotContainsString('External', $findings[1]->message);
    }

    public function testDuplicateClassDeclarationsAcrossFilesDoNotProveConstruction(): void
    {
        self::assertSame([], $this->findings([
            '<?php namespace App; final class A { public function __construct(B $b) {} }',
            '<?php namespace App; final class A { public function __construct() {} }',
            '<?php namespace App; final class B { public function __construct(A $a) {} }',
        ]));
        self::assertSame([], $this->findings([
            '<?php namespace App; final class A { public function __construct(B $b) {} }',
            '<?php namespace App; final class B { public function __construct() {} }',
        ]));
    }

    private function findings(array $sources, array $modules = []): array
    {
        $rule = new NoDependencyCycles($modules);
        $project = new ProjectFacts;
        foreach ($sources as $source) {
            $path = tempnam(sys_get_temp_dir(), 'soda-cycle-');
            file_put_contents($path, $source);

            try {
                $project->add((new FactCollector)->collect($path, $rule->requiredAnalyses()));
            } finally {
                unlink($path);
            }
        }

        return iterator_to_array($rule->checkProject($project));
    }
}
