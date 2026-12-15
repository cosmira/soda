<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\Representation\ResearchEvidence;
use PHPUnit\Framework\TestCase;

final class ResearchEvidenceTest extends TestCase
{
    public function testOnlyDistinctPathsExhaustRetentionLimits(): void
    {
        $evidence = new ResearchEvidence(['maxSteps' => 1, 'maxCandidates' => 1, 'maxDepth' => 1]);
        $point = ['file' => 'text.php', 'line' => 3, 'callable' => 'normalize', 'operation' => 'trim'];
        $evidence->exclude('text', [$point]);
        $evidence->exclude('text', [$point]);
        self::assertFalse($evidence->result()['coverage']['truncated']);

        $evidence->gap('unknown', 'Unknown input', $point);
        $evidence->gap('unknown', 'Unknown input', $point);
        $report = $evidence->result();
        self::assertFalse($report['coverage']['truncated']);
        self::assertCount(1, $report['partial']);
        self::assertCount(1, $report['excluded']);

        $evidence->gap('unknown', 'Another gap', $point);
        self::assertTrue($evidence->result()['coverage']['truncated']);
        self::assertSame($report['partial'], $evidence->result()['partial']);
    }

    public function testDistinctExclusionsDiscloseLostPaths(): void
    {
        $evidence = new ResearchEvidence(['maxSteps' => 1, 'maxCandidates' => 1, 'maxDepth' => 1]);
        $point = ['file' => 'text.php', 'line' => 3, 'callable' => 'normalize', 'operation' => 'trim'];
        $evidence->exclude('text', [$point]);
        $evidence->exclude('other', [$point]);
        self::assertTrue($evidence->result()['coverage']['truncated']);
    }
}
