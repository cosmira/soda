<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Usage\NoUnusedImports;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NoUnusedImportsTest extends TestCase
{
    public function testFailedPhpDocScanCannotRecommendDeletingAnImport(): void
    {
        $source = '<?php use App\Role; /** @param Role $role */ function show($role) {}';
        $runner = new Runner;
        $path = tempnam(sys_get_temp_dir(), 'soda-imports-');
        file_put_contents($path, $source);
        $previous = ini_set('pcre.backtrack_limit', '0');

        try {
            $issues = $runner->check([$path], [new NoUnusedImports])->violations->all();
        } finally {
            ini_set('pcre.backtrack_limit', $previous);
            unlink($path);
        }

        self::assertSame(['parse_error'], array_column($issues, 'rule'));
        self::assertStringContainsString('Cannot parse PHPDoc', $issues[0]->message);
    }

    #[TestWith(['use Lib\\Check; /** @phpstan-type Row array{state: "Check"} */ class Owner {}', 1])]
    #[TestWith(['use Lib\\Check; /** @psalm-type Row = array{state: "Check"} */ class Owner {}', 1])]
    #[TestWith(['use Lib\\Check; /** @method "Check"|false state() */ class Owner {}', 1])]
    #[TestWith(['use Lib\\Check; /** @phpstan-assert-if-true "Check" $value */ function valid($value) {}', 1])]
    #[TestWith(['use Lib\\Check; /** @phpstan-type Row array{tag: "Check", state: Check} */ class Owner {}', 0])]
    #[TestWith(['use Lib\Check; /** @return "@Check" */ function rows() {}', 1])]
    #[TestWith(["use Lib\\Check; /** @return 'hello @Check' */ function rows() {}", 1])]
    #[TestWith(['use Lib\Check; /** @return array{tag: "@Check", another: "Check"} */ function rows() {}', 1])]
    #[TestWith(['use Lib\Check; /** @return array{tag: "@Check", value: Check} */ function rows() {}', 0])]
    #[TestWith(['use Lib\Check; /** @return "@tag" @Relation(targetEntity="Check") */ function rows() {}', 0])]
    #[TestWith(["use Lib\\Check; /** @return string Owner's label. @see Check user's guide */ function rows() {}", 0])]
    #[TestWith(['use Lib\Check; /** @return "Check" */ function rows() {}', 1])]
    #[TestWith(["use Lib\\Check; /** @param 'Check'|null \$value */ function rows(\$value) {}", 1])]
    #[TestWith(['use Lib\Check; /** @phpstan-return array{tag: "Check", status: "a\" Check"} */ function rows() {}', 1])]
    #[TestWith(['use Lib\Check; /** @return array{tag: "Check", value: Check} */ function rows() {}', 0])]
    #[TestWith(['use Lib\Check; /** @Relation(targetEntity="Check") */ class Owner {}', 0])]
    #[TestWith(['use Lib\Check; /** @return "tag" @Relation(targetEntity="Check") */ function rows() {}', 0])]
    #[TestWith(['use Lib\Check; /** @return array{"a\" Check": int} */ function rows() {}', 1])]
    #[TestWith(['use Lib\Check; /** @return array{"a\" Check": Check} */ function rows() {}', 0])]
    #[TestWith(["use Lib\\Check; /** @return array{'Check'?: string} */ function rows() {}", 1])]
    #[TestWith(['use Lib\Check; /** @return array{Check: string} */ function rows() {}', 1])]
    #[TestWith(['use Lib\Check; /** @return array{id: int, check?: bool} */ function rows() {}', 1])]
    #[TestWith(['use Lib\Check; /** @return array{outer: array{"Check": int}} */ function rows() {}', 1])]
    #[TestWith(["use Lib\\Check; /** @return array{\n *   Check: int,\n * } */ function rows() {}", 1])]
    #[TestWith(['use Lib\Check; /** @return array{Check: Check} */ function rows() {}', 0])]
    #[TestWith(['use Lib\Check; /** @return array{int, Check::ID} */ function rows() {}', 0])]
    #[TestWith(['use Lib\Check; /** @return ($flag is true ? Check : Other) */ function rows() {}', 0])]
    #[TestWith(['use Lib\Check; /** @return callable(): Check */ function rows() {}', 0])]
    #[TestWith(['use Lib\Check; /** @return Other::Check */ function rows() {}', 1])]
    #[TestWith(['use Lib\Check; /** @see Other::check() */ class Limit {}', 1])]
    #[TestWith(['use Lib\Check; /** @return array{id:Check::ID} */ function rows() {}', 0])]
    #[TestWith(['use Lib\Check; /** Contact team@example.org to Check access. */ class Limit {}', 1])]
    #[TestWith(['use Lib\Check; /** @author team@check.example */ class Limit {}', 1])]
    #[TestWith(['use Lib\Check; /** @author check@example.org */ class Limit {}', 1])]
    #[TestWith(['use Lib\Check; /** Contact team@example.org. @return Check */ function limit() {}', 0])]
    #[TestWith(['use Lib\Check; /** See {@see Check} */ class Limit {}', 0])]
    #[TestWith(['use Lib\Check; /** Check whether this limit applies. */ class Limit {}', 1])]
    #[TestWith(['use Lib\Check; /** @Check() */ class Limit {}', 0])]
    #[TestWith(['use Lib\Check; /** @return array{item: Check} */ function rows() {}', 0])]
    #[TestWith(['use Lib\Check; class Limit extends ExpressionCheck {}', 1])]
    #[TestWith(['use Lib\Check; new \Lib\Check;', 1])]
    #[TestWith(['use Lib\Check; new namespace\Check;', 1])]
    #[TestWith(['use Lib\Check; echo "Check"; // Check', 1])]
    #[TestWith(['use Lib\Check; $x->Check();', 1])]
    #[TestWith(['use Lib\Check; Check();', 1])]
    #[TestWith(['use Lib\Check as Rule; new rULE;', 0])]
    #[TestWith(['use Lib\Check as Rule; new Check;', 1])]
    #[TestWith(['use Lib\Check; #[Check] class Limit {}', 0])]
    #[TestWith(['use Lib\Check; class Limit { use Check; }', 0])]
    #[TestWith(['use Lib\Check; /** @return list<Check> */ function rows() {}', 0])]
    #[TestWith(['use Lib\Check as Rule; /** @phpstan-import-type Row from Rule */ class Limit {}', 0])]
    #[TestWith(['use Lib\Check; /** @var OtherCheck */ $x = null;', 1])]
    #[TestWith(['use Lib\Check; /** @var \Lib\Check */ $x = null;', 1])]
    #[TestWith(['use Lib\Check; function f(?Check $input): Check {}', 0])]
    #[TestWith(['use Lib\Tools; Tools\run(); echo Tools\VERSION;', 0])]
    #[TestWith(['use function Lib\run as go; GO(...);', 0])]
    #[TestWith(['use function Lib\run; new Run;', 1])]
    #[TestWith(['use const Lib\KEY; echo key;', 1])]
    #[TestWith(['use const Lib\KEY as ID; echo ID;', 0])]
    #[TestWith(['use Lib\Check; $f = function () use ($Check) {};', 1])]
    #[TestWith(['use Lib\Check, Lib\Other; new Other;', 1])]
    #[TestWith(['use Lib\{Check, function Check, const Check}; Check();', 2])]
    #[TestWith(['use function Lib\{run, stop}; run();', 1])]
    #[TestWith(['new Check; use Lib\Check;', 1])]
    public function testReferences(string $body, int $count): void
    {
        self::assertCount($count, FiveRuleFixture::findings(new NoUnusedImports, '<?php namespace Demo; '.$body));
    }

    public function testIndependentImportKindsKeepSourceOrder(): void
    {
        $issues = FiveRuleFixture::findings(new NoUnusedImports, <<<'PHP'
            <?php
            use Lib\Item;
            use function Lib\Item;
            use const Lib\Item;
            Item();
            PHP);

        self::assertSame([2, 4], array_column($issues, 'line'));
    }

    public function testGlobalImportsWithMultilineTypes(): void
    {
        $source = <<<'PHP'
<?php
use Domain\{Product, Price};
use Domain\Unused;
/**
 * @return array{
 *     item: Product,
 *     amount: Price
 * }
 */
function order() {}
PHP;
        $findings = FiveRuleFixture::findings(new NoUnusedImports, $source);
        self::assertCount(1, $findings);
        self::assertSame(3, $findings[0]->line);
    }

    public function testGroupsKeepTheirOwnLinesAndNamespaceScopes(): void
    {
        $source = <<<'PHP'
<?php
namespace First {
    use Lib\{
        Kept,
        Extra as Local,
        function run,
        const VERSION
    };
    run(new Kept, VERSION);
}
namespace Second {
    use Other\Local;
    new Local;
}
PHP;
        $findings = FiveRuleFixture::findings(new NoUnusedImports, $source);
        self::assertCount(1, $findings);
        self::assertSame(5, $findings[0]->line);
        self::assertStringContainsString('Local', $findings[0]->message);
        self::assertSame(NoUnusedImports::class, RuleCatalog::standardDefinitions()['no_unused_imports']['class']);
    }
}
