<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\Design\DesignEvidence;
use Cosmira\Soda\Analysis\FactCollector;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Config\SodaInitFileEmitter;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Rules\Design\FragmentedOwnerBehavior;
use Cosmira\Soda\Rules\Design\RepeatedConfigurationSequence;
use Cosmira\Soda\Rules\Design\RepeatedForeignStateDecision;
use Cosmira\Soda\Rules\Design\RepeatedOwnerConcern;
use Cosmira\Soda\Rules\Design\ScatteredOwnerConcern;
use InvalidArgumentException;
use OwnerOpportunities\Post;
use OwnerOpportunities\PublicationChecker;
use OwnerOpportunities\Publisher;
use OwnerOpportunities\Unpublisher;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class OwnerDesignRulesTest extends TestCase
{
    public function testOnlyNamedRoutinesContributeInvocationsInSourceOrder(): void
    {
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse('<?php
            function first(Checker $c, Post $p) { $c->before($p); }
            class Service {
                function run(Checker $c, Post $p) {
                    $c->during($p);
                    defer(function (Checker $c, Post $p) { $c->nested($p); });
                }
            }
            function last(Checker $c, Post $p) { $c->after($p); }');
        self::assertNotNull($nodes);
        $facts = DesignEvidence::collect($nodes);
        self::assertSame(['before', 'during', 'after'], array_column($facts['invocations'], 'method'));
        self::assertSame(['service'], array_keys($facts['types']));
    }

    public function testOwnerWritesAndForeignAccessesSurviveNestedDestructuring(): void
    {
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse('<?php
            class Record {
                private $values, $name;
                function update($other, $data) {
                    [$this->values[], [$other->status, $this->name]] = $data;
                    $other->save();
                    $other->save();
                    $this->refresh();
                }
            }');
        $method = DesignEvidence::collect($nodes)['types']['record']['methods']['update'];

        self::assertSame(['values', 'name'], $method['writes']);
        self::assertSame(['refresh'], $method['calls']);
        self::assertTrue($method['foreignWrites']);
        self::assertSame([['property', 'status'], ['method', 'save'], ['method', 'save']], $method['foreign']['other']);
    }

    public function testDesignFactsResolveParameterAliasesWithoutReplacingNodes(): void
    {
        $source = '<?php namespace App;
            use Domain\Wallet as Purse;
            use Domain\Post as Article;
            function run(Purse $wallet, int $amount, Checker $checker, Article $post) {
                $wallet->setBalance($wallet->balance() - $amount);
                $checker->check($post);
            }';
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        foreach ([true, false] as $replace) {
            $resolver = new NameResolver(null, ['replaceNodes' => $replace]);
            $nodes = (new NodeTraverser($resolver))->traverse($parser->parse($source));
            $facts = DesignEvidence::collect($nodes);

            self::assertSame(['domain\\post'], array_column($facts['invocations'], 'owner'));
        }
    }

    #[TestWith(['Article::OPEN'])]
    #[TestWith(['Article::class'])]
    public function testForeignDecisionConstantAliasesAreIndependentOfNodeReplacement(string $constant): void
    {
        $source = '<?php namespace App;
            use Domain\Post as Article;
            function review(Article $post): bool {
                return $post->published && $post->status === '.$constant.';
            }';
        $parser = (new ParserFactory)->createForNewestSupportedVersion();
        $decisions = [];
        foreach ([true, false] as $replace) {
            $resolver = new NameResolver(null, ['replaceNodes' => $replace]);
            $nodes = (new NodeTraverser($resolver))->traverse($parser->parse($source));
            $decisions[] = DesignEvidence::collect($nodes)['decisions'];
        }

        self::assertCount(1, $decisions[0]);
        self::assertSame($decisions[0], $decisions[1]);
    }

    public function testArgumentOrderSurvivesSparseParserKeys(): void
    {
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse('<?php
            function run(Wallet $wallet, int $amount, Checker $checker, Post $post) {
                $wallet->setBalance($wallet->balance() - $amount);
                $checker->check($post);
            }');
        self::assertNotNull($nodes);
        foreach ((new NodeFinder)->findInstanceOf($nodes, MethodCall::class) as $call) {
            if ($call->args !== []) {
                $call->args = [7 => $call->args[0]];
            }
        }

        $facts = DesignEvidence::collect($nodes);
        self::assertSame(['setbalance'], array_column($facts['updates'], 'setter'));
        self::assertSame(['post'], array_column($facts['invocations'], 'owner'));
    }

    #[TestWith(['{"archived"}', 1])]
    #[TestWith(['{"Archived"}', 0])]
    #[TestWith(['$field', 0])]
    public function testLiteralOwnerFieldsPreserveCopiedBehavior(string $field, int $count): void
    {
        $other = str_replace('->archived', '->'.$field, $this->archive('Comment'));
        self::assertCount($count, $this->findings(new RepeatedOwnerConcern, [$this->archive('Post'), $other]));
    }

    #[TestWith(['{"SETPERIOD"}($period)', 1])]
    #[TestWith(['{"setPeriod"}(...)', 0])]
    #[TestWith(['$setup($period)', 0])]
    public function testLiteralConfigurationMethodsKeepInvocationBoundaries(string $call, int $count): void
    {
        $other = str_replace('setPeriod($period)', $call, $this->reportScenario('third'));
        $sources = [$this->report(), $this->reportScenario('first'), $this->reportScenario('second'), $other];
        self::assertCount($count, $this->findings(new RepeatedConfigurationSequence, $sources));
    }

    public function testLiteralFragmentedBehaviorKeepsTheReceiverAndField(): void
    {
        $sources = str_replace(['->published', '->check('], ['->{"published"}', '->{"check"}('], $this->fragmented());
        self::assertCount(1, $this->findings(new FragmentedOwnerBehavior, $sources));
    }

    public function testCopiedConcernAcrossFilesIncludesOwnerRequirements(): void
    {
        $first = $this->archive('Post');
        $second = str_replace('$active', '$enabled', $this->archive('Comment'));
        $findings = $this->findings(new RepeatedOwnerConcern, [$first, $second]);
        $this->assertCount(1, $findings);
        $this->assertSame(2, $findings[0]->value);
        $this->assertSame(1, $findings[0]->threshold);
        $this->assertSame('Domain\\Post', $findings[0]->class);
        $this->assertStringContainsString('concern (trait)', (string) $findings[0]->message);
        $this->assertStringContainsString('Required owner fields: archived', (string) $findings[0]->message);
        $this->assertStringContainsString('Domain\\Comment::restore()', (string) $findings[0]->message);
        $this->assertNotNull($findings[0]->line);
    }

    #[TestWith(['class'])]
    #[TestWith(['enum'])]
    #[TestWith(['interface'])]
    #[TestWith(['trait'])]
    public function testAmbiguousOwnersCannotProveCopiedBehavior(string $kind): void
    {
        $post = $this->archive('Post');
        $comment = $this->archive('Comment');
        $other = '<?php namespace Domain; '.$kind.' POST {}';
        $rule = new RepeatedOwnerConcern;
        self::assertSame([], $this->findings($rule, [$other.substr($post, strlen('<?php namespace Domain;')), $comment]));
        self::assertSame([], $this->findings($rule, [$post, $comment, $other]));
        self::assertSame([], $this->findings($rule, [$other, $comment, $post]));
        self::assertCount(1, $this->findings($rule, [$post, $comment, str_replace('Domain', 'Other', $other)]));
    }

    public function testCommentedEmptyStatementInsideCopiedConcern(): void
    {
        $body = 'if (! $this->archived) { $this->archived = true; }';
        $first = str_replace('$this->archived = true;', $body, $this->archive('Post'));
        $second = str_replace(['class Post', 'if (! $this->archived) {'], ['class Comment', 'if (! $this->archived) { /* reserved */;'], $first);
        self::assertCount(1, $this->findings(new RepeatedOwnerConcern, [$first, $second]));
    }

    public function testConcernThresholdsAndDifferentBehavior(): void
    {
        $first = $this->archive('Post');
        $second = $this->archive('Comment');
        $this->assertCount(0, $this->findings(new RepeatedOwnerConcern(minOwners: 3), [$first, $second]));
        $this->assertCount(0, $this->findings(new RepeatedOwnerConcern(minMethods: 4), [$first, $second]));
        $this->assertCount(0, $this->findings(new RepeatedOwnerConcern, [$first, str_replace('! $this->archived', '$this->archived', $second)]));
        $this->assertCount(0, $this->findings(new RepeatedOwnerConcern, [$first, str_replace('bool $active', 'int $active', $second)]));
    }

    #[DataProvider('concernBoundaries')]
    public function testConcernCounterexamples(string $change): void
    {
        $first = $this->archive('Post');
        $second = sprintf($change, $this->archive('Comment'));
        $this->assertCount(0, $this->findings(new RepeatedOwnerConcern, [$first, $second]));
    }

    public static function concernBoundaries(): \Iterator
    {
        yield 'single owner' => ['<?php namespace Other; class Unrelated {}'];
    }

    public function testAlreadySharedTraitDoesNotSuggestCopyExtraction(): void
    {
        $this->assertSame([], $this->findings(new RepeatedOwnerConcern, [<<<'PHP'
<?php
trait Archivable {
    public function archive(): void { $this->archived = true; }
    public function restore(): void { $this->archived = false; }
    public function isActive(): bool { return ! $this->archived; }
}
class Post { use Archivable; private bool $archived = false; }
class Comment { use Archivable; private bool $archived = false; }
PHP]));
    }

    public function testScatteredConcernReportsInterleavingButAcceptsGroupedMethods(): void
    {
        $source = $this->archive('Post');
        $source = str_replace('    public function restore()', '    public function title(): string { return "post"; }\n    public function restore()', $source);
        $source = str_replace('\\n', "\n", $source);

        $findings = $this->findings(new ScatteredOwnerConcern, [$source]);
        $this->assertCount(1, $findings);
        $this->assertSame(3, $findings[0]->value);
        $this->assertStringContainsString('Group these methods together', (string) $findings[0]->message);
        self::assertMatchesRegularExpression('/::archive\(\).*::restore\(\).*::isActive\(\)/s', (string) $findings[0]->message);
        $this->assertStringContainsString('Keep the behavior on Domain\\Post', (string) $findings[0]->message);
        $this->assertSame([], $this->findings(new ScatteredOwnerConcern, [$this->archive('Post')]));
    }

    #[DataProvider('uncertainOwners')]
    public function testUnresolvedOwnersDoNotProduceConcernAdvice(string $replacement): void
    {
        $source = str_replace('class Post', $replacement, $this->archive('Post'));
        $this->assertSame([], $this->findings(new ScatteredOwnerConcern, [$source]));
        $this->assertSame([], $this->findings(new RepeatedOwnerConcern, [$source, $this->archive('Comment')]));
    }

    public static function uncertainOwners(): \Iterator
    {
        yield 'inheritance' => ['class Post extends Unknown'];
        yield 'external contract' => ['class Post implements Unknown'];
        yield 'abstract class' => ['abstract class Post'];
    }

    public function testDetachedMethodsRetainTheirOwnSourcePositions(): void
    {
        $method = 'function run(Wallet $wallet, int $amount) { $wallet->setBalance($wallet->balance() - $amount); }';
        $code = '<?php class First { '.$method.' } class Second { '.$method.' }';
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse($code);
        $updates = DesignEvidence::collect($nodes)['updates'];

        self::assertSame(['run@1:'.strpos($code, $method), 'run@1:'.strrpos($code, $method)], array_column($updates, 'name'));
    }

    public function testSameLineConsumersKeepTheirDeclaringType(): void
    {
        $method = 'function run(\Domain\Post $post) { return $post->isPublished() && !$post->deleted; }';
        $code = '<?php namespace App; trait First { '.$method.' } trait Second { '.$method.' } enum State { '.$method.' }';
        $issues = $this->findings(new RepeatedForeignStateDecision, [$this->owner(), $code]);

        self::assertSame([3], array_column($issues, 'value'));
        foreach (['App\First::run', 'App\Second::run', 'App\State::run'] as $name) {
            self::assertStringContainsString($name.' at ', $issues[0]->message);
        }
    }

    public function testAnonymousConfigurationConsumersOnOneLineStayDistinct(): void
    {
        $method = 'function run(string $period) { $r = new \Domain\Report; $r->setPeriod($period); $r->setFormat("csv"); $r->download(); }';
        $code = '<?php '.str_repeat('new class { '.$method.' }; ', 3);
        $issues = $this->findings(new RepeatedConfigurationSequence, [$this->report(), $code]);

        self::assertSame([3], array_column($issues, 'value'));
        self::assertSame(3, substr_count($issues[0]->message, '{anonymous}@1:'));
    }

    public function testInterleavedQuestionsKeepSeparateConsumersInSourceOrder(): void
    {
        $source = <<<'PHP'
            <?php namespace App;
            use Domain\Post;
            function first(Post $p) { return $p->published && !$p->deleted; }
            function second(Post $p) { return $p->published && $p->deleted; }
            function third(Post $p) { return $p->published && !$p->deleted; }
            function fourth(Post $p) { return $p->published && $p->deleted; }
            PHP;

        $hits = $this->findings(new RepeatedForeignStateDecision(minConsumers: 2), [$this->owner(), $source]);
        self::assertSame([2, 2], array_column($hits, 'value'));
        self::assertMatchesRegularExpression('/first at .+:3; .+third at .+:5/', $hits[0]->message);
        self::assertMatchesRegularExpression('/second at .+:4; .+fourth at .+:6/', $hits[1]->message);
    }

    public function testRepeatedForeignQuestionCountsDistinctConsumersAndAliases(): void
    {
        $sources = [$this->owner()];
        foreach (['first', 'second', 'third'] as $name) {
            $sources[] = '<?php namespace App; use Domain\\Post as Article; function '.$name.'(Article $article): bool { $post = $article; return $post->isPublished() && ! $post->deleted; }';
        }

        $findings = $this->findings(new RepeatedForeignStateDecision, $sources);
        $this->assertCount(1, $findings);
        $this->assertSame(3, $findings[0]->value);
        $this->assertStringContainsString('named predicate on Domain\\Post', (string) $findings[0]->message);
        $this->assertStringContainsString('App\\third', (string) $findings[0]->message);
    }

    #[TestWith(['Post::class', 'Post::CLASS', 1])]
    #[TestWith(['Post::class', 'post::class', 0])]
    #[TestWith(['Post::DEFAULT_STATUS', 'post::DEFAULT_STATUS', 1])]
    public function testForeignDecisionPreservesClassStringSpelling(string $first, string $last, int $count): void
    {
        $owner = '<?php namespace Domain; class Post {
            public const DEFAULT_STATUS = "draft";
            public string $status;
            public bool $published;
        }';
        $consumers = '<?php namespace Domain;
            function first(Post $post): bool { return $post->published && $post->status === '.$first.'; }
            function second(Post $post): bool { return $post->published && $post->status === '.$last.'; }
        ';

        self::assertCount($count, $this->findings(new RepeatedForeignStateDecision(minConsumers: 2), [$owner, $consumers]));
    }

    #[TestWith(['$copy = $post; replace($post); return $copy->isPublished() && !$post->deleted;', 0])]
    #[TestWith(['$copy = $post; extract(["post" => $other]); return $copy->isPublished() && !$post->deleted;', 0])]
    #[TestWith(['$copy = $post; $name = "post"; $$name = $other; return $copy->isPublished() && !$post->deleted;', 0])]
    #[TestWith(['$copy = $post; replace($other); return $copy->isPublished() && !$post->deleted;', 1])]
    #[TestWith(['$alias = $post; return $post->isPublished() && !$alias->deleted;', 1])]
    #[TestWith(['$alias = $other; return $post->isPublished() && !$alias->deleted;', 0])]
    #[TestWith(['$alias = $post; $copy = $alias; return $copy->isPublished() && !$alias->deleted;', 1])]
    #[TestWith(['for (; $post->isPublished() && !$post->deleted; ) { break; }', 1])]
    #[TestWith(['for (; $post->isPublished() && !$post->deleted, false; ) { break; }', 0])]
    #[TestWith(['if ($post->isPublished() and !$post->deleted) {}', 1])]
    #[TestWith(['if ($post->published or $post->deleted) {}', 1])]
    public function testForeignDecisionPositionsAndReceiverIdentity(string $body, int $expected): void
    {
        $sources = [$this->owner()];
        foreach (['first', 'second', 'third'] as $name) {
            $sources[] = '<?php function '.$name.'(\\Domain\\Post $post, \\Domain\\Post $other) { '.$body.' }';
        }

        $this->assertCount($expected, $this->findings(new RepeatedForeignStateDecision, $sources));
    }

    #[DataProvider('foreignBoundaries')]
    public function testForeignQuestionBoundaries(string $expression, int $expected): void
    {
        $sources = [$this->owner()];
        foreach (['first', 'second', 'third'] as $name) {
            $sources[] = '<?php namespace App; function '.$name.'(\\Domain\\Post $post, \\Domain\\Post $other, bool $context): bool { return '.$expression.'; }';
        }

        $this->assertCount($expected, $this->findings(new RepeatedForeignStateDecision, $sources));
    }

    public static function foreignBoundaries(): \Iterator
    {
        yield 'known getters and fields' => ['$post->isPublished() && ! $post->deleted', 1];
        yield 'external context' => ['$post->isPublished() && $context', 0];
        yield 'two receivers' => ['$post->isPublished() && ! $other->deleted', 0];
        yield 'unknown getter' => ['$post->unknown() && ! $post->deleted', 0];
        yield 'effectful getter' => ['$post->touch() && ! $post->deleted', 0];
        yield 'getter arguments' => ['$post->isPublished(1) && ! $post->deleted', 0];
        yield 'single read' => ['$post->deleted', 0];
        yield 'nullsafe receiver' => ['$post?->isPublished() && ! $post->deleted', 0];
        yield 'dynamic member' => ['$post->{$context} && ! $post->deleted', 0];
    }

    public function testForeignQuestionDoesNotCountRepeatsInOneConsumer(): void
    {
        $source = '<?php function check(\\Domain\\Post $post): bool { if ($post->isPublished() && ! $post->deleted) {} if ($post->isPublished() && ! $post->deleted) {} return $post->isPublished() && ! $post->deleted; }';
        $this->assertSame([], $this->findings(new RepeatedForeignStateDecision, [$this->owner(), $source]));
    }

    public function testFluentOpportunityAcrossFilesPreservesSequenceEvidence(): void
    {
        $sources = [$this->report()];
        foreach (['first', 'second', 'third'] as $name) {
            $sources[] = $this->reportScenario($name);
        }

        $findings = $this->findings(new RepeatedConfigurationSequence, $sources);
        $this->assertCount(1, $findings);
        $this->assertSame(3, $findings[0]->value);
        $this->assertStringContainsString('setPeriod() -> setFormat() -> download()', (string) $findings[0]->message);
        $this->assertStringContainsString('fluent object', (string) $findings[0]->message);
        $this->assertStringContainsString('execution boundary', (string) $findings[0]->message);
        $this->assertSame([], $this->findings(new RepeatedConfigurationSequence(minOccurrences: 4), $sources));
    }

    #[TestWith(['/* format */ ;', 1])]
    #[TestWith(['logPeriod($period);', 0])]
    #[TestWith(['} else {', 0])]
    public function testConfigurationRequiresAdjacentOperationsInOneBlock(string $between, int $count): void
    {
        $sources = [$this->report(), $this->reportScenario('first'), $this->reportScenario('second')];
        $sources[] = '<?php function third(string $period) {
            if ($period) {
                $r = new \Domain\Report;
                $r->setPeriod($period);
                '.$between.'
                $r->setFormat("csv");
                $r->download();
            }
        }';

        self::assertCount($count, $this->findings(new RepeatedConfigurationSequence, $sources));
    }

    public function testSameLineScenariosStayDistinctAndCountEachConsumerOnce(): void
    {
        $sources = [$this->report()];
        $first = '$r = new \\Domain\\Report; $r->setPeriod($period); $r->setFormat("csv"); $r->download();';
        $second = '$r = new \\Domain\\Report; $r->setFormat("csv"); $r->setPeriod($period); $r->download();';
        foreach (['first', 'second', 'third'] as $name) {
            $sources[] = '<?php function '.$name.'(string $period): void { '.$first.$first.$second.' }';
        }

        $findings = $this->findings(new RepeatedConfigurationSequence, $sources);
        self::assertSame([3, 3], array_column($findings, 'value'));
        self::assertStringContainsString('setPeriod() -> setFormat() -> download()', $findings[0]->message);
        self::assertStringContainsString('setFormat() -> setPeriod() -> download()', $findings[1]->message);
    }

    #[DataProvider('configurationBoundaries')]
    public function testConfigurationCounterexamples(string $sequence): void
    {
        $sources = [$this->report()];
        foreach (['first', 'second', 'third'] as $name) {
            $sources[] = '<?php function '.$name.'(string $period): void { '.$sequence.' }';
        }

        $this->assertSame([], $this->findings(new RepeatedConfigurationSequence, $sources));
    }

    public static function configurationBoundaries(): \Iterator
    {
        yield 'already fluent' => ['$r = (new \\Domain\\Report)->setPeriod($period)->setFormat("csv")->download();'];
        yield 'no fresh instance' => ['$r->setPeriod($period); $r->setFormat("csv"); $r->download();'];
        yield 'receiver escapes' => ['$r = new \\Domain\\Report; $r->setPeriod($period); consume($r); $r->setFormat("csv"); $r->download();'];
        yield 'argument exposes receiver' => ['$r = new \\Domain\\Report; $r->setPeriod($r); $r->setFormat("csv"); $r->download();'];
        yield 'argument has effects' => ['$r = new \\Domain\\Report; $r->setPeriod(read()); $r->setFormat("csv"); $r->download();'];
        yield 'wrong argument count' => ['$r = new \\Domain\\Report; $r->setPeriod(); $r->setFormat("csv"); $r->download();'];
        yield 'one configuration call' => ['$r = new \\Domain\\Report; $r->setPeriod($period); $r->download();'];
        yield 'another object returned' => ['$r = new \\Domain\\Report; $r->setPeriod($period); $r->setFormat("csv"); return $other;'];
        yield 'unknown execution' => ['$r = new \\Domain\\Report; $r->setPeriod($period); $r->setFormat("csv"); $r->missing();'];
    }

    #[TestWith(['extract(["checker" => other()]);', 0])]
    #[TestWith(['replace($checker);', 0])]
    #[TestWith(['$unknown = lookup(); $unknown->replace($checker);', 0])]
    #[TestWith(['$name = "checker"; $$name = other();', 0])]
    #[TestWith(['$callback = function () { extract(["checker" => other()]); };', 1])]
    #[TestWith(['if (unknown()) { $checker = other(); }', 0])]
    #[TestWith(['foreach (others() as $post) {}', 0])]
    #[TestWith(['[$checker] = others();', 0])]
    #[TestWith(['$checker =& $replacement;', 0])]
    #[TestWith(['global $checker;', 0])]
    #[TestWith(['[$post->published] = [true];', 1])]
    #[TestWith(['if (unknown()) { $other = other(); }', 1])]
    #[TestWith(['$callback = function () { $checker = other(); };', 1])]
    #[TestWith(['$alias = $checker; $checker = $alias;', 1])]
    public function testFragmentedInvocationRequiresStableReceiverAndOwner(string $before, int $count): void
    {
        $sources = $this->fragmented();
        $sources[4] = str_replace('$checker->check', $before.' $checker->check', $sources[4]);

        self::assertCount($count, $this->findings(new FragmentedOwnerBehavior, $sources));
    }

    #[TestWith(['foreach (others() as $post) {}'])]
    #[TestWith(['[$post] = others();'])]
    #[TestWith(['$callback = function () use (&$post) { $post = other(); };'])]
    public function testForeignDecisionRejectsReboundOwner(string $before): void
    {
        $sources = [$this->owner()];
        foreach (['first', 'second', 'third'] as $name) {
            $sources[] = '<?php function '.$name.'(\\Domain\\Post $post): bool { '.$before.' return $post->isPublished() && ! $post->deleted; }';
        }

        self::assertSame([], $this->findings(new RepeatedForeignStateDecision, $sources));
    }

    #[TestWith(['extract(["post" => other()]); $post->published = true;', 0])]
    #[TestWith(['replace($post); $post->published = true;', 0])]
    #[TestWith(['$post->flags["live"][] = true;', 1])]
    #[TestWith(['$post->flags["live"]++;', 1])]
    #[TestWith(['[, [$post->published]] = [0, [true]];', 1])]
    #[TestWith(['foreach ([true] as $post->published) {}', 1])]
    #[TestWith(['$flags[$post->published] = true;', 0])]
    #[TestWith(['$copy = [$post->published];', 0])]
    #[TestWith(['$post = $post->replacement; $post->published = true;', 0])]
    #[TestWith(['foreach ($post->flags as $post) { $post->published = true; }', 0])]
    public function testFragmentedOperationRequiresAWrittenFieldOnTheOriginalOwner(string $body, int $count): void
    {
        $sources = $this->fragmented();
        $sources[0] = str_replace('public bool $published', 'public Post $replacement; public array $flags = []; public bool $published', $sources[0]);
        $sources[1] = str_replace('$post->published = true;', $body, $sources[1]);

        self::assertCount($count, $this->findings(new FragmentedOwnerBehavior, $sources));
    }

    #[TestWith(['$this->flags[] = true;', 1])]
    #[TestWith(['[$this->flags] = [[]];', 1])]
    #[TestWith(['foreach ([[]] as $this->flags) {}', 1])]
    #[TestWith(['$copy = $this->flags[0];', 0])]
    public function testCopiedConcernRequiresAnOwnerWrite(string $body, int $count): void
    {
        $sources = [];
        foreach (['Post', 'Comment'] as $name) {
            $sources[] = '<?php class '.$name.' {
                private array $flags = [];
                public function change(): void { '.$body.' }
                public function flags(): array { return $this->flags; }
                public function active(): bool { return $this->flags !== []; }
            }';
        }

        self::assertCount($count, $this->findings(new RepeatedOwnerConcern, $sources));
    }

    #[TestWith(['$post, true'])]
    #[TestWith(['$post, ...[true]'])]
    public function testFragmentedOperationRequiresOnlyTheOwnerArgument(string $arguments): void
    {
        $sources = $this->fragmented();
        $sources[4] = str_replace('check($post)', 'check('.$arguments.')', $sources[4]);

        self::assertSame([], $this->findings(new FragmentedOwnerBehavior, $sources));
    }

    #[TestWith(['/* stateless */', 1])]
    #[TestWith(['boot(); /* ready */', 0])]
    public function testFragmentedConstructorChecksExecutableStatements(string $body, int $count): void
    {
        $sources = $this->fragmented();
        $sources[1] = str_replace('class Publisher {', 'class Publisher { public function __construct() { '.$body.' }', $sources[1]);

        self::assertCount($count, $this->findings(new FragmentedOwnerBehavior, $sources));
    }

    public function testFragmentedOperationsRequireUsageAndExcludeContext(): void
    {
        $sources = $this->fragmented();
        $findings = $this->findings(new FragmentedOwnerBehavior, $sources);
        $this->assertCount(1, $findings);
        $this->assertSame(3, $findings[0]->value);
        $this->assertStringContainsString('methods on Domain\\Post', (string) $findings[0]->message);
        $this->assertStringContainsString('PublicationChecker::check()', (string) $findings[0]->message);
        $this->assertSame([], $this->findings(new FragmentedOwnerBehavior(minClasses: 4), $sources));
        $this->assertSame([], $this->findings(new FragmentedOwnerBehavior, array_slice($sources, 0, 4)));
        $sources[1] = str_replace('Post $post', 'Post $post, bool $context', $sources[1]);
        $this->assertSame([], $this->findings(new FragmentedOwnerBehavior, $sources));
    }

    public function testDuplicateTypeDeclarationsDoNotInventIndependentOwners(): void
    {
        $this->assertSame([], $this->findings(new RepeatedOwnerConcern, [$this->archive('Post'), $this->archive('Post')]));
    }

    public function testLiteralConfigurationAndReturnedExecutionAreRecognized(): void
    {
        $report = str_replace('    public function download()', '    public function includeTotals(): void { $this->totals = true; }
    public function download()', $this->report());
        $report = str_replace('private string $format;', 'private string $format; private bool $totals = false;', $report);

        $sources = [$report];
        foreach (['first', 'second', 'third'] as $name) {
            $source = str_replace('$r->download();', '$r->includeTotals(); return $r->download();', $this->reportScenario($name));
            $sources[] = $source;
        }

        $findings = $this->findings(new RepeatedConfigurationSequence, $sources);
        $this->assertCount(1, $findings);
        $this->assertStringContainsString('includeTotals() -> download()', (string) $findings[0]->message);
    }

    #[TestWith(['$this->period = $value; /* stored */', 'deliver($this->period, $this->format);', 1])]
    #[TestWith(['$this->period = $value;', 'return $this->format; /* getter */', 0])]
    #[TestWith(['$this->period = $value;', '$this->format = "csv"; /* more setup */', 0])]
    #[TestWith(['/* no setup */', 'deliver($this->period, $this->format);', 0])]
    public function testCommentsPreserveSetupAndExecutionRoles(string $setup, string $last, int $count): void
    {
        $report = str_replace(['$this->period = $value;', 'deliver($this->period, $this->format);'], [$setup, $last], $this->report());
        if (str_starts_with($last, 'return')) {
            $report = str_replace('download(): void', 'download(): string', $report);
        }
        $sources = [$report, $this->reportScenario('first'), $this->reportScenario('second'), $this->reportScenario('third')];

        self::assertCount($count, $this->findings(new RepeatedConfigurationSequence, $sources));
    }

    public function testConfigurationDoesNotMistakeEffectfulSettersForSetup(): void
    {
        $report = str_replace('$this->period = $value;', 'notify($value); $this->period = $value;', $this->report());
        $this->assertSame([], $this->findings(new RepeatedConfigurationSequence, [$report, $this->reportScenario('first'), $this->reportScenario('second'), $this->reportScenario('third')]));
        $sources = [$report];
        foreach (['first', 'second', 'third'] as $name) {
            $sources[] = str_replace([': void', '$r->download();'], ['', 'return $r;'], $this->reportScenario($name));
        }

        $this->assertSame([], $this->findings(new RepeatedConfigurationSequence, $sources));
    }

    public function testSetupOnlyFactoriesSuggestConstructionOnTheOwnerAcrossFiles(): void
    {
        $sources = [$this->report()];
        foreach (['Daily', 'Monthly', 'Annual'] as $name) {
            $sources[] = '<?php namespace Factories; use Domain\\Report as Document; final class '.$name.' {
                public function make(string $period): Document {
                    $r = new Document; $r->setPeriod($period); $r->setFormat("csv"); return $r;
                }
            }';
        }

        $rule = new RepeatedConfigurationSequence;
        $findings = $this->findings($rule, $sources);
        $this->assertCount(1, $findings);
        $this->assertSame(3, $findings[0]->value);
        $message = (string) $findings[0]->message;
        $this->assertStringContainsString('setPeriod() -> setFormat() -> return object', $message);
        $this->assertStringContainsString('setup-only factory classes', $message);
        foreach (['Daily', 'Monthly', 'Annual'] as $name) {
            $this->assertStringContainsString('Factories\\'.$name.'::make at ', $message);
        }

        $this->assertSame([], $this->findings($rule, array_slice($sources, 0, 3)));
        $this->assertSame([], $this->findings(new RepeatedConfigurationSequence(minConfigurationCalls: 3), $sources));
        $sources[3] = str_replace('$r->setPeriod($period); $r->setFormat("csv");', '$r->setFormat("csv"); $r->setPeriod($period);', $sources[3]);
        $this->assertSame([], $this->findings($rule, $sources));
    }

    public function testReturnedSetupDoesNotMergeWithExecutedSetup(): void
    {
        $sources = [$this->report(), $this->reportScenario('first'), $this->reportScenario('second')];
        $sources[] = str_replace([': void', '$r->download();'], ['', 'return $r;'], $this->reportScenario('third'));
        $this->assertSame([], $this->findings(new RepeatedConfigurationSequence, $sources));
    }

    #[DataProvider('returnedConfigurationBoundaries')]
    public function testReturnedConfigurationBoundaries(string $ending): void
    {
        $sources = [$this->report()];
        foreach (['first', 'second', 'third'] as $name) {
            $sources[] = '<?php function '.$name.'(string $period) {
                $r = new \\Domain\\Report; $r->setPeriod($period); '.$ending.'
            }';
        }

        $this->assertSame([], $this->findings(new RepeatedConfigurationSequence, $sources));
    }

    public static function returnedConfigurationBoundaries(): \Iterator
    {
        yield 'one setup step' => ['return $r;'];
        yield 'no returned object' => ['$r->setFormat("csv");'];
        yield 'returned alias' => ['$r->setFormat("csv"); $alias = $r; return $alias;'];
        yield 'escaped receiver' => ['consume($r); $r->setFormat("csv"); return $r;'];
        yield 'computed argument' => ['$r->setFormat(read()); return $r;'];
        yield 'different returned object' => ['$r->setFormat("csv"); return new \\Domain\\Report;'];
        yield 'getter before return' => ['$r->download(); return $r;'];
        yield 'branch boundary' => ['if ($period) { $r->setFormat("csv"); } return $r;'];
        yield 'unreachable setup' => ['return $r; $r->setFormat("csv"); return $r;'];
    }

    public function testCopiedMethodsOverDifferentStateContractsStaySeparate(): void
    {
        $second = str_replace('bool $archived = false', 'int $archived = 0', $this->archive('Comment'));
        $this->assertSame([], $this->findings(new RepeatedOwnerConcern, [$this->archive('Post'), $second]));
    }

    #[TestWith(['bool $archived = false', 'bool $archived = true', 0])]
    #[TestWith(['public function restore', 'final public function restore', 0])]
    #[TestWith(['public function restore', '#[Deprecated] public function restore', 0])]
    #[TestWith(['public function restore', 'public function restore', 1])]
    public function testMethodNamedStatePreservesOwnerContracts(string $from, string $to, int $expected): void
    {
        $first = str_replace('isActive', 'state', $this->archive('Post'));
        $second = str_replace(['isActive', $from], ['state', $to], $this->archive('Comment'));

        $this->assertCount($expected, $this->findings(new RepeatedOwnerConcern, [$first, $second]));
    }

    public function testReturningStateByReferenceChangesTheContract(): void
    {
        $getter = 'public function archived(): bool { return $this->archived; }';
        $first = str_replace('public function restore', $getter.' public function restore', $this->archive('Post'));
        $second = str_replace(['Post', 'function archived'], ['Comment', 'function &archived'], $first);

        $this->assertSame([], $this->findings(new RepeatedOwnerConcern, [$first, $second]));
    }

    #[TestWith(['#[Column("active")] private bool $archived = false;', '#[Column("hidden")] private bool $archived = false;'])]
    #[TestWith(['function __construct(#[Column("active")] private bool $archived) {}', 'function __construct(#[Column("hidden")] private bool $archived) {}'])]
    #[TestWith(['function __construct(private bool $archived) {}', 'function __construct(private bool &$archived) {}'])]
    public function testRepeatedConcernsRequireMatchingStorage(string $first, string $second): void
    {
        $field = 'private bool $archived = false;';
        $post = str_replace($field, $first, $this->archive('Post'));
        $comment = str_replace($field, $second, $this->archive('Comment'));
        self::assertSame([], $this->findings(new RepeatedOwnerConcern, [$post, $comment]));
        self::assertCount(1, $this->findings(new RepeatedOwnerConcern, [$post, str_replace('Post', 'Comment', $post)]));
    }

    public function testReorderedMethodsAreNotExactCopies(): void
    {
        $lines = explode("\n", $this->archive('Comment'));
        [$lines[2], $lines[3]] = [$lines[3], $lines[2]];

        $this->assertSame([], $this->findings(new RepeatedOwnerConcern, [$this->archive('Post'), implode("\n", $lines)]));
    }

    public function testGettersAndSettersAloneDoNotJustifyAConcern(): void
    {
        $source = '<?php class OWNER { private bool $value = false; public function set(bool $value): void { $this->value = $value; } public function get(): bool { return $this->value; } public function clear(): void { $this->value = false; } }';
        $this->assertSame([], $this->findings(new RepeatedOwnerConcern, [str_replace('OWNER', 'First', $source), str_replace('OWNER', 'Second', $source)]));
    }

    public function testUnknownLinksPreventScatteredConcernAdvice(): void
    {
        $source = str_replace('    public function restore()', '    public function other(): void { $this->{$member}(); }
    public function restore()', $this->archive('Post'));
        $this->assertSame([], $this->findings(new ScatteredOwnerConcern, [$source]));
    }

    public function testMultipleAliasesAndReassignmentsDoNotCreateForeignQuestions(): void
    {
        $sources = [$this->owner()];
        foreach (['first', 'second', 'third'] as $name) {
            $sources[] = '<?php function '.$name.'(\\Domain\\Post $post): bool { $alias = $post; if (unknown()) { $alias = other(); } return $alias->isPublished() && ! $alias->deleted; }';
        }

        $this->assertSame([], $this->findings(new RepeatedForeignStateDecision, $sources));
    }

    public function testNestedFunctionsRemainIndependentFromOuterReceiverBindings(): void
    {
        $sources = [$this->owner()];
        foreach (['first', 'second', 'third'] as $name) {
            $sources[] = '<?php function '.$name.'(\\Domain\\Post $post): void { $predicate = function () { return $post->isPublished() && ! $post->deleted; }; }';
        }

        $this->assertSame([], $this->findings(new RepeatedForeignStateDecision, $sources));
    }

    public function testPropertyHooksAndUnknownExternalOwnersStayUnknown(): void
    {
        $owner = str_replace('public bool $deleted = false;', 'public bool $deleted { get => false; }', $this->owner());
        $sources = [$owner];
        foreach (['first', 'second', 'third'] as $name) {
            $sources[] = '<?php function '.$name.'(\\Domain\\Post $post): bool { return $post->isPublished() && ! $post->deleted; }';
        }

        $this->assertSame([], $this->findings(new RepeatedForeignStateDecision, $sources));
        $this->assertSame([], $this->findings(new RepeatedForeignStateDecision, array_slice($sources, 1)));
    }

    public function testFragmentedClassesWithStateOrConstructorEffectsStaySeparate(): void
    {
        $sources = $this->fragmented();
        $sources[1] = str_replace('class Publisher {', 'class Publisher { private int $calls = 0;', $sources[1]);
        $this->assertSame([], $this->findings(new FragmentedOwnerBehavior, $sources));
        $sources = $this->fragmented();
        $sources[1] = str_replace('class Publisher {', 'class Publisher { public function __construct() { connect(); }', $sources[1]);
        $this->assertSame([], $this->findings(new FragmentedOwnerBehavior, $sources));
    }

    public function testFactsAreScalarAndCollectionIsOptional(): void
    {
        $files = $this->files([$this->archive('Post')]);

        try {
            $collector = new FactCollector;
            $without = $collector->collect($files[0], []);
            $this->assertSame([], $without->metrics['ownerDesign']);
            $with = $collector->collect($files[0], ['ownerDesign']);
            $this->assertScalarEvidence($with->metrics['ownerDesign']);
        } finally {
            array_map(unlink(...), $files);
        }
    }

    private function assertScalarEvidence(mixed $value): void
    {
        $this->assertIsNotObject($value);
        if (is_array($value)) {
            foreach ($value as $item) {
                $this->assertScalarEvidence($item);
            }
        }
    }

    public function testCatalogAndStandardConfigEnableOwnerChecks(): void
    {
        foreach ($this->rules() as $rule) {
            $definition = RuleCatalog::definitions()[$rule->id()];
            $this->assertTrue($definition['standard'] ?? true);
            $this->assertSame('warning', $definition['severity']);
            $this->assertArrayHasKey($rule->id(), RuleCatalog::standardDefinitions());
            $this->assertStringContainsString('new '.(new \ReflectionClass($rule))->getShortName().'(', SodaInitFileEmitter::emit());
        }
    }

    #[DataProvider('invalidThresholds')]
    public function testInvalidThresholdsFailImmediately(string $class, array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);
        new $class(...$arguments);
    }

    public static function invalidThresholds(): \Iterator
    {
        yield [RepeatedOwnerConcern::class, ['minMethods' => 2]];
        yield [RepeatedOwnerConcern::class, ['minOwners' => 1]];
        yield [ScatteredOwnerConcern::class, ['minMethods' => 2]];
        yield [FragmentedOwnerBehavior::class, ['minClasses' => 1]];
        yield [RepeatedForeignStateDecision::class, ['minConsumers' => 1]];
        yield [RepeatedConfigurationSequence::class, ['minOccurrences' => 1]];
        yield [RepeatedConfigurationSequence::class, ['minConfigurationCalls' => 1]];
    }

    public function testAllFiveRulesRecognizeTheDocumentedScenarioThroughRunner(): void
    {
        $path = __DIR__.'/../fixtures/design/owner-opportunities.php';
        $result = (new Runner)->check([$path], Soda::configure()->with($this->rules())->checks());
        $actual = $result->violations->map(fn ($violation): string => $violation->rule)->sort()->values()->all();
        $expected = array_map(fn (Check $rule): string => $rule->id(), $this->rules());
        sort($expected);
        $this->assertSame($expected, $actual);
        foreach ($result->violations as $violation) {
            $this->assertSame($path, $violation->file);
            $this->assertGreaterThan(1, $violation->line);
            $this->assertStringContainsString('owner-opportunities.php:', (string) $violation->message);
        }
    }

    public function testConcernAndFluentRefactoringPreservesScenarioBehavior(): void
    {
        $directory = __DIR__.'/../fixtures/design/';
        require_once $directory.'owner-opportunities.php';
        require_once $directory.'owner-refactored.php';
        $before = new Post;
        $after = new \OwnerRefactored\Post;
        foreach (['archive', 'restore'] as $operation) {
            $before->$operation();
            $after->$operation();
            $this->assertSame($before->isActive(), $after->isActive());
        }

        (new Publisher)->publish($before);
        $after->publish();
        $this->assertSame((new PublicationChecker)->check($before), $after->isPubliclyVisible());
        (new Unpublisher)->unpublish($before);
        $after->unpublish();
        $this->assertSame((new PublicationChecker)->check($before), $after->isPubliclyVisible());
        $this->assertSame(\OwnerOpportunities\daily('today'), \OwnerRefactored\daily('today'));
        $this->assertSame(\OwnerOpportunities\monthly('month'), \OwnerRefactored\monthly('month'));
        $this->assertSame(\OwnerOpportunities\annual('year'), \OwnerRefactored\annual('year'));
        $result = (new Runner)->check([$directory.'owner-refactored.php'], Soda::configure()->with($this->rules())->checks());
        $this->assertCount(0, $result->violations);
    }

    public function testRunnerAndJsonCarryTheOptionalDiagnostic(): void
    {
        $files = $this->files([$this->archive('Post'), $this->archive('Comment')]);

        try {
            $result = (new Runner)->check($files, Soda::configure()->with([new RepeatedOwnerConcern])->checks());
            $this->assertCount(1, $result->violations);
            $row = $result->violations->first()->toArray();
            $this->assertSame('repeated_owner_concern', $row['rule']);
            $this->assertSame($files[0], $row['file']);
            $this->assertIsInt($row['line']);
            $this->assertStringContainsString($files[1], (string) $row['message']);
        } finally {
            array_map(unlink(...), $files);
        }
    }

    private function rules(): array
    {
        return [new RepeatedOwnerConcern, new ScatteredOwnerConcern, new FragmentedOwnerBehavior, new RepeatedForeignStateDecision, new RepeatedConfigurationSequence];
    }

    private function findings(Check $rule, array $sources): array
    {
        $files = $this->files($sources);
        $project = new ProjectFacts;

        try {
            foreach ($files as $file) {
                $facts = (new FactCollector)->collect($file, $rule->requiredAnalyses());
                $project->add($facts);
            }

            return iterator_to_array($rule->checkProject($project));
        } finally {
            array_map(unlink(...), $files);
        }
    }

    private function files(array $sources): array
    {
        $files = [];
        foreach ($sources as $source) {
            $file = tempnam(sys_get_temp_dir(), 'soda-owner-');
            $this->assertIsString($file);
            file_put_contents($file, $source);
            $files[] = $file;
        }

        return $files;
    }

    private function archive(string $name): string
    {
        return '<?php namespace Domain; class '.$name.<<<'PHP'
 {
    private bool $archived = false;
    public function archive(): void { $this->archived = true; }
    public function restore(): void { $this->archived = false; }
    public function isActive(bool $active = true): bool { return $active && ! $this->archived; }
}
PHP;
    }

    private function owner(): string
    {
        return <<<'PHP'
<?php namespace Domain;
class Post {
    public bool $published = false;
    public bool $deleted = false;
    public function isPublished(): bool { return $this->published; }
    public function touch(): bool { $this->published = true; return $this->published; }
}
PHP;
    }

    private function report(): string
    {
        return <<<'PHP'
<?php namespace Domain;
class Report {
    private string $period;
    private string $format;
    public function setPeriod(string $value): void { $this->period = $value; }
    public function setFormat(string $value): void { $this->format = $value; }
    public function download(): void { deliver($this->period, $this->format); }
}
PHP;
    }

    private function reportScenario(string $name): string
    {
        return '<?php function '.$name.'(string $period): void { $r = new \\Domain\\Report; $r->setPeriod($period); $r->setFormat("csv"); $r->download(); }';
    }

    private function fragmented(): array
    {
        return [
            $this->owner(),
            '<?php namespace Domain; class Publisher { public function publish(Post $post): void { $post->published = true; } }',
            '<?php namespace Domain; class Unpublisher { public function unpublish(Post $post): void { $post->published = false; } }',
            '<?php namespace Domain; class PublicationChecker { public function check(Post $post): bool { return $post->published && ! $post->deleted; } }',
            '<?php namespace App; function run(\\Domain\\Post $post, \\Domain\\Publisher $publisher, \\Domain\\Unpublisher $unpublisher, \\Domain\\PublicationChecker $checker): void { $publisher->publish($post); $unpublisher->unpublish($post); $checker->check($post); }',
        ];
    }
}
