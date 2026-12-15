<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\ParserException;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Violation;
use PHPUnit\Framework\TestCase;

final class CheckDefaultsTest extends TestCase
{
    public function testCustomAstChecksRequireNoAdditionalAnalysesByDefault(): void
    {
        $rule = new class extends Check
        {
            public function id(): string
            {
                return 'custom_ast_check';
            }
        };
        self::assertSame([], $rule->requiredAnalyses());
        self::assertSame('array', (string) (new \ReflectionMethod(Check::class, 'requiredAnalyses'))->getReturnType());
    }

    public function testBothStagesPreserveEveryFindingRegardlessOfKeys(): void
    {
        $rule = new class extends Check
        {
            public function id(): string
            {
                return 'keyed';
            }

            public function checkFile(FileFacts $file): iterable
            {
                yield 'same' => new Violation($this->id(), $file->path, 1, 0);
                yield 'same' => new Violation($this->id(), $file->path, 2, 0);
            }

            public function checkProject(ProjectFacts $project): iterable
            {
                return ['same' => new Violation($this->id(), array_key_first($project->files), 3, 0)];
            }
        };

        $result = (new Runner)->check([__FILE__], [$rule]);
        self::assertSame([1, 2, 3], array_column($result->violations->all(), 'value'));
    }

    public function testRuleFailuresAreNotReportedAsInputSyntaxErrors(): void
    {
        $rule = new class extends Check
        {
            public function id(): string
            {
                return 'broken';
            }

            public function checkFile(FileFacts $file): iterable
            {
                throw new ParserException('Failed to parse rule input');
            }
        };

        $this->expectException(ParserException::class);
        $this->expectExceptionMessage('Failed to parse rule input');
        (new Runner)->check([__FILE__], [$rule]);
    }
}
