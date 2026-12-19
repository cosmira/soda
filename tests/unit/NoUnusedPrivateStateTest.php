<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\FactCollector;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Usage\NoUnusedPrivateState;
use Cosmira\Soda\Support\ConfigException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NoUnusedPrivateStateTest extends TestCase
{
    #[TestWith(['return $this::TOKEN;', 2])]
    #[TestWith(['$alias = $this; return $alias::$shared;', 2])]
    #[TestWith(['return $peer::TOKEN + $peer::$shared;', 1])]
    #[TestWith(['return (new self)::TOKEN;', 2])]
    #[TestWith(['return self::make()::$shared;', 2])]
    #[TestWith(['return $peer::make()->value;', 2])]
    #[TestWith(['return (new $peer)->value;', 2])]
    #[TestWith(['$peer::$shared = 3;', 3])]
    #[TestWith(['return $other::TOKEN + $other::$shared;', 3])]
    #[TestWith(['$peer = $other; return $peer::TOKEN;', 3])]
    public function testObjectClassReferences(string $body, int $count): void
    {
        $source = '<?php class Owner {
            private const TOKEN = 1;
            private static $shared = 2;
            private $value = 3;
            static function make(): self { return new self; }
            function run(self $peer, Other $other) { '.$body.' }
        }';

        self::assertCount($count, $this->findings([$source]));
    }

    #[TestWith(['[$this->value] = $items;', 1])]
    #[TestWith(['list($this->value) = $items;', 1])]
    #[TestWith(['[[$this->value[]]] = $items;', 1])]
    #[TestWith(['foreach ($items as $this->value) {}', 1])]
    #[TestWith(['foreach ($items as $this->value => $item) {}', 1])]
    #[TestWith(['foreach ($items as [$this->value]) {}', 1])]
    #[TestWith(['foreach ($this->value as $item) {}', 0])]
    #[TestWith(['[$this->value => $item] = $items;', 0])]
    #[TestWith(['[$items[$this->value]] = $items;', 0])]
    #[TestWith(['[$item] = [$this->value];', 0])]
    #[TestWith(['foreach ($items as $this->value) { echo $this->value; }', 0])]
    public function testLoopAndDestructuringTargets(string $body, int $count): void
    {
        $source = '<?php class Record { private $value; function run($items) { '.$body.' } }';

        self::assertCount($count, $this->findings([$source]));
    }

    #[TestWith(['$this->{"used"}', 'private $used, $unused;'])]
    #[TestWith(['$this?->{"used"}', 'private $used, $unused;'])]
    #[TestWith(['self::${"used"}', 'private static $used, $unused;'])]
    #[TestWith(['self::{"used"}', 'private const used = 1, unused = 2;'])]
    #[TestWith(['$this->{"*"} ?? null', 'private $unused;'])]
    #[TestWith(['$this->{$key}', 'private $used; private static $unused;'])]
    #[TestWith(['self::${$key}', 'private static $used; private $unused;'])]
    public function testMemberReadsProtectOnlyMatchingSlots(string $read, string $members): void
    {
        $hits = $this->findings(['<?php class Owner { '.$members.' function run($key) { return '.$read.'; } }']);
        self::assertCount(1, $hits);
        self::assertStringContainsString(' unused is never read', $hits[0]->message);
    }

    public function testMissingNestedTraitLimitsTheClaim(): void
    {
        $hits = $this->findings(['<?php trait A { use Missing; } class Owner { use A; private $number; }']);

        self::assertCount(1, $hits);
        self::assertStringContainsString('unresolved traits before removal: Missing', $hits[0]->message);
    }

    public function testComposerTraitsSupplyReadsWithoutExpandingTheScan(): void
    {
        $root = sys_get_temp_dir().'/soda-traits-'.bin2hex(random_bytes(6));
        mkdir($root);
        $files = [
            'composer.json' => json_encode(['autoload' => ['psr-4' => ['App\\' => '', 'Extra\\' => '']]], JSON_THROW_ON_ERROR),
            'Owner.php'     => '<?php namespace App; class Owner { use Bounds, \Extra\Reads; private $min, $max, $unused; }',
            'Bounds.php'    => '<?php namespace App; trait Bounds { use Reads; private $external; }',
            'Reads.php'     => '<?php namespace App; throw new \Exception; trait Reads { function min() { return $this->min; } } namespace Extra; trait Reads { function max() { return $this->max; } }',
        ];

        try {
            foreach ($files as $name => $source) {
                file_put_contents($root.'/'.$name, $source);
            }

            $hits = (new Runner)->check([$root.'/Owner.php'], [new NoUnusedPrivateState])->violations;
            self::assertCount(1, $hits);
            self::assertStringContainsString('property unused', $hits->first()->message);

            file_put_contents($root.'/Reads.php', '<?php trait {');
            $this->expectException(ConfigException::class);
            $this->expectExceptionMessage('Reads.php');
            (new Runner)->check([$root.'/Owner.php'], [new NoUnusedPrivateState]);
        } finally {
            foreach (array_keys($files) as $name) {
                unlink($root.'/'.$name);
            }
            rmdir($root);
        }
    }

    public function testTraitReadsOnlyProtectThePromotedFieldsTheyUse(): void
    {
        $findings = $this->findings([
            '<?php trait Bounds { function fits($n) { return $n >= $this->min && $n <= $this->max; } }',
            '<?php class RangeCheck { use Bounds; function __construct(private int $min, private int $max, private int $unused) {} }',
        ]);

        self::assertCount(1, $findings);
        self::assertStringContainsString('property unused', $findings[0]->message);
    }

    public function testWritesAndDecorativeConstantsDoNotCountAsReads(): void
    {
        $findings = $this->findings(['<?php class Worker {
            private const MARKER = 1;
            private int $count;
            function __construct(private string $unused) { $this->count = 0; }
            function reset() { $this->count = 0; }
        }']);
        self::assertCount(3, $findings);
        self::assertSame([3, 4, 2], array_column($findings, 'line'));
        self::assertSame('Worker', $findings[0]->class);
        self::assertSame(1, $findings[0]->value);
        self::assertSame(0, $findings[0]->threshold);
    }

    public function testReadsAndPublicTransportStateAreAccepted(): void
    {
        self::assertSame([], $this->findings(['<?php class Counter {
            private const START = 1;
            private int $value;
            public string $label;
            function __construct() { $this->value = self::START; }
            function next() { return ++$this->value; }
        }']));
    }

    public function testMethodMetadataAndDefaultsReadConstants(): void
    {
        $findings = $this->findings(['<?php class Worker {
            private const LIMIT = 10;
            private const LABEL = "worker";
            private const DEAD = 0;
            #[Label(self::LABEL)]
            function run(int $limit = self::LIMIT) {}
        }']);

        self::assertSame([4], array_column($findings, 'line'));
    }

    public function testOnlyFactoriesReturningTheOwnerEstablishReceivers(): void
    {
        $findings = $this->findings(['<?php namespace App; class Store {
            private array $items;
            private int $unused;
            static function instance(): Store { return new self; }
            static function other(): Other { return new Other; }
            static function has($key, $factory) {
                $store = self::instance();
                $other = self::$factory();
                return isset($store->items[$key]) && self::other()->unused && $other->unused;
            }
        }']);

        self::assertSame([3], array_column($findings, 'line'));
    }

    #[TestWith(['?self'])]
    #[TestWith(['self|null'])]
    #[TestWith(['null|Owner'])]
    public function testNullableOwnerReadsThroughParametersAndFactories(string $type): void
    {
        self::assertSame([], $this->findings(['<?php class Owner {
            private int $id, $value;
            static function find(): '.$type.' { return new self; }
            function read('.$type.' $other) { return [$other?->id, self::find()?->value]; }
        }']));
    }

    #[TestWith(['Owner&Tagged', '$other->id'])]
    #[TestWith(['(Owner&Tagged)|null', '$other?->id'])]
    #[TestWith(['(Owner&Tagged)|(Owner&Audited)', '$other->id'])]
    public function testIntersectionsCanProveTheOwnersPrivateStateIsRead(string $type, string $read): void
    {
        self::assertSame([], $this->findings(['<?php
            interface Tagged {}
            interface Audited {}
            class Owner implements Tagged, Audited {
                private int $id = 1;
                function read('.$type.' $other) { return '.$read.'; }
            }
        ']));
    }

    public function testAnUnrelatedUnionAlternativeDoesNotProveAPrivateRead(): void
    {
        $findings = $this->findings(['<?php
            interface Tagged {}
            class Other { public int $id = 2; }
            class Owner implements Tagged {
                private int $id = 1;
                function read((Owner&Tagged)|Other $other) {
                    return $other instanceof Other ? $other->id : 0;
                }
            }
        ']);

        self::assertSame(['Owner'], array_column($findings, 'class'));
    }

    public function testCloningPreservesTheIdentityOfTheReceiver(): void
    {
        $findings = $this->findings([<<<'PHP'
            <?php
            class Foreign
            {
                public int $unused = 3;
            }

            class Owner
            {
                private int $stored = 1;
                private int $direct = 2;
                private int $unused = 3;

                function read(Foreign $other): array
                {
                    $copy = clone $this;

                    return [$copy->stored, (clone $this)->direct, (clone $other)->unused];
                }
            }
            PHP]);

        self::assertSame([11], array_column($findings, 'line'));
    }

    public function testConditionalDeclarationsDoNotProveUnusedFields(): void
    {
        $first = '<?php if ($flag) { class Record { private int $id; function id() { return $this->id; } } }';
        $second = '<?php if (!$flag) { class Record { private int $other; function other() { return $this->other; } } }';
        self::assertSame([], $this->findings([$first, $second]));
        self::assertSame([], $this->findings([$second, $first]));
        self::assertSame([], $this->findings([$first.' ?>'.$second]));
        $hits = $this->findings([$first, $second, '<?php class Other { private int $unused; }']);
        self::assertSame(['Other'], array_column($hits, 'class'));
    }

    public function testTraitAndOwnerReadsResolveAcrossFiles(): void
    {
        self::assertSame([], $this->findings([
            '<?php namespace App; trait Values { private int $stored; function value() { return $this->value; } }',
            '<?php namespace App; class Record { use Values; private int $value; function stored() { return $this->stored; } }',
        ]));
    }

    public function testUnusedTraitStateReportsItsDeclarationAndOwner(): void
    {
        $findings = $this->findings(['<?php trait State { private int $unused; }', '<?php class Owner { use State; }']);
        self::assertCount(1, $findings);
        self::assertSame('Owner', $findings[0]->class);
        self::assertSame(1, $findings[0]->line);
    }

    public function testUnrelatedNestedClassCannotReadOuterPrivateState(): void
    {
        $findings = $this->findings(['<?php class Outer { private int $value; function nested() { return new class { function read() { return $this->value; } }; } }']);
        self::assertCount(1, $findings);
        self::assertSame('Outer', $findings[0]->class);
    }

    public function testUnrelatedReceiverDoesNotProtectDecorativeState(): void
    {
        self::assertCount(1, $this->findings(['<?php class Owner { private int $value; function inspect(Foreign $other) { $alias = $copy = $other; return $alias->value; } }']));
        self::assertCount(1, $this->findings(['<?php class Owner { private int $value; function inspect(Foreign $other) { return $other->value; } }']));
        self::assertCount(1, $this->findings(['<?php class Owner { private static int $value; function inspect() { return Foreign::$value; } }']));
        self::assertSame([], $this->findings(['<?php class Owner { private int $value; function inspect(self $other) { return $other->value; } }']));
        self::assertSame([], $this->findings(['<?php class Owner { private int $value; function inspect() { $alias = $this; return $alias->value; } }']));
    }

    public function testArrayCastReadsOnlyInstanceStateOfTheKnownOwner(): void
    {
        $findings = $this->findings(['<?php class Owner {
            private int $value = 1;
            private static int $shared = 2;
            private const UNUSED = 3;
            function inspect(self $peer) { return (array) $peer; }
        }']);

        self::assertCount(2, $findings);
        self::assertStringContainsString('static property shared', $findings[0]->message);
        self::assertStringContainsString('constant UNUSED', $findings[1]->message);
    }

    public function testReceiverAliasesRespectOverwritesAndClosureCapture(): void
    {
        self::assertCount(1, $this->findings(['<?php class Owner { private int $value; function inspect(Foreign $other) { $alias = $this; $alias = $other; return $alias->value; } }']));
        self::assertSame([], $this->findings(['<?php class Owner { private int $value; function inspect() { $alias = $this; return function() use($alias) { return $alias->value; }; } }']));
        self::assertCount(1, $this->findings(['<?php class Owner { private int $value; function inspect() { $alias = $this; return function($alias) { return $alias->value; }; } }']));
    }

    public function testConditionalAliasesAndRightHandReadsRetainUsedState(): void
    {
        foreach ([
            '$alias = $copy = $this; return $alias->value;',
            'if (ready()) { $alias = $this; } return $alias->value;',
            '$alias = $this; $alias = $alias->value; return $alias;',
        ] as $body) {
            self::assertSame([], $this->findings(['<?php class Owner { private int $value; function inspect() { '.$body.' } }']));
        }
    }

    public function testArrayElementWritesDoNotInventAReadButIndicesCanReadState(): void
    {
        foreach (['$this->items[] = 1;', '$this->items[0][1] = 1;'] as $body) {
            self::assertCount(1, $this->findings(['<?php class Owner { private array $items = []; function fill() { '.$body.' } }']));
        }
        $findings = $this->findings(['<?php class Owner { private array $items = []; private int $index = 0; function fill() { $this->items[$this->index] = 1; } }']);
        self::assertCount(1, $findings);
        self::assertStringContainsString('property items', $findings[0]->message);
    }

    public function testDiscardedTraitReadersDoNotProtectUnusedPrivateState(): void
    {
        $trait = '<?php trait State { private int $value; function read() { return $this->value; } }';
        self::assertCount(1, $this->findings([$trait, '<?php class Owner { use State; function read() { return 1; } }']));
        self::assertSame([], $this->findings([$trait, '<?php class Owner { use State { read as originalRead; } function read() { return 1; } }']));
        self::assertCount(1, $this->findings([$trait, '<?php trait ConstantValue { function read() { return 1; } } class Owner { use State, ConstantValue { ConstantValue::read insteadof State; } }']));
    }

    public function testParentReadsDoNotProtectShadowedChildPrivateFields(): void
    {
        $findings = $this->findings(['<?php class ParentState { private int $value; function read() { return $this->value; } } class ChildState extends ParentState { private int $value; }']);
        self::assertCount(1, $findings);
        self::assertSame('ChildState', $findings[0]->class);
    }

    #[DataProvider('releases')]
    public function testReleasingRetainedStateCountsAsUse(string $body, int $count): void
    {
        $findings = $this->findings(['<?php class Owner { private $held; private static $shared; function release($name, Foreign $other) { '.$body.' } }']);
        self::assertCount($count, $findings);
    }

    public static function releases(): iterable
    {
        yield 'instance release' => ['$this->held = acquire(); $this->held = null;', 1];
        yield 'static release' => ['self::$shared = acquire(); self::$shared = null;', 1];
        yield 'late static release' => ['static::$shared = acquire(); static::$shared = NULL;', 1];
        yield 'known receiver alias releases a value' => ['$this->held = acquire(); $alias = $this; $alias->held = null;', 1];
        yield 'dynamic release can select an instance slot' => ['$this->held = acquire(); self::$shared = acquire(); $this->{$name} = null; self::$shared = null;', 0];
        yield 'clearing an array element releases its retained value' => ['$this->held = [acquire()]; $this->held[0] = null;', 1];
        yield 'ordinary scalar writes stay detectable' => ['$this->held = 0; self::$shared = 0;', 2];
        yield 'foreign release does not consume this state' => ['$other->held = null; Foreign::$shared = null;', 2];
        yield 'overwritten alias is no longer this owner' => ['$alias = $this; $alias = $other; $alias->held = null;', 2];
        yield 'nested class releases its own storage' => ['$nested = new class { function release() { $this->held = null; self::$shared = null; } };', 2];
    }

    public function testTraitReleaseUsesOnlyTheSelectedMethodBodyInEitherFileOrder(): void
    {
        $trait = '<?php trait Holding { private $value; function retain() { $this->value = acquire(); } function release() { $this->value = null; } }';
        $owner = '<?php class Owner { use Holding; }';
        foreach ([[$trait, $owner], [$owner, $trait]] as $sources) {
            self::assertSame([], $this->findings($sources));
        }
        self::assertCount(1, $this->findings([$trait, '<?php class Owner { use Holding; function release() {} }']));
    }

    public function testStandardRunnerRetainsStorageReleasedByAShutdownCallback(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-state-release-');
        self::assertIsString($path);
        file_put_contents($path, <<<'PHP'
<?php
class Reserve {
    private static ?string $buffer = null;
    private int $unused = 0;
    public function prepare() {
        static::$buffer = str_repeat('x', 32768);
        register_shutdown_function(function () {
            static::$buffer = null;
            emitFailure();
        });
        $this->unused = 1;
    }
}
PHP);

        try {
            $result = (new Runner)->check([$path], RuleCatalog::standard());
            $findings = $result->violations->filter(static fn ($row): bool => $row->rule === 'no_unused_private_state')->values();
            self::assertCount(1, $findings);
            self::assertSame($path, $findings[0]->file);
            self::assertSame('Reserve', $findings[0]->class);
            self::assertSame(4, $findings[0]->line);
            self::assertStringContainsString('property unused', $findings[0]->message);
        } finally {
            unlink($path);
        }
    }

    private function findings(array $sources): array
    {
        $rule = new NoUnusedPrivateState;
        $project = new ProjectFacts;
        foreach ($sources as $source) {
            $path = tempnam(sys_get_temp_dir(), 'soda-state-');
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
