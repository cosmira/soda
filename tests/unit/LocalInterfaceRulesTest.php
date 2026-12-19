<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\FactCollector;
use Cosmira\Soda\Analysis\InterfaceFacts;
use Cosmira\Soda\Analysis\ParserException;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Rules\Architecture\NoEmptyLocalInterfaces;
use Cosmira\Soda\Rules\Architecture\NoRedundantLocalInterfaces;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class LocalInterfaceRulesTest extends TestCase
{
    public function testEmptyInterfaceEvidenceAndDecorations(): void
    {
        $findings = $this->findings(new NoEmptyLocalInterfaces, ['<?php namespace App; #[Boundary] interface Marker { const LABEL = "marker"; }']);
        self::assertCount(1, $findings);
        self::assertSame('App\\Marker', $findings[0]->class);
        self::assertSame(1, $findings[0]->line);
        self::assertSame(1, $findings[0]->value);
        self::assertSame(0, $findings[0]->threshold);
    }

    public function testInheritedMethodsAcrossFilesAndAliases(): void
    {
        $source = ['<?php namespace Contracts; interface ParentContract { function run(); }', '<?php namespace App; use Contracts\\ParentContract as Base; interface Child extends Base {}'];
        self::assertSame([], $this->findings(new NoEmptyLocalInterfaces, $source));
    }

    public function testBrokenParentLinkStopsInterfaceCollection(): void
    {
        $parent = new Name('Contract');
        $parent->setAttribute('parent', 'invalid');
        $interface = new Interface_('Role', ['extends' => [$parent]]);

        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('Invalid parent');
        InterfaceFacts::collect([$interface]);
    }

    public function testMissingInterfaceNameStopsCollection(): void
    {
        $interface = new Interface_('Role');
        $interface->name = null;

        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('Missing interface name');
        InterfaceFacts::collect([$interface]);
    }

    #[TestWith(['if ($modern) { interface Role { function run(); } } else { interface ROLE {} }'])]
    #[TestWith(['interface Role { function run(); }', 'interface ROLE {}'])]
    #[TestWith(['interface ROLE {}', 'interface Role { function run(); }'])]
    public function testAlternativeInterfacesCannotProveAnEmptyInheritedContract(string ...$definitions): void
    {
        $sources = array_map(static fn (string $code): string => '<?php '.$code, $definitions);
        $sources[] = '<?php interface Worker extends Role {} function work(Worker $worker) {}';

        self::assertSame([], $this->findings(new NoEmptyLocalInterfaces, $sources));
        self::assertSame([], $this->findings(new NoRedundantLocalInterfaces, $sources));
    }

    public function testEachUnusedInterfaceDeclarationKeepsItsLocation(): void
    {
        $sources = ['<?php if ($modern) {
            interface Role { function run(); }
        } else {
            interface ROLE {}
        }', '<?php interface Role {}'];

        $findings = $this->findings(new NoRedundantLocalInterfaces, $sources);
        self::assertSame([2, 4, 1], array_column($findings, 'line'));
        self::assertSame(['Role', 'ROLE', 'Role'], array_column($findings, 'class'));
    }

    public function testEmptyMarkersCanDeclareAnExplicitProtocol(): void
    {
        $source = ['<?php interface ExternalProtocol {}'];
        self::assertCount(1, $this->findings(new NoEmptyLocalInterfaces, $source));
        self::assertSame([], $this->findings(new NoEmptyLocalInterfaces(['ExternalProtocol']), $source));
    }

    public function testSharedParentsAreCheckedIndependentlyForEachMarker(): void
    {
        $source = '<?php interface RootRole {} interface LeftRole extends RootRole {} interface RightRole extends RootRole {} interface Combined extends LeftRole, RightRole {}';

        self::assertCount(4, $this->findings(new NoEmptyLocalInterfaces, [$source]));
        self::assertSame([], $this->findings(new NoEmptyLocalInterfaces(['RootRole']), [$source]));
    }

    public function testEmptyParentCyclesDoNotProvideAContract(): void
    {
        self::assertCount(2, $this->findings(new NoEmptyLocalInterfaces, ['<?php interface A extends B {} interface B extends A {}']));
    }

    public function testImplementationAndImportDoNotConstituteConsumption(): void
    {
        $source = ['<?php namespace App; interface Work { function run(); } class Worker implements Work { function run() {} }', '<?php namespace Elsewhere; use App\\Work;'];
        self::assertCount(1, $this->findings(new NoRedundantLocalInterfaces, $source));
        self::assertSame([], $this->findings(new NoRedundantLocalInterfaces(['App\\Work']), $source));
    }

    public function testEnumImplementationDoesNotConsumeAnImportedContract(): void
    {
        $sources = [
            '<?php namespace App; interface State { function key(): string; }',
            '<?php namespace Domain; use App\\State as Status; enum Phase implements Status { case Ready; public function key(): string { return $this->name; } }',
        ];

        self::assertSame(['App\\State'], array_column($this->findings(new NoRedundantLocalInterfaces, $sources), 'class'));
        $sources[] = '<?php enum View: string { case Text = "text"; public function show(\\App\\State $state): void {} }';
        self::assertSame([], $this->findings(new NoRedundantLocalInterfaces, $sources));
    }

    public function testLocalAbsenceDoesNotJustifyDeletingAnExportedContract(): void
    {
        $source = ['<?php namespace Package; interface Printer { function print(string $message): void; }'];
        $findings = $this->findings(new NoRedundantLocalInterfaces, $source);
        self::assertCount(1, $findings);
        self::assertStringContainsString('in the analyzed project', $findings[0]->message);
        self::assertStringContainsString('Declare external consumers in contracts', $findings[0]->message);
        self::assertStringContainsString('remove it only if it has no consumers', $findings[0]->message);
        self::assertSame([], $this->findings(new NoRedundantLocalInterfaces(['Package\\Printer']), $source));
    }

    public function testParameterAndRegistrationAreConsumersAcrossFiles(): void
    {
        $declaration = '<?php namespace App; interface Work { function run(); }';
        foreach (['function execute(Contract $work) {}', 'register(Contract::class);'] as $consumer) {
            self::assertSame([], $this->findings(new NoRedundantLocalInterfaces, [$declaration, '<?php namespace Other; use App\\Work as Contract; '.$consumer]));
        }
    }

    public function testSelfReferencesAndUnusedContractCyclesDoNotInventConsumers(): void
    {
        self::assertCount(1, $this->findings(new NoRedundantLocalInterfaces, ['<?php interface Node { function next(): Node; }']));
        $source = '<?php interface A { function next(): B; } interface B { function next(): A; }';
        self::assertCount(2, $this->findings(new NoRedundantLocalInterfaces, [$source]));
        self::assertSame([], $this->findings(new NoRedundantLocalInterfaces, [$source.' function consume(A $input) {}']));
        self::assertSame([], $this->findings(new NoRedundantLocalInterfaces(['A']), [$source]));
    }

    public function testOnlyConsumedChildrenMakeParentContractsUseful(): void
    {
        $source = '<?php interface Base { function run(); } interface Child extends Base {}';
        self::assertCount(2, $this->findings(new NoRedundantLocalInterfaces, [$source]));
        self::assertSame([], $this->findings(new NoRedundantLocalInterfaces, [$source.' function consume(Child $input) {}']));
    }

    public function testQualifiedPhpDocDeclarationConsumesInterfaceAcrossFiles(): void
    {
        $declaration = '<?php namespace App; interface Signer { function sign(); }';
        foreach ([
            '/** @var \\App\\Signer|null */ private $signer;',
            '/** @param \\App\\Signer $signer */ function useSigner($signer) {}',
            "/**\r * @return \\App\\Signer\r */ function signer() {}",
            '/** @return \\App\\Signer */ function signer() {}',
        ] as $member) {
            self::assertSame([], $this->findings(new NoRedundantLocalInterfaces, [$declaration, '<?php class Consumer { '.$member.' }']));
        }
    }

    #[TestWith(['@property list<Подпись> $items', 0])]
    #[TestWith(['@method Подпись получить()', 0])]
    #[TestWith(['@template Тип of Подпись', 0])]
    #[TestWith(['@property ПодписьДругая $item', 1])]
    #[TestWith(["@template Подпись\n * @property Подпись \$item", 1])]
    public function testGroupedPhpDocAlias(string $tags, int $expected): void
    {
        $declaration = '<?php namespace App; interface Signer { function sign(); }';
        $consumer = '<?php namespace Client; use App\{Signer as Подпись}; /** '.$tags.' */ class Consumer {}';
        self::assertCount($expected, $this->findings(new NoRedundantLocalInterfaces, [$declaration, $consumer]));
    }

    public function testProseAndDisconnectedPhpDocCycleDoNotInventConsumers(): void
    {
        $declaration = '<?php namespace App; interface Signer { function sign(); }';
        self::assertCount(1, $this->findings(new NoRedundantLocalInterfaces, [$declaration, '<?php /** Describes \\App\\Signer for readers. */ class Consumer {}']));
        $cycle = '<?php namespace App; interface Signer { /** @return \\App\\Signer */ function next(); }';
        self::assertCount(1, $this->findings(new NoRedundantLocalInterfaces, [$cycle]));
        self::assertSame([], $this->findings(new NoRedundantLocalInterfaces, [$cycle.' function useSigner(Signer $signer) {}']));
    }

    public function testTemplateBoundIsATypeReferenceButNotAnIndependentInterfaceConsumer(): void
    {
        $contract = '<?php namespace App; interface Abilities { function can(); }';
        self::assertSame([], $this->findings(new NoRedundantLocalInterfaces, [$contract, '<?php /** @template TToken of \\App\\Abilities */ trait Tokens {}']));
        self::assertCount(1, $this->findings(new NoRedundantLocalInterfaces, ['<?php namespace App; /** @template T of \\App\\Recursive */ interface Recursive {}']));
        self::assertCount(1, $this->findings(new NoRedundantLocalInterfaces, [$contract, '<?php /** @template T Documents \\App\\Abilities */ trait Tokens {}']));
    }

    public function testGenericParentArgumentsFollowTheChildInterface(): void
    {
        $source = '<?php interface Entry { function read(); }
            /** @extends Collection<Entry> */ interface Entries extends Collection {}';
        self::assertCount(2, $this->findings(new NoRedundantLocalInterfaces, [$source]));
        self::assertSame([], $this->findings(new NoRedundantLocalInterfaces, [$source.' function consume(Entries $items) {}']));
    }

    #[TestWith([20, 1])]
    #[TestWith([1600, 100])]
    public function testRegexExhaustionCannotDiscardAnInterfaceReference(int $limit, int $depth): void
    {
        $type = str_repeat('array<', $depth).'Contract'.str_repeat('>', $depth);
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse('<?php /** @return '.$type.' */ function items() {}');
        self::assertNotNull($nodes);
        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('Cannot parse PHPDoc');
        $previous = ini_set('pcre.backtrack_limit', (string) $limit);

        try {
            InterfaceFacts::collect($nodes);
        } finally {
            ini_set('pcre.backtrack_limit', $previous);
        }
    }

    private function findings(Check $rule, array $sources): array
    {
        $project = new ProjectFacts;
        foreach ($sources as $source) {
            $path = tempnam(sys_get_temp_dir(), 'soda-interface-');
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
