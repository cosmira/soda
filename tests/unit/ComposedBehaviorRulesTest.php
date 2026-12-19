<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\Composition\BehaviorComposition;
use Cosmira\Soda\Analysis\Composition\ClassBehaviorFacts;
use Cosmira\Soda\Analysis\FactCollector;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Rules\Architecture\NoRepeatedTypeDispatch;
use Cosmira\Soda\Rules\Complexity\NoRepeatedCompoundConditions;
use Cosmira\Soda\Rules\Structure\NoTrivialDelegatingClasses;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ComposedBehaviorRulesTest extends TestCase
{
    #[TestWith(['next', ['Plain', 'Combined', 'Derived']])]
    #[TestWith(['Next', []])]
    #[TestWith(['*', []])]
    public function testQuotedConstructorTargetsWireTheSameDelegate(string $field, array $expected): void
    {
        $body = 'private $next;
            function __construct($repo) { $this->{"'.$field.'"} = $repo; }
            function save() { return $this->next->save(); }';
        $findings = $this->findings(new NoTrivialDelegatingClasses, [
            '<?php class Plain { '.$body.' } trait Forward { '.$body.' }
            class Combined { use Forward; } class Derived extends Plain {}',
        ]);

        self::assertEqualsCanonicalizing($expected, array_column($findings, 'class'));
    }

    public function testConditionalMethodsKeepTheirOwnDeclaration(): void
    {
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse(<<<'PHP'
            <?php
            if (enabled()) {
                class Job extends First { use One; public function run() {} }
            } else {
                class Job extends Second { use Two; public function stop() {} }
            }
            PHP);
        $types = ClassBehaviorFacts::collect($nodes);
        $job = $types['job'];

        self::assertTrue($job['ambiguous']);
        self::assertSame(['run'], array_keys($job['methods']));
        self::assertSame(3, $job['line']);
        self::assertSame('First', $job['parent']);
        self::assertSame(['one'], $job['uses'][0]['traits']);
        self::assertSame([], (new BehaviorComposition)->resolve($types));
    }

    public function testConditionalTraitsCannotProveTransparentDelegation(): void
    {
        $policy = 'trait Policy { function run($item) { authorize($item); return $this->next->save($item); } }';
        $forward = 'trait POLICY { function run($item) { return $this->next->save($item); } }';
        $wrapper = '<?php class Wrapper { use Policy; function __construct(private Service $next) {} }';
        $first = '<?php if ($secure) { '.$policy.' }';
        $second = '<?php if (!$secure) { '.$forward.' }';

        foreach ([[$first, $second], [$second, $first], [$first.' else { '.$forward.' }']] as $files) {
            self::assertSame([], $this->findings(new NoTrivialDelegatingClasses, [...$files, $wrapper]));
        }
    }

    #[TestWith(['use First, Second; use Forwarding;', 1])]
    #[TestWith(['use Forwarding; use First, Second;', 1])]
    #[TestWith(['use First, Second, Forwarding;', 1])]
    #[TestWith(['use Forwarding, Other;', 0])]
    #[TestWith(['use Forwarding; use Other;', 0])]
    public function testTraitMethodSelection(string $imports, int $expected): void
    {
        $findings = $this->findings(new NoTrivialDelegatingClasses, [
            '<?php trait First { abstract public function run($item); }
            trait Second { abstract public function run($item); }
            trait Forwarding { function run($item) { return $this->next->save($item); } }
            trait Other { function run($item) { return $this->next->send($item); } }',
            '<?php class Wrapper { '.$imports.' function __construct(private Service $next) {} }',
        ]);

        self::assertCount($expected, $findings);
    }

    public function testForwardingTraitCannotHideAWrapper(): void
    {
        $findings = $this->findings(new NoTrivialDelegatingClasses, [
            '<?php namespace App; trait Forwarding { function run($item) { return $this->next->save($item); } }',
            '<?php namespace App; class Wrapper { use Forwarding; function __construct(private Service $next) {} }',
        ]);
        self::assertCount(1, $findings);
        self::assertSame('App\\Wrapper', $findings[0]->class);
        self::assertSame('run', $findings[0]->method);
    }

    public function testKnownParentPrivateDependencyDoesNotExemptSubclass(): void
    {
        $findings = $this->findings(new NoTrivialDelegatingClasses, [
            '<?php abstract class BaseWrapper { function __construct(private Service $next) {} function run($item) { return $this->next->save($item); } }',
            '<?php final class Wrapper extends BaseWrapper {}',
        ]);
        self::assertCount(1, $findings);
        self::assertSame('Wrapper', $findings[0]->class);
    }

    public function testPolicyInTraitPreservesRealBehavior(): void
    {
        self::assertSame([], $this->findings(new NoTrivialDelegatingClasses, [
            '<?php trait Policy { function run($item) { authorize($item); return $this->next->save($item); } }',
            '<?php class Wrapper { use Policy; function __construct(private Service $next) {} }',
        ]));
    }

    #[TestWith(['State::Open', 'state::Open', 1])]
    #[TestWith(['State::Open', 'State::OPEN', 0])]
    #[TestWith(['State::class', 'state::class', 0])]
    #[TestWith(['State::class', 'State::CLASS', 1])]
    #[TestWith(['self::class', 'SELF::CLASS', 1])]
    public function testClassConstantsInConditions(string $first, string $second, int $expected): void
    {
        $findings = $this->findings(new NoRepeatedCompoundConditions(2), [
            '<?php class Job {
                private $state;
                private bool $active;
                function first() { if ($this->active && $this->state === '.$first.') {} }
                function second() { if ($this->active && $this->state === '.$second.') {} }
            }',
        ]);

        self::assertCount($expected, $findings);
    }

    public function testChildReadsCannotBindToInaccessibleParentState(): void
    {
        self::assertSame([], $this->findings(new NoRepeatedCompoundConditions, [
            '<?php class BaseState { private bool $active; protected bool $paused; function first() { if ($this->active && !$this->paused) {} } }',
            '<?php class Subscription extends BaseState {
                function second() { if ($this->active && !$this->paused) {} }
                function third() { if ($this->active && !$this->paused) {} }
            }',
        ]));
    }

    public function testParentTraitAndOwnConditionsAreCountedTogether(): void
    {
        $findings = $this->findings(new NoRepeatedCompoundConditions, [
            '<?php abstract class BaseState { protected bool $active; protected bool $paused; function first() { if ($this->active && !$this->paused) {} } }',
            '<?php trait Reminder { function second() { if ($this->active && !$this->paused) {} } }',
            '<?php class Subscription extends BaseState { use Reminder; function third() { if ($this->active && !$this->paused) {} } }',
        ]);
        self::assertCount(1, $findings);
        self::assertSame('Subscription', $findings[0]->class);
        self::assertSame(3, $findings[0]->value);
        self::assertSame(2, $findings[0]->threshold);
        self::assertStringContainsString('first()', $findings[0]->message);
        self::assertStringContainsString('second()', $findings[0]->message);
        self::assertStringContainsString('third()', $findings[0]->message);
    }

    public function testTraitAliasesPreserveAllConditionLinesUnderTheOriginalMethod(): void
    {
        $findings = $this->findings(new NoRepeatedCompoundConditions, [
            <<<'PHP'
            <?php
            trait Reminder {
                function first() {
                    if ($this->active && !$this->paused) {}
                    if ($this->active && !$this->paused) {}
                }
                function second() { if ($this->active && !$this->paused) {} }
                function third() { if ($this->active && !$this->paused) {} }
            }
            PHP,
            '<?php class Subscription { use Reminder { first as aliasName; } private bool $active; private bool $paused; }',
        ]);

        self::assertCount(1, $findings);
        self::assertSame(3, $findings[0]->value);
        self::assertSame(4, $findings[0]->line);
        self::assertStringContainsString('first() at '.$findings[0]->file.':4, 5', $findings[0]->message);
        self::assertStringNotContainsString('aliasName()', $findings[0]->message);
    }

    public function testAliasesDoNotMultiplyTheSameConditionBody(): void
    {
        self::assertSame([], $this->findings(new NoRepeatedCompoundConditions, [
            '<?php trait Conditions { function first() { if ($this->active && !$this->paused) {} } }',
            '<?php class Subscription { private bool $active; private bool $paused; use Conditions { first as second; first as third; } }',
        ]));
    }

    public function testPrecedenceAndOverridesSelectActualBodies(): void
    {
        self::assertSame([], $this->findings(new NoRepeatedCompoundConditions, [
            '<?php trait First { function run() { if ($this->active && !$this->paused) {} } } trait Second { function run() {} }',
            '<?php class Subscription { private bool $active; private bool $paused; use First, Second { Second::run insteadof First; } function next() { if ($this->active && !$this->paused) {} } function last() { if ($this->active && !$this->paused) {} } }',
        ]));
    }

    public function testPrivateRedeclarationsDoNotMergeDifferentStateSlots(): void
    {
        self::assertSame([], $this->findings(new NoRepeatedCompoundConditions, [
            '<?php class BaseState { private bool $active; private bool $paused; function first() { if ($this->active && !$this->paused) {} } }',
            '<?php class ChildState extends BaseState { private bool $active; private bool $paused; function second() { if ($this->active && !$this->paused) {} } function third() { if ($this->active && !$this->paused) {} } }',
        ]));
    }

    public function testPrivateShadowDoesNotDisableOwnRepeatedDecision(): void
    {
        $findings = $this->findings(new NoRepeatedCompoundConditions, [
            '<?php class BaseState { private bool $active; private bool $paused; function first() { if ($this->active && !$this->paused) {} } }',
            '<?php class ChildState extends BaseState { private bool $active; private bool $paused; function second() { if ($this->active && !$this->paused) {} } function third() { if ($this->active && !$this->paused) {} } function fourth() { if ($this->active && !$this->paused) {} } }',
        ]);
        self::assertCount(1, $findings);
        self::assertSame(3, $findings[0]->value);
        self::assertSame('ChildState', $findings[0]->class);
    }

    public function testHookedAndStaticStateAreNotOrdinarySnapshotReads(): void
    {
        foreach (['public bool $active { get => true; }', 'private static bool $active;'] as $property) {
            self::assertSame([], $this->findings(new NoRepeatedCompoundConditions, [
                '<?php trait Conditions { function first() { if ($this->active && !$this->paused) {} } function second() { if ($this->active && !$this->paused) {} } function third() { if ($this->active && !$this->paused) {} } }',
                '<?php class State { use Conditions; '.$property.' private bool $paused; }',
            ]));
        }
    }

    public function testOnlyConfiguredBoundaryContractsExemptForwarding(): void
    {
        $sources = [
            '<?php interface Port { function run($item); } class ParentWrapper implements Port { function __construct(private Service $next) {} function run($item) { return $this->next->save($item); } }',
            '<?php class ChildWrapper extends ParentWrapper {}',
        ];
        self::assertCount(2, $this->findings(new NoTrivialDelegatingClasses, $sources));
        self::assertSame([], $this->findings(new NoTrivialDelegatingClasses(contracts: ['Port']), $sources));
        self::assertCount(2, $this->findings(new NoTrivialDelegatingClasses(contracts: ['UnrelatedPort']), $sources));
    }

    public function testTypeDispatchAcrossTraitsAndParentMethods(): void
    {
        $rule = new NoRepeatedTypeDispatch;
        $findings = $this->findings($rule, [
            '<?php abstract class BaseDispatch { function first($item) { return $item instanceof A || $item instanceof B; } }',
            '<?php trait Dispatch { function second($item) { return match($item::class) { A::class => 1, B::class => 2 }; } }',
            '<?php class Handler extends BaseDispatch { use Dispatch { second as copy; } }',
        ]);
        self::assertCount(1, $findings);
        self::assertSame('Handler', $findings[0]->class);
        self::assertSame(2, $findings[0]->value);
        self::assertStringContainsString('second', $findings[0]->message);
        self::assertStringNotContainsString('copy', $findings[0]->message);
    }

    public function testUnqualifiedConstantsKeepTheirNamespace(): void
    {
        $rule = new NoRepeatedCompoundConditions(2);
        $first = 'function first() { if ($this->active && FLAG) {} }';
        $second = 'function second() { if ($this->active && FLAG) {} }';
        $owner = '<?php namespace App; const FLAG = false; class Owner { private bool $active; ';
        self::assertSame([], $this->findings($rule, [$owner.$first.str_replace('FLAG', '\\FLAG', $second).'}']));

        $trait = '<?php namespace Lib; const FLAG = true; trait Check { '.$first.' }';
        $consumer = $owner.'use \\Lib\\Check; '.$second.'}';
        self::assertSame([], $this->findings($rule, [$trait, $consumer]));
        self::assertCount(1, $this->findings($rule, [str_replace('FLAG)', '\\FLAG)', $trait), str_replace('FLAG)', '\\FLAG)', $consumer)]));
    }

    public function testRelativeConstantsRetainTheirLexicalOwner(): void
    {
        $parent = '<?php class BaseState { const LIMIT = 1; protected int $amount; protected bool $active; function first() { if ($this->amount === self::LIMIT && $this->active) {} } }';
        $child = '<?php class ChildState extends BaseState { const LIMIT = 2; function second() { if ($this->amount === self::LIMIT && $this->active) {} } function third() { if ($this->amount === self::LIMIT && $this->active) {} } }';
        self::assertSame([], $this->findings(new NoRepeatedCompoundConditions, [$parent, $child]));
        $lateParent = str_replace('self::LIMIT', 'static::LIMIT', $parent);
        $lateChild = str_replace('self::LIMIT', 'static::LIMIT', $child);
        self::assertCount(1, $this->findings(new NoRepeatedCompoundConditions, [$lateParent, $lateChild]));
    }

    private function findings(Check $rule, array $sources): array
    {
        $project = new ProjectFacts;
        $findings = [];
        foreach ($sources as $source) {
            $path = tempnam(sys_get_temp_dir(), 'soda-composed-');
            file_put_contents($path, $source);

            try {
                $file = (new FactCollector)->collect($path, $rule->requiredAnalyses());
                $project->add($file);
                array_push($findings, ...$rule->checkFile($file));
            } finally {
                unlink($path);
            }
        }

        return [...$findings, ...$rule->checkProject($project)];
    }
}
