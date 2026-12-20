<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Rules\Design\DuplicateMethods;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class DuplicateMethodsTest extends TestCase
{
    private const METHOD = <<<'PHP'
        public function total(array $items, int $min): int {
            $sum = 0;
            foreach ($items as $item) {
                if ($item >= $min) { $sum += $item; }
            }
            return $sum;
        }
        PHP;

    private const LOOKUP = <<<'PHP'
        public function matches(array $items): bool {
            foreach ($items as $item) {
                if ($item->where('user_id', $this->user_id)->exists()) {
                    return true;
                }
            }
            return false;
        }
        PHP;

    #[DataProvider('owners')]
    public function testAdviceDependsOnWhereTheDecisionsLive(array $methods, string $advice): void
    {
        $result = (new Runner)->check($this->files($methods), [new DuplicateMethods]);
        self::assertCount(1, $result->violations);
        self::assertStringContainsString($advice, $result->violations->first()->message);
    }

    public static function owners(): iterable
    {
        $pair = self::METHOD.str_replace('total(', 'subtotal(', self::METHOD);
        $static = str_replace('$sum = 0', '$sum = static::BASE', self::METHOD);

        yield 'comments at block ends' => [['Cart' => self::METHOD, 'Order' => str_replace('}', '/* done */ }', self::METHOD)], 'which results each caller uses'];
        yield 'same owner' => [['Cart' => $pair], 'private method'];
        yield 'inputs only' => [['Cart' => self::METHOD, 'Order' => self::METHOD], 'which results each caller uses'];
        yield 'instance' => [['Cart' => self::LOOKUP, 'Order' => self::LOOKUP], 'owner contract'];
        yield 'late binding' => [['Cart' => $static, 'Order' => $static], 'owner contract'];
    }

    public function testValidationMayHaveNoReturnValueOrUnusedBranch(): void
    {
        $body = <<<'PHP'
            public function validate(array $items): void {
                foreach ($items as $item) {
                    if (! $item->valid()) {
                        throw new InvalidArgumentException();
                    }
                }
            }
            PHP;
        $files = $this->files(['Cart' => $body, 'Order' => $body]);
        $results = (new Runner)->check($files, [new DuplicateMethods(similarity: 100)])->violations;
        self::assertCount(1, $results);
        self::assertStringStartsWith('Minimum pairwise similarity: 100%. ', $results->first()->message);
        self::assertStringNotContainsString('Remove unused branches', $results->first()->message);
    }

    #[TestWith(['foreach'])]
    #[TestWith(['if'])]
    public function testCommentedEmptyStatementsDoNotChangeTheFingerprint(string $before): void
    {
        $other = str_replace($before, '/* reserved */; '.$before, self::METHOD);
        $files = $this->files(['First' => self::METHOD, 'Second' => $other]);
        $findings = (new Runner)->check($files, [new DuplicateMethods(similarity: 100)])->violations;
        self::assertSame(['duplicate_methods'], $findings->pluck('rule')->all());
    }

    public function testInterleavedCopiesKeepTheirOrderAndMinimumScore(): void
    {
        $other = str_replace('user_id', 'team_id', self::LOOKUP);
        $files = $this->files(['First' => self::LOOKUP, 'Second' => $other, 'Third' => self::LOOKUP, 'Fourth' => $other]);
        $hits = (new Runner)->check($files, [new DuplicateMethods(minOccurrences: 3)])->violations;
        self::assertCount(1, $hits);
        self::assertSame('Third', $hits->first()->class);
        self::assertSame(3, $hits->first()->value);
        self::assertStringStartsWith('Minimum pairwise similarity: 92%. Differences: user_id → team_id.', $hits->first()->message);

        $exact = (new Runner)->check($files, [new DuplicateMethods(similarity: 100)])->violations;
        self::assertSame(['Third', 'Fourth'], $exact->pluck('class')->all());
    }

    public function testGroupsAdaptedFieldsAndFiltersBeforeCounting(): void
    {
        $other = str_replace('user_id', 'team_id', self::LOOKUP);
        $files = $this->files(['Users' => self::LOOKUP, 'Teams' => $other, 'Other' => self::LOOKUP]);
        $runner = new Runner;
        $results = $runner->check($files, [new DuplicateMethods(minOccurrences: 3)])->violations;
        self::assertCount(1, $results);
        self::assertStringStartsWith('Minimum pairwise similarity: 92%. Differences: user_id → team_id. ', $results->first()->message);
        self::assertStringContainsString('user_id → team_id', $results->first()->message);
        self::assertSame($files[2], $results->first()->file);
        self::assertSame(1, $results->first()->threshold);
        self::assertSame(2, $results->first()->value);

        foreach (['Users', 'Other::matches', 'Te*::match*', '*::MATCHES'] as $mask) {
            self::assertTrue($runner->check($files, [new DuplicateMethods(minOccurrences: 3, ignore: [$mask])])->isPassing());
        }

        self::assertTrue($runner->check($files, [new DuplicateMethods(similarity: 93, minOccurrences: 3)])->isPassing());
        self::assertTrue($runner->check($files, [new DuplicateMethods(minNodes: 100)])->isPassing());
    }

    public function testSimilarityMustHoldBetweenEveryPair(): void
    {
        $method = str_replace("where('user_id', \$this->user_id)", 'filter($this->user, $this->team)', self::LOOKUP);
        $files = $this->files([
            'Base'   => $method,
            'First'  => str_replace('->user', '->account', $method),
            'Second' => str_replace('->team', '->group', $method),
        ]);
        $runner = new Runner;
        $results = $runner->check($files, [new DuplicateMethods(similarity: 95)])->violations;
        self::assertCount(1, $results);
        self::assertSame(1, $results->first()->value);
        self::assertTrue($runner->check($files, [new DuplicateMethods(similarity: 95, minOccurrences: 3)])->isPassing());
    }

    #[DataProvider('changedRoles')]
    public function testPropertyRolesSurviveRenaming(string $arguments): void
    {
        $range = str_replace("where('user_id', \$this->user_id)", 'between($this->start, $this->end)', self::LOOKUP);
        $other = str_replace('$this->start, $this->end', $arguments, $range);
        $files = $this->files(['Original' => $range, 'Changed' => $other]);

        $runner = new Runner;
        $rule = new DuplicateMethods(similarity: 1);
        self::assertTrue($runner->check($files, [$rule])->isPassing());
        self::assertTrue($runner->check(array_reverse($files), [$rule])->isPassing());
    }

    public static function changedRoles(): iterable
    {
        yield 'swapped bounds' => ['$this->end, $this->start'];
        yield 'one bound twice' => ['$this->start, $this->start'];
        yield 'renamed and collapsed' => ['$this->limit, $this->limit'];
    }

    public function testFindsTheSameTransactionForDifferentTypes(): void
    {
        $source = <<<'PHP'
            function sync(Person $owner): Person {
                return $owner->transaction(function () use ($owner): Person {
                    foreach ($owner->records as $record) {
                        if ($record->active) { $record->save(); }
                    }
                    $owner->refresh();
                    return $owner;
                });
            }
            PHP;
        $files = $this->files(['People' => $source, 'Devices' => str_replace('Person', 'Device', $source)]);
        self::assertCount(1, (new Runner)->check($files, [new DuplicateMethods])->violations);
    }

    #[TestWith(['?Person', 'Person|null', 1, 100])]
    #[TestWith(['?Person', '?Device', 1])]
    #[TestWith(['Person|null', 'Device|null', 1])]
    #[TestWith(['?Person', 'null|Device', 1])]
    #[TestWith(['?Person', 'Device', 0])]
    #[TestWith(['Person|Group', 'Device|Group', 0])]
    public function testNullableModelRoles(string $left, string $right, int $expected, int $similarity = 1): void
    {
        $method = <<<'PHP'
            function select(Model $owner, array $items): Model {
                foreach ($items as $item) {
                    if ($item === $owner) { return $item; }
                }
                return $owner;
            }
            PHP;
        $files = $this->files([
            'People'  => str_replace('Model', $left, $method),
            'Devices' => str_replace('Model', $right, $method),
        ]);

        foreach ([$files, array_reverse($files)] as $paths) {
            self::assertCount($expected, (new Runner)->check($paths, [new DuplicateMethods(similarity: $similarity)])->violations);
        }
    }

    public function testInversionsCannotBeEnabledByLoweringSimilarity(): void
    {
        $inverse = str_replace('if ($item', 'if (! $item', self::LOOKUP);
        $files = $this->files([
            'Original' => self::LOOKUP,
            'Negative' => $inverse,
            'Opposite' => str_replace('exists()', 'missing()', self::LOOKUP),
            'Boolean'  => str_replace('return true', 'return false', self::LOOKUP),
            'Passes'   => str_replace('if ($item', '$valid = $this->passes(); if ($valid && $item', self::LOOKUP),
            'Fails'    => str_replace('if ($item', '$valid = $this->fails(); if ($valid && $item', self::LOOKUP),
            'Greater'  => self::METHOD,
            'Less'     => str_replace('>=', '<', self::METHOD),
        ]);
        self::assertTrue((new Runner)->check($files, [new DuplicateMethods(similarity: 1)])->isPassing());
    }

    public function testReusingTheReceiverVariableDoesNotMakeAPredicateAdaptable(): void
    {
        $source = <<<'PHP'
            function check($account, $enabled) {
                $account = $account->isActive();
                if (!$enabled) { return false; }
                if (!$account) { return false; }
                return true;
            }
            PHP;
        $files = $this->files(['Active' => $source, 'Blocked' => str_replace('isActive', 'isBlocked', $source)]);

        self::assertTrue((new Runner)->check($files, [new DuplicateMethods(similarity: 1)])->isPassing());
    }

    public function testBracedNullsafeNamesMatchOrdinaryIdentifiers(): void
    {
        $source = str_replace(['$item->where', '$this->user_id'], ['$item?->where', '$item?->user_id'], self::LOOKUP);
        $files = $this->files([
            'Users'    => $source,
            'Braced'   => str_replace(['?->where', '?->user_id'], ['?->{"where"}', '?->{"user_id"}'], $source),
            'Required' => str_replace('?->', '->', $source),
        ]);

        $findings = (new Runner)->check($files, [new DuplicateMethods(similarity: 100)])->violations;

        self::assertSame(['Braced'], $findings->pluck('class')->all());
    }

    #[TestWith(['?->team_id'])]
    #[TestWith(['?->{"team_id"}'])]
    public function testNullsafeFieldsRemainAdaptableWithoutChangingTheOperator(string $field): void
    {
        $source = str_replace(['$item->where', '$this->user_id'], ['$item?->where', '$item?->user_id'], self::LOOKUP);
        $files = $this->files([
            'Users'    => $source,
            'Teams'    => str_replace(['?->user_id', "'user_id'"], [$field, "'team_id'"], $source),
            'Required' => str_replace('?->', '->', $source),
        ]);

        $hits = (new Runner)->check($files, [new DuplicateMethods])->violations;
        self::assertCount(1, $hits);
        self::assertSame(1, $hits->first()->value);
        self::assertStringContainsString('user_id → team_id', $hits->first()->message);
    }

    #[TestWith(['->', '->'])]
    #[TestWith(['?->', '->'])]
    #[TestWith(['->', '?->'])]
    #[TestWith(['?->', '?->'])]
    public function testReassignmentReadsThePreviousRelationBeforeReplacingIt(string $relation, string $receiver): void
    {
        $source = <<<'PHP'
            function publish($owner) {
                $items = $owner->articles();
                $items = $items->get();
                foreach ($items as $item) {
                    if ($item->active) { $item->publish(); }
                }
            }
            PHP;
        $source = str_replace(['->articles', '->get'], [$relation.'articles', $receiver.'get'], $source);
        $files = $this->files(['Articles' => $source, 'Books' => str_replace('articles', 'books', $source)]);

        self::assertCount(1, (new Runner)->check($files, [new DuplicateMethods])->violations);
    }

    #[TestWith(['->articles', '->books'])]
    #[TestWith(['->articles', '->{"books"}'])]
    #[TestWith(['?->articles', '?->{"books"}'])]
    public function testAdaptsRelationsUsedAsReceivers(string $first, string $second): void
    {
        $source = <<<'PHP'
            function detach($owner) {
                $links = $owner->articles();
                foreach ($links->get() as $item) {
                    $links->detach($item->id);
                    if ($item->active) { continue; }
                    $item->delete();
                }
            }
            PHP;
        $files = $this->files([
            'Articles' => str_replace('->articles', $first, $source),
            'Books'    => str_replace('->articles', $second, $source),
        ]);
        self::assertCount(1, (new Runner)->check($files, [new DuplicateMethods])->violations);
        self::assertTrue((new Runner)->check($files, [new DuplicateMethods(similarity: 100)])->isPassing());
    }

    #[DataProvider('invalidOptions')]
    public function testRejectsInvalidConfiguration(array $options): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new DuplicateMethods(...$options);
    }

    public static function invalidOptions(): iterable
    {
        yield [['ignore' => ["App*\0hidden"]]];
        yield [['ignore' => [str_repeat('*', PHP_MAXPATHLEN)]]];
        yield [['similarity' => 0]];
        yield [['similarity' => 101]];
        yield [['minNodes' => 0]];
        yield [['minOccurrences' => 1]];
        yield [['ignore' => ['']]];
    }

    public function testReportsOneGroupAcrossFilesAndHonorsExclusions(): void
    {
        $renamed = str_replace(['total', '$items', '$sum'], ['amount', '$rows', '/* local */ $value'], self::METHOD);
        $files = $this->files(['First' => self::METHOD, 'Second' => $renamed, 'Third' => self::METHOD]);

        $runner = new Runner;
        $rule = new DuplicateMethods;
        $results = $runner->check($files, [$rule])->violations;
        self::assertCount(1, $results);
        $finding = $results->first();
        self::assertSame('duplicate_methods', $finding->rule);
        self::assertSame(2, $finding->value);
        self::assertSame(0, $finding->threshold);
        self::assertSame($files[1], $finding->file);
        self::assertSame('Second', $finding->class);
        self::assertSame('amount', $finding->method);
        self::assertSame(3, $finding->line);
        self::assertStringContainsString('First::total at '.$files[0].':3', $finding->message);
        self::assertStringContainsString('Third::total', $finding->message);
        self::assertTrue($runner->check($files, [$rule->exclude([$files[0], $files[2]])])->isPassing());
    }

    public function testRecognizesRepeatedPredicatesWithinOneClass(): void
    {
        $method = 'function detect($x) { return match (true) { is_int($x) => 1, $x === null => 2, default => 3 }; }';
        $files = $this->files(['Format' => $method.str_replace('detect', 'guess', $method)]);

        $results = (new Runner)->check($files, [new DuplicateMethods])->violations;
        self::assertCount(1, $results);
        self::assertSame(1, $results->first()->value);
    }

    #[DataProvider('boundaries')]
    public function testRejectsUnrelatedOrAmbiguousMethods(string $first, string $second): void
    {
        $files = $this->files(['First' => $first, 'Second' => $second]);
        self::assertTrue((new Runner)->check($files, [new DuplicateMethods])->isPassing());
    }

    public static function boundaries(): iterable
    {
        foreach (['>=' => '>', '0' => '1', '+= $item' => '+= $min', 'int $min' => 'float $min', 'public' => 'private'] as $from => $to) {
            yield $to => [self::METHOD, str_replace((string) $from, $to, self::METHOD)];
        }

        foreach (['__LINE__', 'compact("item")', '$$item', '(fn () => 1)()', '$_GET["value"]'] as $expression) {
            $method = str_replace('0', $expression, self::METHOD);
            yield $expression => [$method, $method];
        }

        foreach (['static $count = 0;', 'global $count;', 'include "local.php";', '$callable();'] as $statement) {
            $method = str_replace('$sum = 0;', $statement.' $sum = 0;', self::METHOD);
            yield $statement => [$method, $method];
        }

        $default = str_replace('int $min', 'int $min = __LINE__', self::METHOD);
        yield 'location in default' => [$default, $default];

        $lookup = 'function label($x) { return match ($x) { 1 => "a", 2 => "b", default => "" }; }';
        yield 'lookup table' => [$lookup, $lookup];
        yield 'call targets' => [str_replace('0', 'start()', self::METHOD), str_replace('0', 'end()', self::METHOD)];
        $guard = 'function skip($x) { if (!$x) { return; } send($x); }';
        yield 'single guard' => [$guard, $guard];
    }

    #[TestWith(['\\Library\\compact("item")'])]
    #[TestWith(['compact(...)'])]
    public function testQualifiedSnapshotOrCallableDoesNotExposeLocalVariables(string $expression): void
    {
        $method = str_replace('0', $expression, self::METHOD);
        $files = $this->files(['First' => $method, 'Second' => $method]);
        self::assertCount(1, (new Runner)->check($files, [new DuplicateMethods])->violations);
    }

    private function files(array $methods): array
    {
        foreach ($methods as $class => $method) {
            $file = tempnam(sys_get_temp_dir(), 'soda-copy-');
            self::assertIsString($file);
            file_put_contents($file, "<?php\nclass $class {\n$method\n}");
            $this->paths[] = $file;
        }

        return $this->paths;
    }

    private array $paths = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->paths);
    }
}
