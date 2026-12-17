<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\FactCollector;
use Cosmira\Soda\Analysis\InheritedParameterContracts;
use Cosmira\Soda\Analysis\NativeStreamContract;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Rules\Structure\MaxArguments;
use Cosmira\Soda\Tests\ParsesPhpSnippets;
use PhpParser\Node\FunctionLike;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class MaxArgumentsContractTest extends TestCase
{
    use ParsesPhpSnippets;

    public function testRepeatedWritesRemainGroupedByField(): void
    {
        $nodes = $this->parseSnippet(<<<'PHP'
            class Target {
                function __construct(private $id) {}
                function change($a, $b) {
                    $this->id = $a;
                    $this->other = $a;
                    $this->id = $b;
                }
            }
            PHP);
        $nodes = (new NodeTraverser(new NameResolver, new ParentConnectingVisitor))->traverse($nodes);
        $flows = InheritedParameterContracts::collect($nodes)['target']['fieldFlows'];

        self::assertSame(['id' => 2, 'other' => 1], array_map(count(...), $flows['change']['writes']));
        self::assertTrue($flows['__construct']['writes']['id'][0]['constructor']);
    }

    public function testOnlyExactConfiguredExternalSignaturesAreExempt(): void
    {
        $source = <<<'PHP'
<?php
namespace App;
trait Relations {
    protected function newBelongsToMany($query, $parent, $table, $foreign, $related, $parentKey, $relatedKey, $name = null) {}
    protected function sync($query, $parent, $table, $foreign, $related, $parentKey, $relatedKey, $mode, $batch) {}
}
class OwnModel extends FrameworkModel {
    #[\Override]
    protected function newBelongsToMany($query, $parent, $table, $foreign, $related, $parentKey, $relatedKey, $name = null) {}
}
PHP;
        self::assertCount(3, $this->findings($source));
        self::assertCount(3, $this->findings($source, ['newBelongsToMany', 'FrameworkModel::newBelongsToMany']));
        $findings = $this->findings($source, ['\APP\RELATIONS::NEWBELONGSTOMANY']);
        self::assertSame(['App\Relations::sync', 'App\OwnModel::newBelongsToMany'], array_column($findings, 'method'));
        self::assertSame([9, 8], array_column($findings, 'value'));
        self::assertSame([3, 3], array_column($findings, 'threshold'));
    }

    public function testAnExplicitInheritedConstructorContractDoesNotExemptOtherConstructors(): void
    {
        $source = '<?php namespace App;
            class Relation extends FrameworkRelation { function __construct($a, $b, $c, $d) {} }
            class Worker { function __construct($a, $b, $c, $d) {} }
        ';
        $findings = $this->findings($source, ['App\Relation::__construct']);
        self::assertCount(1, $findings);
        self::assertSame('App\Worker::__construct', $findings[0]->method);
    }

    public function testNativeStreamRegistrationPreservesOnlyProtocolArity(): void
    {
        $registration = 'public static function register() { stream_wrapper_register("test", __CLASS__); }';
        self::assertSame([], $this->findings('<?php class Stream { public function stream_open($path, $mode, $options, &$opened) {} '.$registration.' }'));
        self::assertCount(1, $this->findings('<?php class Stream { public function stream_open($path, $mode, $options, &$opened) {} }'));
        self::assertCount(1, $this->findings('<?php class Stream { public function stream_open($path, $mode, $options, &$opened, $extra) {} '.$registration.' }'));
    }

    public function testOnlyTheClassArgumentRegistersANativeHook(): void
    {
        $source = '<?php class Stream { public function stream_open($path, $mode, $options, &$opened) {} } ';
        self::assertSame([], $this->findings($source.'stream_wrapper_register(class: Stream::class, protocol: "test");'));
        self::assertSame([], $this->findings($source.'stream_register_wrapper("demo", Stream::class);'));
        self::assertCount(1, $this->findings($source.'stream_wrapper_register(class: Other::class, protocol: Stream::class);'));
        self::assertCount(1, $this->findings($source.'stream_wrapper_register("test", Stream::NAME);'));
        self::assertCount(1, $this->findings($source.'stream_wrapper_register(...);'));
        self::assertCount(1, $this->findings($source.'stream_wrapper_register("test", $class);'));
        self::assertCount(1, $this->findings($source.'stream_wrapper_register(...$arguments);'));
    }

    public function testConditionalRegistrationFunctionCannotProveANativeContract(): void
    {
        $source = '<?php namespace App;
            if (enabled()) { function stream_wrapper_register(...$args) { return $args; } }
            class Stream { public function stream_open($path, $mode, $options, &$opened) {} } ';
        $call = 'stream_wrapper_register("demo", Stream::class);';

        self::assertCount(1, $this->findings($source.$call));
        self::assertSame([], $this->findings($source.'\\'.$call));
    }

    #[TestWith(['use function stream_wrapper_register as bind;', 'bind', 'Stream::class', 4])]
    #[TestWith(['use App\Stream as Wrapper;', 'stream_register_wrapper', 'Wrapper::class', 4])]
    #[TestWith(['', 'stream_wrapper_register', 'Stream::class', 4])]
    #[TestWith(['use function Other\register as stream_wrapper_register;', 'stream_wrapper_register', '"App\\\\Stream"', 0])]
    #[TestWith(['function stream_wrapper_register() {}', 'stream_wrapper_register', '"App\\\\Stream"', 0])]
    public function testRegistrationUsesResolvedNamesInBothParserModes(string $imports, string $function, string $argument, int $arity): void
    {
        foreach ([true, false] as $replace) {
            $nodes = $this->parseSnippet('namespace App; '.$imports.'
                class Stream { public function stream_open($path, $mode, $options, &$opened) {} }
                '.$function.'("demo", '.$argument.');');
            $resolver = new NameResolver(null, ['replaceNodes' => $replace]);
            $nodes = (new NodeTraverser($resolver, new ParentConnectingVisitor))->traverse($nodes);
            $hooks = NativeStreamContract::signatures($nodes);
            self::assertSame($arity, $hooks['app\\stream::stream_open'] ?? 0);
        }
    }

    public function testOnlyPublicInstanceHooksReceiveNativeArguments(): void
    {
        $nodes = $this->parseSnippet(<<<'PHP'
            namespace App;
            class Stream {
                public function stream_open($path, $mode, $options, &$opened) {}
                protected function stream_seek($offset, $whence) {}
                public static function url_stat($path, $flags) {}
                public static function register() { stream_wrapper_register("test", self::class); }
            }
            function stream_open($path, $mode, $options, &$opened) {}
            PHP);
        $nodes = (new NodeTraverser(new NameResolver, new ParentConnectingVisitor))->traverse($nodes);
        $callables = (new NodeFinder)->findInstanceOf($nodes, FunctionLike::class);

        self::assertSame([4, 0, 0, 0, 0], array_map(NativeStreamContract::arity(...), $callables));
    }

    public function testForwardingConstructorRequiresTheActualParentContract(): void
    {
        $parent = 'class BaseRelation { function __construct($a, $b, $c, $d = null) {} }';
        $adapter = 'class Relation extends BaseRelation { function __construct(public readonly mixed $a, $b, $c, $d = null) { parent::__construct($a, $b, $c, $d); } }';
        self::assertSame(['BaseRelation::__construct'], array_column($this->findings('<?php '.$parent.$adapter), 'method'));
        self::assertSame(['BaseRelation::__construct'], array_column($this->findings('<?php '.$adapter.$parent), 'method'));
        self::assertCount(2, $this->findings('<?php '.$parent.str_replace('parent::__construct', 'parent::{$method}', $adapter)));
        self::assertCount(2, $this->findings('<?php '.$parent.str_replace('parent::__construct', 'parent::{"other"}', $adapter)));
        self::assertCount(1, $this->findings('<?php '.$parent.str_replace('parent::__construct', 'parent::{"__CONSTRUCT"}', $adapter)));
        self::assertCount(2, $this->findings('<?php '.$parent.str_replace('parent::__construct($a, $b, $c, $d);', '', $adapter)));
        self::assertCount(2, $this->findings('<?php '.$parent.str_replace('$a, $b, $c, $d);', '$b, $a, $c, $d);', $adapter)));
        self::assertCount(2, $this->findings('<?php '.$parent.str_replace('$d = null)', '$d = null, $extra = null)', $adapter)));
        self::assertCount(1, $this->findings('<?php '.$adapter));
        $shorter = 'class BaseRelation { function __construct($a, $b) {} }';
        self::assertCount(1, $this->findings('<?php '.$shorter.$adapter));
        self::assertCount(2, $this->findings('<?php '.$parent.str_replace('{ parent::', '{ logChange(); parent::', $adapter)));
    }

    private function findings(string $source, array $contracts = []): array
    {
        $rule = new MaxArguments(3, contracts: $contracts);
        $path = tempnam(sys_get_temp_dir(), 'soda-contract-');
        file_put_contents($path, $source);

        try {
            $facts = (new FactCollector)->collect($path, $rule->requiredAnalyses());

            $project = new ProjectFacts;
            $project->add($facts);

            return iterator_to_array($rule->checkProject($project));
        } finally {
            unlink($path);
        }
    }

    #[DataProvider('pipelineRegressions')]
    public function testPipelinePreservesValidCodeAndDetectsControl(string $valid, string $invalid): void
    {
        $this->assertRulePipeline('max_arguments', $valid, $invalid);
    }

    public static function pipelineRegressions(): iterable
    {
        yield 'Serializable Closure: native stream registration' => [
            'class Stream { public function stream_open($path, $mode, $options, &$opened) {} public static function register() { stream_wrapper_register("test", __CLASS__); } }',
            'class Stream { public function stream_open($path, $mode, $options, &$opened) {} }',
        ];
    }
}
