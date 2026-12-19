<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\CommentedCodeDetector;
use Cosmira\Soda\Analysis\ParserException;
use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Analysis\SourceCommentIssueScanner;
use Cosmira\Soda\Rules\Structure\NoCommentedOutCode;
use Cosmira\Soda\Rules\Structure\NoTodoFixmeComments;
use Cosmira\Soda\Tests\FiveRuleFixture;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class SourceCommentIssueScannerTest extends TestCase
{
    public function testRuleReportsTheMarkerAfterAnInlineExample(): void
    {
        $source = '<?php // Example ``show(`TODO`)``. FIXME: retry next.';
        $issues = FiveRuleFixture::findings(new NoTodoFixmeComments, $source);

        self::assertCount(1, $issues);
        self::assertStringStartsWith('FIXME comment:', $issues[0]->message);
    }

    #[TestWith([NoTodoFixmeComments::class, 'TODO remove fallback'])]
    #[TestWith([NoCommentedOutCode::class, '$job->retry();'])]
    public function testFailedCommentScanReportsTheParserError(string $rule, string $comment): void
    {
        $runner = new Runner;
        $path = tempnam(sys_get_temp_dir(), 'soda-comments-');
        file_put_contents($path, '<?php // '.$comment);
        $previous = ini_set('pcre.backtrack_limit', '0');

        try {
            $issues = $runner->check([$path], [new $rule])->violations->all();
        } finally {
            ini_set('pcre.backtrack_limit', $previous);
            unlink($path);
        }

        self::assertSame(['parse_error'], array_column($issues, 'rule'));
        self::assertStringContainsString('Cannot scan comments: Backtrack limit exhausted', $issues[0]->message);
    }

    #[TestWith(['$job->retry();'])]
    #[TestWith(['See `$job->retry();`'])]
    public function testFailedCodeDetectionCannotReturnFalse(string $line): void
    {
        $this->expectException(ParserException::class);
        $previous = ini_set('pcre.backtrack_limit', '0');

        try {
            CommentedCodeDetector::isCommentedCode($line);
        } finally {
            ini_set('pcre.backtrack_limit', $previous);
        }
    }

    public function testDetectsTodoAndFixmeComments(): void
    {
        $code = <<<'PHP'
<?php
// TODO remove fallback
/**
 * FIXME split this class
 */
function run(): void {}
PHP;

        $issues = SourceCommentIssueScanner::scan($code);

        $this->assertCount(2, $issues['todoFixme']);
        $this->assertSame('TODO', $issues['todoFixme'][0]['kind']);
        $this->assertSame(2, $issues['todoFixme'][0]['line']);
        $this->assertSame('FIXME', $issues['todoFixme'][1]['kind']);
        $this->assertSame(4, $issues['todoFixme'][1]['line']);
    }

    #[TestWith(['// Double-tick example ``show(`TODO`)``. FIXME: retry next.', ['FIXME']])]
    #[TestWith(['// A longer run ``example ``` TODO ``.', []])]
    #[TestWith(['// Unclosed inline quote `` TODO: real task.', ['TODO']])]
    #[TestWith(['// Escaped \\`TODO` requires action.', ['TODO']])]
    #[TestWith(['// Two slashes \\\\`TODO` introduce an example.', []])]
    #[TestWith(['// Escaped first tick \\``TODO` introduces an example.', []])]
    #[TestWith(['// A code example `TODO\\`.', []])]
    #[TestWith(['// See `TODO: migrate` in the example.', []])]
    #[TestWith(['/** @var Domain\Todo $todo */', []])]
    #[TestWith(['// Use Todo::class to find the workflow.', []])]
    #[TestWith(['// $todo = nextItem();', []])]
    #[TestWith(['// `TODO` example. FIXME: check the response.', ['FIXME']])]
    #[TestWith(['// $queue->todo();', []])]
    #[TestWith(["// TODO: \xff", ['TODO']])]
    #[TestWith(['// Status :: TODO', []])]
    #[TestWith(['// $queue?-> todo(); FIXME handle retries', ['FIXME']])]
    #[TestWith(['// Use Todo ::class here.', []])]
    #[TestWith(['// $мойTodo = nextItem();', []])]
    #[TestWith(['// FIXMEОшибка is an identifier.', []])]
    #[TestWith(['// TODO: проверить статус', ['TODO']])]
    #[TestWith(['// Status :: TODO; FIXME: review', ['FIXME']])]
    #[TestWith(['// «TODO» — проверить статус', ['TODO']])]
    #[TestWith(['// FIXME—проверить статус', ['FIXME']])]
    #[TestWith(['// Status::TODO is not a new task.', []])]
    #[TestWith(['// Status::🎯TODO(); FIXME handle retries', ['FIXME']])]
    #[TestWith(["// Status::\xffTODO(); FIXME handle retries", ['FIXME']])]
    #[TestWith(['// TO`example`DO', []])]
    #[TestWith(['// $queue->todo(); FIXME update this call', ['FIXME']])]
    #[TestWith(['// TODO(#123) remove the fallback', ['TODO']])]
    #[TestWith(['/** @todo update `$todo` */', ['TODO']])]
    #[TestWith(['// FIXME(@owner) remove retry', ['FIXME']])]
    #[TestWith(['// todoFixme is a metrics key.', []])]
    public function testDistinguishesMarkersFromPhpNamesAndExamples(string $comment, array $expected): void
    {
        $issues = SourceCommentIssueScanner::scan('<?php '.$comment);
        self::assertSame($expected, array_column($issues['todoFixme'], 'kind'));
    }

    #[TestWith(["\n"])]
    #[TestWith(["\r\n"])]
    #[TestWith(["\r"])]
    public function testPhysicalLineNumbers(string $newline): void
    {
        $source = implode($newline, ['<?php', '/*', ' * FIXME remove retry', ' * $job->retry();', ' */', '# TODO review']);
        $issues = SourceCommentIssueScanner::scan($source);

        self::assertSame([3, 6], array_column($issues['todoFixme'], 'line'));
        self::assertSame([4], array_column($issues['commentedCode'], 'line'));
    }

    public function testDetectsCommentedOutCodeButIgnoresPlainLanguage(): void
    {
        $code = <<<'PHP'
<?php
// $user = $repo->find($id);
// return early if cache is warm
// if ($user->isActive()) {
PHP;

        $issues = SourceCommentIssueScanner::scan($code);

        $this->assertCount(2, $issues['commentedCode']);
        $this->assertSame('$user = $repo->find($id);', $issues['commentedCode'][0]['text']);
        $this->assertSame(2, $issues['commentedCode'][0]['line']);
        $this->assertSame('if ($user->isActive()) {', $issues['commentedCode'][1]['text']);
        $this->assertSame(4, $issues['commentedCode'][1]['line']);
    }

    public function testIgnoresDocblockNewExpressionButDetectsLineAndBlockComments(): void
    {
        $code = <<<'PHP'
<?php
/**
 * new ClassName()
 */
// new ClassName();
/*
new ClassName();
*/
PHP;

        $issues = SourceCommentIssueScanner::scan($code);

        $this->assertCount(2, $issues['commentedCode']);
        $this->assertSame('new ClassName();', $issues['commentedCode'][0]['text']);
        $this->assertSame(5, $issues['commentedCode'][0]['line']);
        $this->assertSame('new ClassName();', $issues['commentedCode'][1]['text']);
        $this->assertSame(7, $issues['commentedCode'][1]['line']);
    }
}
