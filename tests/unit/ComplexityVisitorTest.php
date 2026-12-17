<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\ComplexityVisitor;
use Cosmira\Soda\Tests\ParsesPhpSnippets;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ComplexityVisitorTest extends TestCase
{
    use ParsesPhpSnippets;

    private function parseAndCollect(string $code): array
    {
        $visitor = new ComplexityVisitor();
        $this->traversePhpFile($code, $visitor);

        return $visitor->complexity();
    }

    #[TestWith(['do { work(); } while ($ready);', 2])]
    #[TestWith(['while ($ready) { work(); }', 2])]
    #[TestWith(['for (;;) { break; } foreach ($items as $item) {}', 3])]
    #[TestWith(['if ($a && $b) {} elseif ($c || $d) {}', 5])]
    #[TestWith(['$a and $b or $c;', 3])]
    #[TestWith(['try { return $a ? 1 : 2; } catch (Exception $e) {}', 3])]
    #[TestWith(['switch ($a) { case 1: break; default: break; }', 3])]
    #[TestWith(['return match ($a) { 1, 2 => true, default => false };', 3])]
    public function testCountsDecisionsInTheBody(string $body, int $score): void
    {
        self::assertSame(['run' => $score], $this->parseAndCollect('<?php function run() { '.$body.' }'));
    }

    public function testOnlyExecutableBranchesBelongToTheirNamedScope(): void
    {
        $result = $this->parseAndCollect(<<<'PHP'
            <?php
            #[Label(FLAG ? 1 : 2)]
            function outer($value = FLAG ? 1 : 2) {
                $task = function () { do {} while (ready()); };
                $check = fn () => first() && second();
                class Local {
                    const MODE = FLAG ? 1 : 2;
                    function retry() { do {} while (again() && ready()); }
                }
                if ($value) { work(); }
            }
            PHP);

        self::assertSame(['outer' => 2, 'Local::retry' => 3], $result);
    }

    public function testOnlyBodiesContributeScoresUnderTheirResolvedNames(): void
    {
        $result = $this->parseAndCollect(<<<'PHP'
<?php
namespace App;
abstract class Task {
    abstract public function dispatch();
    public function run() {
        function retry($ready) { if ($ready) return true; }
    }
}
function emptyBody() {}
PHP);

        self::assertSame(['App\Task::run' => 1, 'App\retry' => 2, 'App\emptyBody' => 1], $result);
    }

    #[Group('enum-workaround')]
    public function testEnumMethodsDoNotCrashAndAreIncluded(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
enum Status: string {
    case Active = 'active';
    case Inactive = 'inactive';

    public function label(): string {
        if ($this === self::Active) {
            return 'Active';
        }
        return 'Inactive';
    }

    public function fromValue(string $v): self {
        return match ($v) {
            'active' => self::Active,
            'inactive' => self::Inactive,
            default => throw new \InvalidArgumentException(),
        };
    }
}
PHP;
        $result = $this->parseAndCollect($code);

        $this->assertArrayHasKey('App\Status::label', $result);
        $this->assertSame(2, $result['App\Status::label']);

        $this->assertArrayHasKey('App\Status::fromValue', $result);
        $this->assertGreaterThanOrEqual(3, $result['App\Status::fromValue']);
    }

    /**
     * @group enum-workaround
     */
    #[Group('enum-workaround')]
    public function testEnumWithClassAndTraitStillWorks(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
enum E { case A; public function m() { return 1; } }
class C { public function m() { if (true) return 1; return 0; } }
trait T { public function m() { return 1; } }
PHP;
        $result = $this->parseAndCollect($code);

        $this->assertArrayHasKey('App\E::m', $result);
        $this->assertArrayHasKey('App\C::m', $result);
        $this->assertArrayHasKey('App\T::m', $result);
    }

    public function testAnonymousClassMethodsHaveStableComplexityNameAndInterfacesAreSkipped(): void
    {
        $code = <<<'PHP'
<?php
namespace App;
interface Contract { public function ignored(): void; }
$service = new class {
    public function run(): int
    {
        if (true) {
            return 1;
        }

        return 0;
    }
};
PHP;
        $result = $this->parseAndCollect($code);

        $this->assertSame(['anonymous class' => 2], $result);
    }
}
