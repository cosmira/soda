<?php

declare(strict_types=1);

namespace Cosmira\Soda\Verification;

use Cosmira\Soda\Analysis\FactCollector;
use Cosmira\Soda\Analysis\InheritedParameterContracts;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Analyzer;
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Design\RepeatedOwnerConcern;
use Cosmira\Soda\Rules\Design\ScatteredOwnerConcern;
use Cosmira\Soda\Rules\Naming\AvoidRedundantNaming;
use Cosmira\Soda\Rules\Structure\MaxArguments;
use Cosmira\Soda\Rules\Structure\MaxEffectiveMethodsPerClass;
use Cosmira\Soda\Rules\Usage\NoUnusedMethods;
use Cosmira\Soda\Rules\Usage\NoUnusedParameters;
use Cosmira\Soda\Rules\Usage\NoUnusedPrivateState;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[Group('verification')]
#[Group('performance')]
final class QualityPipelinePerformanceTest extends TestCase
{
    #[RunInSeparateProcess]
    public function testIndependentOverridesOnlySearchTheirOwnHierarchy(): void
    {
        $source = '<?php ';
        for ($i = 0; $i < 1000; $i++) {
            $body = $i % 2 === 0 ? '' : 'echo $input;';
            $source .= "class Base$i { function run(\$input = null) {} }
                class Child$i extends Base$i { function run(\$input = null) { $body } }";
        }

        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse($source);
        $types = InheritedParameterContracts::collect($nodes);
        $start = hrtime(true);
        $contracts = new InheritedParameterContracts($types);
        for ($i = 0; $i < 1000; $i++) {
            self::assertSame($i % 2 === 1, $contracts->isUsedByOverride("Base$i", 'run', 0));
        }

        self::assertLessThan(0.3, (hrtime(true) - $start) / 1e9);
    }

    #[RunInSeparateProcess]
    public function testIndependentOwnerMethodsDoNotRescanTheClassForEachGroup(): void
    {
        $source = '<?php class Owner {';
        for ($i = 0; $i < 8000; $i++) {
            $source .= "function task$i() {} ";
        }
        $source .= 'private bool $archived = false;
            function archive() { $this->archived = true; }
            function unrelated() {}
            function restore() { $this->archived = false; }
            function active() { return ! $this->archived; }
        }';
        $file = tempnam(sys_get_temp_dir(), 'soda-owner-');

        try {
            file_put_contents($file, $source);
            $project = new ProjectFacts;
            $project->add((new FactCollector)->collect($file, ['ownerDesign']));
            $start = hrtime(true);
            self::assertSame([], iterator_to_array((new RepeatedOwnerConcern)->checkProject($project)));
            $hits = iterator_to_array((new ScatteredOwnerConcern)->checkProject($project));
            self::assertCount(1, $hits);
            self::assertSame(3, $hits[0]->value);
            self::assertLessThan(0.3, (hrtime(true) - $start) / 1e9);
        } finally {
            unlink($file);
        }
    }

    #[TestWith(['interface'])]
    #[TestWith(['trait'])]
    public function testSharedAncestorsAreNotExpandedOncePerPath(string $kind): void
    {
        $interface = $kind === 'interface';
        $source = $interface
            ? '<?php interface Root { function clearPost($required, $other); }'
            : '<?php trait Root { abstract public function clearPost($required, $other); private int $unused; public function run() {} }';
        $parents = 'Root';
        for ($i = 0; $i < 15; $i++) {
            $edges = $interface ? "extends $parents {}" : "{ use $parents; }";
            $source .= " $kind L$i $edges $kind R$i $edges";
            $parents = "L$i, R$i";
        }
        $source .= ' class PostCollection '.($interface ? "implements $parents {" : "{ use $parents;")
            .' public function clearPost($required, $other, $extra = null) {} public function addPost() {} }';

        $file = tempnam(sys_get_temp_dir(), 'soda-ancestors-');

        try {
            file_put_contents($file, $source);
            $rules = [new NoUnusedParameters, new MaxArguments(1), new AvoidRedundantNaming, new MaxEffectiveMethodsPerClass(2), new NoUnusedPrivateState];
            $start = hrtime(true);
            $hits = (new Runner)->check([$file], $rules)->violations;
            $seconds = (hrtime(true) - $start) / 1e9;

            self::assertCount($interface ? 3 : 5, $hits);
            $byRule = $hits->keyBy('rule');
            self::assertStringContainsString('$extra', $byRule['no_unused_parameters']->message);
            self::assertSame(3, $byRule['max_arguments']->value);
            self::assertSame('addPost', $byRule['avoid_redundant_naming']->method);
            if (! $interface) {
                self::assertSame(3, $byRule['max_effective_methods_per_class']->value);
                self::assertStringContainsString('unused', $byRule['no_unused_private_state']->message);
            }
            self::assertLessThan(1.0, $seconds);
        } finally {
            unlink($file);
        }
    }

    #[RunInSeparateProcess]
    #[TestWith([false])]
    #[TestWith([true])]
    public function testLargeProjectStaysWithinTimeAndMemoryBudgets(bool $standard): void
    {
        $project = sys_get_temp_dir().'/soda-performance-'.uniqid();
        mkdir($project, 0700, true);
        $config = $project.'/soda.php';
        $rules = $standard ? '\\Cosmira\\Soda\\Config\\RuleCatalog::standard()' : '[]';
        file_put_contents($config, "<?php\nreturn \\Cosmira\\Soda\\Config\\Soda::configure()->with(".$rules.");\n");

        $files = $this->createProjectFiles($project, 300);
        $memoryBefore = memory_get_usage(true);
        $startedAt = hrtime(true);

        try {
            $result = Analyzer::analyze($files, $config);
            $elapsedSeconds = (hrtime(true) - $startedAt) / 1_000_000_000;
            $peakGrowth = memory_get_peak_usage(true) - $memoryBefore;

            $this->assertTrue($result->isPassing());
            $this->assertLessThan(8.0, $elapsedSeconds, '300 files must finish within the performance budget.');
            $this->assertLessThan(
                64 * 1024 * 1024,
                $peakGrowth,
                'The pipeline must not retain project-wide source text or AST nodes.',
            );
        } finally {
            foreach ($files as $file) {
                unlink($file);
            }
            unlink($config);
            rmdir($project);
        }
    }

    #[RunInSeparateProcess]
    public function testCrossFileConcernsStayWithinTimeAndMemoryBudgets(): void
    {
        $directory = sys_get_temp_dir().'/soda-concern-performance-'.uniqid();
        mkdir($directory, 0700);
        $files = [];
        for ($index = 0; $index < 300; $index++) {
            $trait = $directory.'/Concern'.$index.'.php';
            $owner = $directory.'/Owner'.$index.'.php';
            file_put_contents($trait, "<?php trait Concern$index { private function save() {} }");
            file_put_contents($owner, "<?php class Owner$index { use Concern$index; public function run() { \$this->save(); } }");
            array_push($files, $trait, $owner);
        }
        $before = memory_get_usage(true);
        $start = hrtime(true);

        try {
            $result = (new Runner)->check($files, Soda::configure()->with([new NoUnusedMethods])->checks());
            self::assertTrue($result->isPassing());
            self::assertLessThan(8.0, (hrtime(true) - $start) / 1_000_000_000);
            self::assertLessThan(64 * 1024 * 1024, memory_get_peak_usage(true) - $before);
        } finally {
            array_map(unlink(...), $files);
            rmdir($directory);
        }
    }

    /** @return list<non-empty-string> */
    private function createProjectFiles(string $project, int $count): array
    {
        $files = [];

        for ($index = 0; $index < $count; $index++) {
            $file = $project.'/Example'.$index.'.php';
            file_put_contents($file, sprintf(
                "<?php\nfinal class Example%d {\n"
                ."    /**\n     * Add the fixed fixture offset to the input.\n     */\n"
                ."    public function value(int \$input): int { return \$input + %d; }\n}\n",
                $index,
                $index,
            ));
            $files[] = $file;
        }

        return $files;
    }
}
