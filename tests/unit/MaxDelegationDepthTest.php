<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\Composition\ClassBehaviorFacts;
use Cosmira\Soda\Analysis\FactCollector;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Rules\Structure\MaxDelegationDepth;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class MaxDelegationDepthTest extends TestCase
{
    public function testConditionalInterfaceMakesTheForwardingTargetAmbiguous(): void
    {
        self::assertSame([], $this->findings([
            '<?php if ($legacy) { interface STEP { function send($x); } }',
            '<?php if (!$legacy) { class Step { function send($x) { return Terminal::run($x); } } }',
            '<?php class Workflow { function __construct(private Step $next) {} function run($x) { return $this->next->send($x); } }',
        ], 1));
    }

    #[TestWith(['protected parent $next;', 'step'])]
    #[TestWith(['function __construct(protected ?parent $next) {}', 'step'])]
    #[TestWith(['use NextStep;', 'step'])]
    #[TestWith(['protected self $next;', 'base'])]
    public function testRelativeFieldTypesStayBoundToTheDeclaringClass(string $field, string $receiver): void
    {
        $findings = $this->findings([
            '<?php class Step { function send($x) { return Terminal::run($x); } }',
            '<?php trait NextStep { protected parent|null $next; }',
            '<?php class Base extends Step { '.$field.' }',
            '<?php class Workflow extends Base {
                function run($x) { return $this->next->send($x); }
                function send($x) { return trim($x); }
            }',
        ], 1);

        self::assertSame(['run'], array_column($findings, 'method'));
        self::assertStringContainsString('workflow::run -> '.$receiver.'::send', $findings[0]->message);
    }

    public function testMissingParentDoesNotBindToALaterSubclass(): void
    {
        self::assertSame([], $this->findings([
            '<?php trait NextStep { protected parent $next; }',
            '<?php class Base { use NextStep; function send($x) { return Terminal::run($x); } }',
            '<?php class Workflow extends Base { function run($x) { return $this->next->send($x); } }',
        ], 1));
    }

    public function testQuotedCallsPreserveDelegationDepth(): void
    {
        $findings = $this->findings(['<?php class Workflow {
            function __construct(private Step $next) {}
            function entry($x) { return $this->magic($x); }
            function magic($x) { return $this->{"next"}->{"send::other"}($x); }
            function run($x) { return $this->{"next"}->{"Send"}($x); }
        }
        class Step {
            function send($x) { return Terminal::{"run"}($x); }
        }'], 1);

        self::assertSame(['run'], array_column($findings, 'method'));
    }

    public function testCrossFileForwardingChainAndThreshold(): void
    {
        $sources = [
            '<?php namespace App; class First { function __construct(private Second $next) {} function run($value) { return $this->next->send(value: $value); } }',
            '<?php namespace App; class Second { function __construct(private Third $next) {} function send($value) { return $this->next->write($value); } }',
            '<?php namespace App; class Third { function __construct(private Terminal $next) {} function write($value) { return $this->next->finish($value); } }',
            '<?php namespace App; class Terminal { function finish($value) { return trim($value); } }',
        ];
        self::assertSame([], $this->findings($sources, 3));
        $findings = $this->findings($sources, 2);
        self::assertCount(1, $findings);
        self::assertSame(3, $findings[0]->value);
        self::assertSame(2, $findings[0]->threshold);
        self::assertSame('App\\First', $findings[0]->class);
        self::assertSame('run', $findings[0]->method);
        self::assertSame(1, $findings[0]->line);
        self::assertStringContainsString('app\\first::run -> app\\second::send -> app\\third::write', $findings[0]->message);
    }

    #[TestWith(['public readonly int', 0])]
    #[TestWith(['private int', 0])]
    #[TestWith(['int', 1])]
    public function testConstructorPromotionWritesBeforeForwarding(string $parameter, int $count): void
    {
        $findings = $this->findings(['<?php
            class Base { function __construct(int $id) { Registry::register($id); } }
            class Record extends Base { function __construct('.$parameter.' $id) { parent::__construct($id); } }
        '], 1);

        self::assertCount($count, $findings);
    }

    public function testSuperglobalWriteBreaksTheForwardingChain(): void
    {
        self::assertSame([], $this->findings(['<?php class Workflow {
            function run($x) { $_SESSION = $x; return $this->second($_SESSION); }
            function second($x) { return Terminal::run($x); }
        }'], 1));
    }

    #[TestWith(['Step::send($x)'])]
    #[TestWith(['$this->next->send($x)'])]
    public function testInaccessibleMethodsCannotExtendAChainThroughMagicDispatch(string $call): void
    {
        $findings = $this->findings([
            '<?php class Step {
                private static function send($x) { return Terminal::run($x); }
                public static function __callStatic($name, $args) { return count($args); }
                public function __call($name, $args) { return count($args); }
            }',
            '<?php class Workflow { private Step $next; function run($x) { return '.$call.'; } }',
        ], 1);

        self::assertSame([], $findings);
    }

    public function testMalformedForwardingFactsFailBeforeGraphTraversal(): void
    {
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse('<?php class Step { function run() { return self::next(); } }');
        $types = ClassBehaviorFacts::collect($nodes);
        $types['step']['methods']['run']['target'] = 'next';
        $project = new ProjectFacts;
        $project->files['step.php'] = ['classBehavior' => $types];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('next');
        iterator_to_array((new MaxDelegationDepth)->checkProject($project));
    }

    #[TestWith(['static', ['Base']])]
    #[TestWith(['self', ['Base', 'Child']])]
    public function testStaticDispatchRespectsTheCalledClass(string $receiver, array $expected): void
    {
        $findings = $this->findings(['<?php class Base {
            public static function run($x) { return '.$receiver.'::step($x); }
            private static function step($x) { return Terminal::run($x); }
        }
        class Child extends Base {
            public static function step($x) { return trim($x); }
        }'], 1);

        self::assertSame($expected, array_column($findings, 'class'));
    }

    public function testLocalPrivateMethodsAndStaticCallsCannotHideDepth(): void
    {
        $findings = $this->findings(['<?php class Workflow {
            function run($x) { return $this->second($x); }
            private function second($x) { return self::third($x); }
            private static function third($x) { return Terminal::run($x); }
        }'], 2);
        self::assertCount(1, $findings);
        self::assertSame(3, $findings[0]->value);
    }

    public function testAnOperationOrTransformationEndsTheTransparentChain(): void
    {
        self::assertSame([], $this->findings(['<?php class Workflow {
            function run($x) { authorize(); return $this->second($x); }
            function second($x) { return $this->third(trim($x)); }
            function third($x) { return Terminal::run($x); }
        }'], 1));
    }

    public function testForwardingCyclesAreAlwaysRejectedAndDeduplicated(): void
    {
        $findings = $this->findings(['<?php class Looping {
            function first($x) { return $this->second($x); }
            function second($x) { return $this->first($x); }
        }'], 10);
        self::assertCount(1, $findings);
        self::assertSame(2, $findings[0]->value);
        self::assertSame(0, $findings[0]->threshold);
        self::assertStringContainsString('cycle', $findings[0]->message);
    }

    public function testEntryPathsDoNotMultiplyCyclesOrChangeTheirLocations(): void
    {
        $findings = $this->findings(['<?php class Workflow {
            function run($x) { return $this->first($x); }
            function resume($x) { return $this->second($x); }
            function first($x) { return $this->second($x); }
            function second($x) { return $this->first($x); }
            function retry($x) { return $this->retry($x); }
        }'], 1);

        self::assertSame(['first', 'retry'], array_column($findings, 'method'));
        self::assertSame([4, 6], array_column($findings, 'line'));
        self::assertSame([2, 1], array_column($findings, 'value'));
        self::assertSame([0, 0], array_column($findings, 'threshold'));
        self::assertStringContainsString('workflow::first -> workflow::second -> workflow::first', $findings[0]->message);
    }

    public function testNullableDependenciesHaveOnePossibleClass(): void
    {
        $step = '<?php class Step { function send($x) { return Terminal::run($x); } }';
        foreach (['?Step' => 1, 'Step|null' => 1, 'null|Step' => 1, 'Step|Other' => 0, 'Step|Other|null' => 0] as $type => $count) {
            $source = '<?php class Workflow { public '.$type.' $next; function run($x) { return $this->next->send($x); } }';
            self::assertCount($count, $this->findings([$source, $step], 1), $type);
        }
    }

    public function testPropertyGetterCanPerformWorkBeforeDelegation(): void
    {
        $step = '<?php class Step { function send($x) { return Terminal::run($x); } }';
        $plain = '<?php class Workflow { public Step $next; function run($x) { return $this->next->send($x); } }';
        self::assertCount(1, $this->findings([$plain, $step], 1));

        self::assertSame([], $this->findings([
            '<?php class Workflow {
                public Step $next { get { authorize(); return new Step; } }
                function run($x) { return $this->next->send($x); }
            }',
            $step,
        ], 1));
    }

    public function testTraitsInheritanceAndLocalAliasesCannotHideTheChain(): void
    {
        $findings = $this->findings([
            '<?php trait Step { function run($x) { $alias = $x; $result = $this->Next->send($alias); return $result; } }',
            '<?php abstract class Base { use Step; function __construct(protected Second $Next) {} } class First extends Base {}',
            '<?php class Second { function send($x) { $alias = $x; return FinalStep::finish($alias); } }',
        ], 1);
        $classes = array_column($findings, 'class');
        self::assertContains('First', $classes);
        foreach ($findings as $finding) {
            self::assertSame(2, $finding->value);
        }
    }

    public function testOnlyTheDeclaringScopeCanDelegateThroughPrivateState(): void
    {
        $base = '<?php class Base {
            private Step $next;
            function inherited($x) { return $this->next->send($x); }
        }';
        $step = '<?php class Step { function send($x) { return Terminal::run($x); } }';
        foreach (['', 'private $next;', 'private Step|Other $next;'] as $field) {
            $child = '<?php class Workflow extends Base { '.$field.' function run($x) { return $this->next->send($x); } }';
            $findings = $this->findings([$base, $step, $child], 1);

            self::assertSame(['inherited', 'inherited'], array_column($findings, 'method'), $field);
            self::assertSame(['Base', 'Workflow'], array_column($findings, 'class'));
            self::assertSame([3, 3], array_column($findings, 'line'));
            self::assertSame($findings[0]->file, $findings[1]->file);
        }
    }

    public function testPrivateStaticParentFieldCannotBlockAChildInstanceField(): void
    {
        $findings = $this->findings([
            '<?php class Base { private static Step $next; }',
            '<?php class Workflow extends Base { private Step $next; function run($x) { return $this->next->send($x); } }',
            '<?php class Step { function send($x) { return Terminal::run($x); } }',
        ], 1);

        self::assertSame(['run'], array_column($findings, 'method'));
    }

    public function testRedeclaringAPublicFieldPreservesTheInheritedGetter(): void
    {
        self::assertSame([], $this->findings([
            '<?php class Base { public Step $next { get { authorize(); return new Step; } } }',
            '<?php class Workflow extends Base { public Step $next; function run($x) { return $this->next->send($x); } }',
            '<?php class Step { function send($x) { return Terminal::run($x); } }',
        ], 1));
    }

    public function testPositiveLimitIsRequired(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MaxDelegationDepth(0);
    }

    private function findings(array $sources, int $limit): array
    {
        $rule = new MaxDelegationDepth($limit);
        $project = new ProjectFacts;
        foreach ($sources as $source) {
            $path = tempnam(sys_get_temp_dir(), 'soda-delegation-');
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
