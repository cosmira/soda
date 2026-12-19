<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\EfferentCouplingVisitor;
use Cosmira\Soda\Tests\ParsesPhpSnippets;
use PHPUnit\Framework\TestCase;

final class EfferentCouplingVisitorTest extends TestCase
{
    use ParsesPhpSnippets;

    /**
     * @psalm-return array<string, int>
     */
    private function parseAndCollect(string $code): array
    {
        $visitor = new EfferentCouplingVisitor();
        $this->traversePhpFile($code, $visitor);

        return $visitor->couplingCountsByClass();
    }

    public function testCountsDistinctExternalTypes(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class A {}
class B {}
class C {}
class D {}
class E { public static function m(): void {} }
interface I {}
trait T {}
class Foo extends A implements I {
    use T;
    private B $injected;
    public function x(B $b): C {
        return new D();
    }
    public static function y(): void {
        E::m();
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertSame(7, $result['App\Foo']);
    }

    public function testRecordsExplicitParentsForEachKindOfDeclaration(): void
    {
        $visitor = new EfferentCouplingVisitor;
        $this->traversePhpFile(<<<'PHP'
            <?php
            namespace App;
            use Vendor\Contract as ExternalContract;
            class Job extends Base implements ExternalContract { use Shared; }
            interface Contract extends ExternalContract, LocalContract {}
            enum Status implements ExternalContract { use Shared; case Active; }
            trait Shared { use Helpers; }
            PHP, $visitor);

        self::assertSame([
            'App\\Job'      => ['App\\Base', 'Vendor\\Contract', 'App\\Shared'],
            'App\\Contract' => ['Vendor\\Contract', 'App\\LocalContract'],
            'App\\Status'   => ['Vendor\\Contract', 'App\\Shared'],
            'App\\Shared'   => ['App\\Helpers'],
        ], $visitor->dependenciesByClass());
    }

    public function testTypeIdentityIgnoresCaseAndKeepsTheFirstSpelling(): void
    {
        $visitor = new EfferentCouplingVisitor;
        $this->traversePhpFile('<?php class A extends Base { function copy(BASE $value): base {} }', $visitor);

        self::assertSame(['A' => 1], $visitor->couplingCountsByClass());
        self::assertSame(['A' => ['Base']], $visitor->dependenciesByClass());
    }

    public function testOnlyNamedTypesInMemberSignaturesCreateEdges(): void
    {
        $visitor = new EfferentCouplingVisitor;
        $this->traversePhpFile(<<<'PHP'
            <?php
            namespace App;
            use Vendor\Token as Key;
            class Config {
                public const (Key&Readable)|null DEFAULT_KEY = null;
                public const int LIMIT = 10;
                public string $token { set(string|Key $value) => (string) $value; }
                public function load(iterable $values, bool $strict): static { return $this; }
            }
            PHP, $visitor);

        self::assertSame(['App\Config' => ['Vendor\Token', 'App\Readable']], $visitor->dependenciesByClass());
    }

    public function testSelfReturnNotCountedAsExternal(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class Foo {
    public function chain(): self {
        return $this;
    }
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertSame(0, $result['App\Foo']);
    }

    public function testTraitListsUsedTraits(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
trait T1 {}
trait T2 {}
class Foo {
    use T1, T2;
}
PHP;
        $result = $this->parseAndCollect($code);
        $this->assertSame(2, $result['App\Foo']);
    }

    public function testOnlyTheNearestClassOwnsMemberDependencies(): void
    {
        $visitor = new EfferentCouplingVisitor;
        $this->traversePhpFile(<<<'PHP'
<?php
class Factory {
    function make() {
        new class(new Input) extends Base {
            use OuterConcern;
            function run() {
                new class implements Hidden { use IgnoredConcern; };
                function register() {
                    class Local { public Service $service; }
                }
                new Internal;
            }
        };
        return new Output;
    }
}
PHP, $visitor);

        self::assertSame(['Service'], $visitor->dependenciesByClass()['Local']);
        self::assertEqualsCanonicalizing(['Base', 'Input', 'Output', 'OuterConcern'], $visitor->dependenciesByClass()['Factory']);
    }

    public function testAnonymousClassBodyDoesNotInflateOuterClassCoupling(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
class Foo {
    public function factory(): object {
        return new class extends ExternalBase implements ExternalContract {
            private HiddenDependency $hidden;

            public function ignored(InnerParameter $parameter): InnerReturn {
                return new InnerReturn($parameter);
            }
        };
    }
}
PHP;

        $result = $this->parseAndCollect($code);

        $this->assertSame(2, $result['App\Foo']);
    }
}
