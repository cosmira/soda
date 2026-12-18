<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Usage\NoUnusedParameters;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class InheritedParameterContractsTest extends TestCase
{
    public function testContractAcrossFilesDoesNotDependOnFileOrder(): void
    {
        $sources = [
            '<?php namespace Vendor; interface Abilities { public function can(string $ability): bool; }',
            '<?php namespace App; use Vendor\Abilities; class Token implements Abilities { public function can(string $ability): bool { return true; } }',
        ];
        self::assertSame([], $this->findings($sources));
        self::assertSame([], $this->findings(array_reverse($sources)));
    }

    public function testInterfacePositionsArePreservedThroughTraitAliases(): void
    {
        $sources = [
            '<?php namespace Api; interface BaseContract { function inspect($reflection); } interface Contract extends BaseContract {}',
            '<?php namespace App; trait Implementation { function handle($methodReflection, $extra = null) {} }',
            '<?php namespace App; use Api\Contract; class Worker implements Contract { use Implementation { handle as inspect; } }',
        ];
        foreach ([$sources, array_reverse($sources)] as $ordered) {
            $findings = $this->findings($ordered);
            self::assertCount(1, $findings);
            self::assertStringContainsString('$extra', $findings[0]->message);
            self::assertSame('App\Implementation', $findings[0]->class);
        }
    }

    public function testUnusedInterfaceParameterIsKeptButOwnedExtraInputIsReported(): void
    {
        $sources = [
            '<?php namespace Api; interface Contract { function inspect($reflection); }',
            '<?php namespace App; use Api\Contract; class Worker implements Contract { function inspect($methodReflection, $extra = null) {} function ownMethod($methodReflection) {} }',
        ];
        $findings = $this->findings($sources);
        self::assertCount(2, $findings);
        self::assertStringContainsString('$extra', $findings[0]->message);
        self::assertSame('ownMethod', $findings[1]->method);
        self::assertStringContainsString('$methodReflection', $findings[1]->message);
    }

    public function testTraitMethodOverriddenByClassDoesNotGainItsInterfaceContract(): void
    {
        $findings = $this->findings([
            '<?php interface Contract { function inspect($input); }',
            '<?php trait Implementation { function inspect($unused) {} }',
            '<?php class Worker implements Contract { use Implementation; function inspect($input) {} }',
        ]);
        self::assertCount(1, $findings);
        self::assertSame('Implementation', $findings[0]->class);
    }

    public function testAbstractEnginePreservesInputsButNotExtraPositions(): void
    {
        $sources = [
            '<?php namespace App; abstract class Engine { abstract public function update($models); }',
            '<?php namespace App; abstract class Intermediate extends Engine {}',
            '<?php namespace App; class NullEngine extends Intermediate { public function update($models, $extra = null) {} }',
        ];
        $findings = $this->findings($sources);
        self::assertCount(1, $findings);
        self::assertSame('App\NullEngine', $findings[0]->class);
        self::assertStringContainsString('$extra', $findings[0]->message);
    }

    public function testUnknownOrPrivateParentDoesNotInventContract(): void
    {
        self::assertSame([], $this->findings(['<?php class Child extends Unknown { public function run($unknown) {} }']));
        $findings = $this->findings(['<?php class Child extends Unknown { public function run($unknown) {} private function own($unused) {} }']);
        self::assertCount(1, $findings);
        self::assertSame('own', $findings[0]->method);
        self::assertStringContainsString('$unused', $findings[0]->message);
        $findings = $this->findings([
            '<?php class ParentType { private function run($input) { return $input; } }',
            '<?php class Child extends ParentType { public function run($unused) {} }',
        ]);
        self::assertCount(1, $findings);
        self::assertSame('run', $findings[0]->method);
        self::assertStringContainsString('$unused', $findings[0]->message);
    }

    public function testConcreteConstructorCanChangeItsSignature(): void
    {
        self::assertCount(1, $this->findings([
            '<?php class ParentType { function __construct($input) { consume($input); } }',
            '<?php class Child extends ParentType { function __construct($unused) {} }',
        ]));
        self::assertSame([], $this->findings([
            '<?php abstract class ParentType { abstract public function __construct($input); }',
            '<?php class Child extends ParentType { public function __construct($unused) {} }',
        ]));
    }

    #[TestWith(['interface Contract { function run(...$args); } class Job implements Contract { BODY }'])]
    #[TestWith(['abstract class Base { abstract public function run(...$args); } class Job extends Base { BODY }'])]
    #[TestWith(['trait Contract { abstract private function run(...$args); } class Job { use Contract; private BODY }'])]
    #[TestWith(['trait Contract { abstract public function run(...$args); } class Job { use Contract; BODY }'])]
    #[TestWith(['interface Contract { function run(...$args); } trait Task { BODY } class Job implements Contract { use Task; }'])]
    #[TestWith(['interface Contract { function run(...$args); } class Base { BODY } class Job extends Base implements Contract {}'])]
    #[TestWith(['interface Contract { function __construct(...$args); } class Job implements Contract { function __construct($first = null, ...$rest) { consume($first); } }'])]
    public function testVariadicContractSurvivesExtraOptionalPositions(string $source): void
    {
        $body = 'function run($first = null, ...$rest) { return $first; }';
        self::assertSame([], $this->findings(['<?php '.str_replace('BODY', $body, $source)]));
    }

    public function testOnlyTheVariadicTailIsProtectedBeyondTheInheritedArity(): void
    {
        $findings = $this->findings(['<?php
            interface Contract { function run(...$args); }
            class Job implements Contract { function run($first = null, $extra = null, ...$rest) { return $first; } }
            interface Fixed { function run($first); }
            class Other implements Fixed { function run($first, ...$optional) { return $first; } }
        ']);
        self::assertCount(2, $findings);
        self::assertStringContainsString('$extra', $findings[0]->message);
        self::assertStringContainsString('$optional', $findings[1]->message);
    }

    public function testBaseInputUsedByPolymorphicOverrideIsPreserved(): void
    {
        $sources = [
            '<?php class Engine { public function mapIdsFrom($results, $key) { return $results; } }',
            '<?php class Concrete extends Engine { public function mapIdsFrom($results, $key) { return extractIds($results, $key); } }',
        ];
        self::assertSame([], $this->findings($sources));
        self::assertSame([], $this->findings(array_reverse($sources)));
        $sources[1] = '<?php class Unrelated { public function mapIdsFrom($results, $key) { return extractIds($results, $key); } }';
        self::assertCount(1, $this->findings($sources));
    }

    private function findings(array $sources): array
    {
        $paths = [];

        try {
            foreach ($sources as $source) {
                $path = tempnam(sys_get_temp_dir(), 'soda-inherited-input-');
                $paths[] = $path;
                file_put_contents($path, $source);
            }

            $result = (new Runner)->check($paths, Soda::configure()->with([new NoUnusedParameters])->checks());

            return $result->violations->all();
        } finally {
            foreach ($paths as $path) {
                unlink($path);
            }
        }
    }
}
