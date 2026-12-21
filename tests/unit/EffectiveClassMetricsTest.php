<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\Composition\ComposedClassMetrics;
use Cosmira\Soda\Analysis\FactCollector;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Rules\Structure\MaxEffectiveClassLength;
use Cosmira\Soda\Rules\Structure\MaxEffectiveMethodsPerClass;
use Cosmira\Soda\Rules\Structure\MaxPublicMethods;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class EffectiveClassMetricsTest extends TestCase
{
    public function testClassBodiesCountOverridesAndLeaveOtherClassesComposed(): void
    {
        $project = $this->project([
            '<?php trait Logs { function read() {} function write() {} }',
            '<?php class Base { function find() {} }',
            '<?php class Record extends Base {
                use Logs { write as log; }
                function read() {}
                function save() {}
            }',
            '<?php class Child extends Record { use Logs; function search() {} }',
        ]);
        $record = array_keys($project->files)[2];
        $project->resolveClasses([$record]);

        $public = collect([...(new MaxPublicMethods(1))->checkProject($project)])->pluck('value', 'class');
        self::assertSame(['Logs' => 2, 'Record' => 2, 'Child' => 6], $public->all());
        $methods = collect([...(new MaxEffectiveMethodsPerClass(1))->checkProject($project)])->keyBy('class');
        self::assertSame(['Record' => 2, 'Child' => 3], $methods->pluck('value', 'class')->all());
        self::assertStringContainsString('class body', $methods['Record']->message);
        $lines = collect([...(new MaxEffectiveClassLength(1))->checkProject($project)])->keyBy('class');
        self::assertSame(['Record' => 5, 'Child' => 2], $lines->pluck('value', 'class')->all());
        self::assertStringContainsString('class body', $lines['Record']->message);
    }

    public function testBothBranchesCanAliasTheSameTraitMethod(): void
    {
        $project = $this->project([
            '<?php trait Shared { function run() {} }',
            '<?php trait Left { use Shared { run as start; } }',
            '<?php trait Right { use Shared { run as finish; } }',
            '<?php class Workflow { use Left, Right; }',
        ]);

        self::assertSame([], iterator_to_array((new MaxEffectiveMethodsPerClass(3))->checkProject($project)));
        self::assertCount(1, iterator_to_array((new MaxEffectiveMethodsPerClass(2))->checkProject($project)));
    }

    public function testMovingMethodsToTraitsDoesNotReduceEffectiveCount(): void
    {
        $project = $this->project([
            '<?php namespace App; trait Steps { function first() {} private function second() {} }',
            '<?php namespace App; class Workflow { use Steps; function third() {} }',
        ]);
        self::assertSame([], iterator_to_array((new MaxEffectiveMethodsPerClass(3))->checkProject($project)));
        $findings = iterator_to_array((new MaxEffectiveMethodsPerClass(2))->checkProject($project));
        self::assertCount(1, $findings);
        self::assertSame('App\\Workflow', $findings[0]->class);
        self::assertSame(3, $findings[0]->value);
        self::assertSame(2, $findings[0]->threshold);
        self::assertSame(1, $findings[0]->line);
    }

    public function testDiamondsAliasesAndOverrides(): void
    {
        $project = $this->project([
            '<?php trait Shared { function run() {} }',
            '<?php trait Left { use Shared; } trait Right { use Shared; }',
            '<?php class Workflow { use Left, Right { Left::run insteadof Right; Left::run as private alias; } function run() {} }',
        ]);
        $metrics = (new ComposedClassMetrics)->collect($project);
        self::assertCount(1, $metrics);
        self::assertSame(2, $metrics[0]['methods']);
        self::assertSame(4, $metrics[0]['loc']);
        $findings = iterator_to_array((new MaxEffectiveClassLength(3))->checkProject($project));
        self::assertCount(1, $findings);
        self::assertSame(4, $findings[0]->value);
        self::assertSame(3, $findings[0]->threshold);
        self::assertSame([], iterator_to_array((new MaxEffectiveClassLength(4))->checkProject($project)));
    }

    public function testAbstractRequirementsDoNotCountAsImplementedMethods(): void
    {
        $project = $this->project(['<?php trait Contract { abstract public function run(); } abstract class Workflow { use Contract; }']);
        $metrics = (new ComposedClassMetrics)->collect($project);
        self::assertSame(0, $metrics[0]['methods']);
    }

    #[TestWith(['Requirement::execute as alternative;', 1])]
    #[TestWith(['Requirement::execute insteadof Implementation;', 0])]
    #[TestWith(['Requirement::execute insteadof Implementation; Implementation::execute as alternative;', 1])]
    public function testEffectiveCountUsesTheSelectedTraitImplementation(string $adaptation, int $methods): void
    {
        $project = $this->project([
            '<?php trait Requirement { abstract public function execute(): void; }',
            '<?php trait Implementation { public function execute(): void {} }',
            '<?php abstract class Workflow { use Requirement, Implementation { '.$adaptation.' } }',
        ]);

        $metrics = (new ComposedClassMetrics)->collect($project);
        self::assertSame($methods, $metrics[0]['methods']);
        self::assertSame(3, $metrics[0]['loc']);
        self::assertSame([], [...(new MaxEffectiveMethodsPerClass(1))->checkProject($project)]);
    }

    public function testImportedTraitContributesItsMethodsAndSource(): void
    {
        $project = $this->project([
            '<?php namespace Vendor; trait Steps { private int $id; function run() {} }',
            '<?php namespace App; use Vendor\Steps as Stages; class Workflow { use Stages; }',
        ]);
        $project->resolveClasses();
        $workflow = array_values($project->files)[1]['classes']['App\Workflow'];
        self::assertSame(1, $workflow['public_methods']);
        self::assertSame(1, $workflow['properties']);

        $metrics = (new ComposedClassMetrics)->collect($project);
        self::assertSame(1, $metrics[0]['methods']);
        self::assertSame(2, $metrics[0]['loc']);
    }

    public function testAbstractOverrideKeepsOnlyTheConcreteAlias(): void
    {
        $project = $this->project([
            '<?php trait Steps { function run() {} }',
            '<?php abstract class Workflow { use Steps { run as other; } abstract public function RUN(); }',
        ]);
        $metrics = (new ComposedClassMetrics)->collect($project);
        self::assertSame(1, $metrics[0]['methods']);
        self::assertSame(2, $metrics[0]['loc']);
    }

    public function testTypeAndMethodIdentityIgnoreCaseWhilePropertyNamesKeepIt(): void
    {
        $project = $this->project([
            '<?php interface Root {} interface Branch extends ROOT {}',
            '<?php trait Steps { public $id; function run() {} function save() {} }',
            '<?php class Base implements branch { public $ID; function stop() {} function start() {} }',
            '<?php class Job extends BASE implements root { use steps { RUN as private; } function STOP() {} }',
        ]);
        $project->resolveClasses();
        $job = array_values($project->files)[3]['classes']['Job'];
        self::assertSame(3, $job['public_methods']);
        self::assertSame(2, $job['properties']);
        self::assertSame(2, $job['interfaces']);
    }

    public function testClassVisibilityWinsOverTraitMethodsAndAliases(): void
    {
        $project = $this->project([
            '<?php trait Steps { function run() {} function save() {} }',
            '<?php class Job { use Steps { run as start; } private function RUN() {} protected function START() {} }',
        ]);
        $project->resolveClasses();
        $job = array_values($project->files)[1]['classes']['Job'];
        self::assertSame(1, $job['public_methods']);
    }

    public function testAliasesKeepTheVisibilityOfTheirSourceBeforePrecedence(): void
    {
        $project = $this->project([
            '<?php trait Local { private function run() {} }',
            '<?php trait Remote { public function run() {} }',
            '<?php class Job { use Local, Remote {
                Local::run insteadof Remote;
                Local::run as localRun;
                Remote::run as remoteRun;
            } }',
        ]);
        $project->resolveClasses();
        $job = array_values($project->files)[2]['classes']['Job'];
        self::assertSame(1, $job['public_methods']);
    }

    public function testExplicitVisibilityCanPromoteAProtectedMethodWithoutRenamingIt(): void
    {
        $project = $this->project([
            '<?php trait Steps { protected function run() {} }',
            '<?php class Job { use Steps { run as public; } }',
        ]);
        $project->resolveClasses();
        $job = array_values($project->files)[1]['classes']['Job'];
        self::assertSame(1, $job['public_methods']);
    }

    public function testDisabledThresholdIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new MaxEffectiveClassLength(0);
    }

    private function project(array $sources): ProjectFacts
    {
        $project = new ProjectFacts;
        foreach ($sources as $source) {
            $path = tempnam(sys_get_temp_dir(), 'soda-effective-');
            file_put_contents($path, $source);

            try {
                $project->add((new FactCollector)->collect($path, ['structure']));
            } finally {
                unlink($path);
            }
        }

        return $project;
    }
}
