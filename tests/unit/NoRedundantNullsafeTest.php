<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Complexity\NoRedundantNullsafe;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class NoRedundantNullsafeTest extends TestCase
{
    #[TestWith(['$name = $user?->name ?? "guest";', 1])]
    #[TestWith(['$params = $type->constructor()?->params ?? [];', 1])]
    #[TestWith(['$user?->name;', 0])]
    #[TestWith(['$user?->name() ?? null;', 0])]
    #[TestWith(['$user?->name->label() ?? null;', 0])]
    #[TestWith(['$user?->{$field()} ?? null;', 0])]
    #[TestWith(['$user->name ?? $other?->name;', 0])]
    public function testFindings(string $code, int $count): void
    {
        $findings = FiveRuleFixture::findings(new NoRedundantNullsafe, '<?php'.PHP_EOL.$code);
        self::assertCount($count, $findings);
        foreach ($findings as $finding) {
            self::assertSame('no_redundant_nullsafe', $finding->rule);
            self::assertSame(2, $finding->line);
            self::assertSame(1, $finding->value);
            self::assertSame(0, $finding->threshold);
        }
    }

    public function testSameLineReadsIdentifyEachReceiver(): void
    {
        $findings = FiveRuleFixture::findings(new NoRedundantNullsafe, '<?php $top = ($border?->top ?? 0) + ($padding?->top ?? 0);');

        self::assertSame([1, 1], array_column($findings, 'line'));
        self::assertStringContainsString('$border->top', $findings[0]->message);
        self::assertStringContainsString('$padding->top', $findings[1]->message);
    }

    #[TestWith(['$service->load("private")'])]
    #[TestWith(['${$name}'])]
    public function testComplexReceiversAreNotCopiedIntoAdvice(string $expression): void
    {
        $findings = FiveRuleFixture::findings(new NoRedundantNullsafe, '<?php $top = '.$expression.'?->top ?? 0;');

        self::assertCount(1, $findings);
        self::assertStringContainsString('->top', $findings[0]->message);
        self::assertStringNotContainsString($expression, $findings[0]->message);
    }

    public function testStandardRule(): void
    {
        self::assertSame(NoRedundantNullsafe::class, RuleCatalog::standardDefinitions()['no_redundant_nullsafe']['class']);
    }
}
