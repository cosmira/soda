<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Reporting\QualityResult;
use Cosmira\Soda\Rules\Structure\MaxClassesPerNamespace;
use Cosmira\Soda\Tests\CheckFixture;
use Cosmira\Soda\Tests\FiveRuleFixture;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ProjectNamespaceCountsTest extends TestCase
{
    #[TestWith(['App\Services'])]
    #[TestWith(['APP\services'])]
    public function testAggregatesCountsAcrossFilesForSameNamespace(string $secondNamespace): void
    {
        $engine = CheckFixture::selected(CheckFixture::checks(['max_classes_per_namespace' => 1], []), [null]);
        $result = new QualityResult(CheckFixture::runInput($engine, [[
            '/src/One.php'   => ['namespaces' => ['App\Services' => 2]],
            '/src/Two.php'   => ['namespaces' => [$secondNamespace => 3]],
            '/src/Three.php' => ['namespaces' => ['App\Http' => 2]],
        ], []]));

        $violations = $result->violations->all();
        $this->assertCount(2, $violations);
        $this->assertSame('/src/One.php', $violations[0]->file);
        $this->assertSame(5, ['value' => $violations[0]->value, 'threshold' => $violations[0]->threshold]['value']);
        $this->assertSame('/src/Three.php', $violations[1]->file);
        $this->assertSame(2, ['value' => $violations[1]->value, 'threshold' => $violations[1]->threshold]['value']);
    }

    public function testNamespaceSpellingDoesNotSplitTheCount(): void
    {
        $findings = FiveRuleFixture::findings(new MaxClassesPerNamespace(1), <<<'PHP'
            <?php
            namespace App\Services { class First {} }
            namespace APP\services { trait Second {} }
            namespace App\Services\Nested { class Third {} }
            PHP);

        self::assertSame(['App\Services'], array_column($findings, 'class'));
        self::assertSame([2], array_column($findings, 'value'));
    }
}
