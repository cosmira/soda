<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\CallableMetricsVisitor;
use Cosmira\Soda\Analysis\ClassFactsExtractor;
use Cosmira\Soda\Analysis\Complexity\CognitiveComplexity;
use Cosmira\Soda\Analysis\Complexity\CompoundConditionFingerprint;
use Cosmira\Soda\Analysis\Complexity\StatementLists;
use Cosmira\Soda\Analysis\Composition\ClassBehaviorFacts;
use Cosmira\Soda\Analysis\Control\DispatchedTypeValues;
use Cosmira\Soda\Analysis\Control\LiteralDispatch;
use Cosmira\Soda\Analysis\Control\OperationSequence;
use Cosmira\Soda\Analysis\Control\ParameterControlAnalysis;
use Cosmira\Soda\Analysis\Design\MethodFingerprints;
use Cosmira\Soda\Analysis\EfferentCouplingVisitor;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\InheritedParameterContracts;
use Cosmira\Soda\Analysis\InterfaceFacts;
use Cosmira\Soda\Analysis\Naming\NamingVisitor;
use Cosmira\Soda\Analysis\PrivateStateFacts;
use Cosmira\Soda\Analysis\PropertyMetrics;
use Cosmira\Soda\Analysis\Representation\RepresentationFacts;
use Cosmira\Soda\Analysis\StructureVisitor;
use Cosmira\Soda\Analysis\Usage\ParameterInputFacts;
use Cosmira\Soda\Analysis\Usage\ParameterUseAnalysis;
use Cosmira\Soda\Analysis\Usage\UnusedMethodDeclarations;
use Cosmira\Soda\Rules\Architecture\NoBlockingSleep;
use Cosmira\Soda\Rules\Architecture\NoCatchAllExceptions;
use Cosmira\Soda\Rules\Architecture\NoClosureRebinding;
use Cosmira\Soda\Rules\Architecture\NoDynamicInvocation;
use Cosmira\Soda\Rules\Architecture\NoDynamicProperties;
use Cosmira\Soda\Rules\Architecture\NoEnvironmentReads;
use Cosmira\Soda\Rules\Architecture\NoModeParameters;
use Cosmira\Soda\Rules\Architecture\NoProcessConfigurationMutation;
use Cosmira\Soda\Rules\Architecture\NoReflection;
use Cosmira\Soda\Rules\Architecture\NoRuntimeContractProbes;
use Cosmira\Soda\Rules\Architecture\NoRuntimeHooks;
use Cosmira\Soda\Rules\Architecture\NoServiceLocatorCalls;
use Cosmira\Soda\Rules\Complexity\MaxStatementsPerCallable;
use Cosmira\Soda\Rules\Complexity\NoDeclarationsBeforeEarlyExit;
use Cosmira\Soda\Rules\Complexity\NoRedundantBooleanComparisons;
use Cosmira\Soda\Rules\Complexity\NoRedundantBooleanReturns;
use Cosmira\Soda\Rules\Complexity\NoRepeatedStringLiterals;
use Cosmira\Soda\Rules\Complexity\NoReturnInFinally;
use Cosmira\Soda\Rules\Complexity\NoUnneededTernary;
use Cosmira\Soda\Rules\Complexity\NoUselessConcat;
use Cosmira\Soda\Rules\Complexity\NoUselessReturn;
use Cosmira\Soda\Rules\Complexity\PreferCombinedGuards;
use Cosmira\Soda\Rules\Complexity\PreferNullCoalesceAssignment;
use Cosmira\Soda\Rules\Usage\NoNullableCollections;
use Cosmira\Soda\Rules\Usage\NoNumericArrayIndex;
use Cosmira\Soda\Rules\Usage\NoReassignedParameters;
use Cosmira\Soda\Rules\Usage\NoTemporaryReturnVariable;
use Cosmira\Soda\Rules\Usage\NoUnusedParameters;
use Cosmira\Soda\Rules\Usage\PreferIncludes;
use Cosmira\Soda\Rules\Usage\PreferStringStartsEndsWith;
use Cosmira\Soda\Rules\Usage\UselessVariableAnalyzer;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class AstTraversalTest extends TestCase
{
    use ParsesPhpSnippets;

    public function testRelativeLoopConstantDoesNotHideParameterReads(): void
    {
        $nodes = $this->parseSnippet('namespace App; function run($input) { while (namespace\false) { consume($input); break; } }');
        $function = (new NodeFinder)->findFirstInstanceOf($nodes, Node\Stmt\Function_::class);

        self::assertTrue((new ParameterUseAnalysis($function->params[0]))->isUsed($function));
    }

    public function testExceptionFormattingPreservesArgumentOrderRegardlessOfParserKeys(): void
    {
        $nodes = $this->parseSnippet('throw new Failure(\sprintf("%s: %s", left(), right()));');
        $call = (new NodeFinder)->findFirstInstanceOf($nodes, Node\Expr\FuncCall::class);
        $call->args = array_combine(['format', 'left', 'right'], $call->args);

        self::assertSame('function:left|function:right', (new OperationSequence)->encode($nodes));
    }

    public function testStatementListsIgnoreFieldsOutsideTheParserSchema(): void
    {
        [$source, $metadata] = $this->parseSnippet('if (ready()) { work(); } if (debug()) { logMessage(); }');
        $note = new class($metadata) extends Node\Stmt\Nop
        {
            public function __construct(Node\Stmt $metadata)
            {
                parent::__construct();
                $this->stmts = [$metadata];
            }

            public array $stmts;
        };
        $root = new class($source, $note, $metadata) extends Node\Stmt\Block
        {
            public function __construct(Node\Stmt $statement, Node\Stmt $note, public readonly Node\Stmt $metadata)
            {
                parent::__construct([$statement, $note]);
            }
        };

        self::assertSame([$source->stmts], (new StatementLists)->within($root));
    }

    #[TestWith(['set => $value;', 0, 0])]
    #[TestWith(['set(string $text) => $text;', 0, 0])]
    #[TestWith(['set(string $text) => "fixed";', 1, 0])]
    #[TestWith(['set(string $mode) => match ($mode) { "a" => send(), "b" => queue(), "c" => cancel(), default => fail() };', 0, 1])]
    public function testSetterParameterAnalysisNeedsNoPropertyName(string $body, int $unused, int $modes): void
    {
        $source = 'class Book { public string $title { '.$body.' } }';
        $hook = (new NodeFinder)->findFirstInstanceOf($this->parseSnippet($source), Node\PropertyHook::class);
        self::assertInstanceOf(Node\PropertyHook::class, $hook);

        foreach ([true, false] as $named) {
            if (! $named) {
                $hook->setAttributes(array_diff_key($hook->getAttributes(), ['propertyName' => true]));
            }

            $file = new FileFacts('example.php', '<?php '.$source, [$hook], []);
            self::assertCount($unused, [...(new NoUnusedParameters)->checkFile($file)]);
            self::assertCount($modes, [...(new NoModeParameters)->checkFile($file)]);
        }
    }

    public function testTupleSetterNeedsNoPropertyName(): void
    {
        $source = 'class Point { public array $pair { /** @param array{int, int} $pair */ set(array $pair) => [$pair[1], $pair[0]]; } }';
        $hook = (new NodeFinder)->findFirstInstanceOf($this->parseSnippet($source), Node\PropertyHook::class);
        $hook->setAttributes(array_diff_key($hook->getAttributes(), ['propertyName' => true]));
        $file = new FileFacts('example.php', '<?php '.$source, [$hook], []);

        self::assertCount(0, [...(new NoNumericArrayIndex)->checkFile($file)]);
        self::assertCount(0, [...(new NoTemporaryReturnVariable)->checkFile($file)]);
    }

    #[TestWith(['get'])]
    #[TestWith(['set'])]
    public function testExpressionHookCountsOnceWithoutAPropertyName(string $name): void
    {
        $hook = new Node\PropertyHook($name, new Node\Expr\Variable('value'), [], ['startLine' => 7]);
        $file = new FileFacts('example.php', '', [$hook], []);

        $findings = [...(new MaxStatementsPerCallable(0))->checkFile($file)];

        self::assertSame([1], array_column($findings, 'value'));
        self::assertSame('{'.$name.'@7}', $findings[0]->method);
    }

    #[TestWith(['get'])]
    #[TestWith(['set'])]
    public function testCognitiveComplexityOfAnExpressionHookNeedsNoPropertyName(string $name): void
    {
        $condition = new Node\Expr\BinaryOp\BooleanAnd(new Node\Expr\Variable('value'), new Node\Expr\Variable('ready'), ['startLine' => 8]);
        $hook = new Node\PropertyHook($name, $condition, [], ['startLine' => 7]);

        $rows = (new CognitiveComplexity)->collect([$hook]);

        self::assertSame([1], array_column($rows, 'cognitive_complexity'));
        self::assertSame([8], array_column(array_values($rows)[0]['cognitive_contributions'], 'line'));
    }

    public function testOnlyABlockSetterCanHaveATrailingBareReturn(): void
    {
        $expression = new Node\PropertyHook('set', new Node\Expr\Variable('value'));
        $block = new Node\PropertyHook('set', [new Node\Stmt\Return_(null, ['startLine' => 8])]);
        $file = new FileFacts('example.php', '', [$expression, $block], []);

        $findings = [...(new NoUselessReturn)->checkFile($file)];

        self::assertSame([8], array_column($findings, 'line'));
    }

    public function testExpressionSetterStillReportsAnExplicitWriteToItsInput(): void
    {
        $write = new Node\Expr\Assign(new Node\Expr\Variable('value', ['startLine' => 9]), new Node\Scalar\Int_(1), ['startLine' => 9]);
        $file = new FileFacts('example.php', '', [new Node\PropertyHook('set', $write)], []);

        $findings = [...(new NoReassignedParameters)->checkFile($file)];

        self::assertSame([9], array_column($findings, 'line'));
    }

    #[TestWith([NoBlockingSleep::class, 'function sleep as pause; pause(1);', 1])]
    #[TestWith([NoBlockingSleep::class, 'function Other\pause as sleep; sleep(1);', 0])]
    #[TestWith([NoProcessConfigurationMutation::class, 'function chdir as move; move("/");', 1])]
    #[TestWith([NoEnvironmentReads::class, 'function getenv as read; read("PATH");', 1])]
    #[TestWith([NoRuntimeHooks::class, 'function set_error_handler as hook; hook(...);', 1])]
    #[TestWith([NoRuntimeContractProbes::class, 'function property_exists as has; $probe = has(...); has($o, "field");', 1])]
    #[TestWith([NoRuntimeContractProbes::class, 'function method_exists as supports; supports($o, "run");', 1])]
    #[TestWith([NoServiceLocatorCalls::class, 'function resolve as locate; locate("db");', 1])]
    #[TestWith([NoDynamicInvocation::class, 'function call_user_func as invoke; invoke($f);', 1])]
    #[TestWith([NoCatchAllExceptions::class, 'Throwable as Failure; try {} catch (Failure $e) {}', 1])]
    #[TestWith([NoCatchAllExceptions::class, 'App\Failure as Exception; try {} catch (Exception $e) {}', 0])]
    #[TestWith([NoDynamicProperties::class, 'AllowDynamicProperties as Dynamic; #[Dynamic] class Item {}', 1])]
    #[TestWith([NoClosureRebinding::class, 'Closure as Callback; Callback::bind($f, $o);', 1])]
    #[TestWith([NoReflection::class, 'ReflectionClass as Mirror; new Mirror($o);', 1])]
    #[TestWith([NoNullableCollections::class, 'Illuminate\Support\Collection as Items; function run(): ?Items { return new Items; }', 1])]
    #[TestWith([PreferIncludes::class, 'function strpos as find; find($text, "a") !== false;', 1])]
    #[TestWith([PreferStringStartsEndsWith::class, 'function substr as part; part($text, 0, 3) === "sku";', 1])]
    #[TestWith([NoUselessConcat::class, 'function sprintf as format; format("%s", $name) . "!";', 1])]
    public function testRulesFollowResolvedImports(string $rule, string $code, int $expected): void
    {
        $source = '<?php namespace Example; use '.$code;
        foreach ([true, false] as $replace) {
            $resolver = new NameResolver(null, ['replaceNodes' => $replace]);
            $nodes = (new NodeTraverser($resolver))->traverse($this->parsePhpFile($source));
            $file = new FileFacts('example.php', $source, $nodes, []);

            self::assertCount($expected, [...(new $rule)->checkFile($file)], $rule);
        }
    }

    #[TestWith([NoTemporaryReturnVariable::class, 'extract as bind', 'bind($data, EXTR_REFS); $result = load(); return $result;'])]
    #[TestWith([UselessVariableAnalyzer::class, 'compact as snapshot', '$alias = $this; consume(snapshot("alias")); return $alias;'])]
    #[TestWith([MethodFingerprints::class, 'get_defined_vars as locals', '$x = load(); if ($x) return locals(); return [];'])]
    public function testImportedFunctionsCanObserveLocalBindings(string $analysis, string $import, string $body): void
    {
        $source = '<?php namespace App; use function '.$import.'; class Job { function run($data) { '.$body.' } }';
        foreach ([true, false] as $replace) {
            $resolver = new NameResolver(null, ['replaceNodes' => $replace]);
            $nodes = (new NodeTraverser($resolver, new ParentConnectingVisitor))->traverse($this->parsePhpFile($source));
            $result = match ($analysis) {
                NoTemporaryReturnVariable::class => iterator_to_array((new NoTemporaryReturnVariable)->checkFile(new FileFacts('job.php', $source, $nodes, []))),
                UselessVariableAnalyzer::class   => (new UselessVariableAnalyzer)->analyze($nodes),
                MethodFingerprints::class        => (new MethodFingerprints)->collect($nodes),
            };
            self::assertSame([], $result);
        }
    }

    #[TestWith(['parse_str as parse', 'return parse(...);', 1, 0])]
    #[TestWith(['compact as packVars', 'return packVars(...);', 1, 0])]
    #[TestWith(['parse_str as parse', '$fn = "parse"; $fn("a=b", $input);', 0, 0])]
    #[TestWith(['parse_str as parse', 'parse("a=b", $input); return $input;', 1, 1])]
    #[TestWith(['similar_text as compare', 'compare("a", "b", percent: $input);', 1, 1])]
    #[TestWith(['preg_match as find', 'find(pattern(), "a", $input); return $input;', 0, 1])]
    #[TestWith(['preg_match_all as find', 'find("/a/", "a", $input);', 1, 1])]
    #[TestWith(['Other\parse as parse_str', 'parse_str("a=b", $input);', 0, 0])]
    #[TestWith(['compact as packVars', 'return packVars("input");', 0, 0])]
    #[TestWith(['Other\pack as compact', 'return compact("input");', 1, 0])]
    #[TestWith(['get_defined_vars as locals', 'return locals();', 0, 0])]
    #[TestWith(['func_get_arg as arg', 'return arg(0);', 0, 0])]
    #[TestWith(['func_get_args as args', '$input = []; return args();', 0, 1, '...$input'])]
    public function testImportedParameterReadsAndWrites(string $import, string $body, int $unused, int $writes, string $parameter = '$input'): void
    {
        $source = '<?php namespace App; use function '.$import.'; function run('.$parameter.') { '.$body.' }';
        foreach ([true, false] as $replace) {
            $resolver = new NameResolver(null, ['replaceNodes' => $replace]);
            $nodes = (new NodeTraverser($resolver, new ParentConnectingVisitor))->traverse($this->parsePhpFile($source));
            $file = new FileFacts('parameters.php', $source, $nodes, []);
            self::assertCount($unused, ParameterInputFacts::collect($nodes));
            self::assertCount($writes, iterator_to_array((new NoReassignedParameters)->checkFile($file)));
        }
    }

    #[TestWith(['\exit as stop', 'stop(1)', 0])]
    #[TestWith(['\die as stop', 'stop(...)', 1])]
    #[TestWith(['Other\stop as stop', 'stop(1)', 1])]
    public function testExitAliasesInCatchBodies(string $import, string $call, int $expected): void
    {
        $source = '<?php namespace App; use function '.$import.'; try { work(); } catch (\Throwable) { '.$call.'; }';
        foreach ([true, false] as $replace) {
            $resolver = new NameResolver(null, ['replaceNodes' => $replace]);
            $nodes = (new NodeTraverser($resolver, new ParentConnectingVisitor))->traverse($this->parsePhpFile($source));
            $file = new FileFacts('exit.php', $source, $nodes, []);
            self::assertCount($expected, iterator_to_array((new NoCatchAllExceptions)->checkFile($file)));
        }
    }

    #[TestWith(['use function extract as read;', 'read', 0])]
    #[TestWith(['use function Other\read as extract;', 'extract', 1])]
    public function testRetryRespectsImportedExtraction(string $imports, string $call, int $returned): void
    {
        $source = $imports.' function run($items) {
            foreach ((array) $items as $item) {
                try { return '.$call.'($item); } catch (\Exception $error) {}
            }
            throw $error;
        }';
        foreach ([true, false] as $replace) {
            $resolver = new NameResolver(null, ['replaceNodes' => $replace]);
            $nodes = (new NodeTraverser($resolver, new ParentConnectingVisitor))->traverse($this->parseSnippet($source));
            self::assertCount($returned, RepresentationFacts::collect($nodes)['returnedCatches']);
        }
    }

    public function testImportedTestAttributesKeepScenarioInputsOutOfModeSelection(): void
    {
        $source = 'use PHPUnit\Framework\Attributes\{Test as Scenario, TestWith as Example};
            class JobTest {
                #[Scenario, Example([true])]
                public function delivery(bool $queued) { $queued ? enqueue() : send(); }
            }';
        foreach ([true, false] as $replace) {
            $resolver = new NameResolver(null, ['replaceNodes' => $replace]);
            $nodes = (new NodeTraverser($resolver))->traverse($this->parseSnippet($source));
            $method = (new NodeFinder)->findFirstInstanceOf($nodes, Node\Stmt\ClassMethod::class);
            self::assertSame([], (new ParameterControlAnalysis)->analyze($method)['modes']);
        }
    }

    #[TestWith(['$value instanceof Kind', 'instance'])]
    #[TestWith(['Kind::class', 'class'])]
    #[TestWith(['Kind::Open', 'discriminator'])]
    #[TestWith(['Kind::Open', 'condition'])]
    #[TestWith(['Kind::Open', 'literal'])]
    #[TestWith(['OPEN_STATE', 'literal'])]
    #[TestWith(['typeOf($value)', 'subject'])]
    #[TestWith(['Kind::make()', 'operation'])]
    #[TestWith(['new Kind()', 'operation'])]
    #[TestWith(['typeOf($value)', 'operation'])]
    #[TestWith(['throw new Kind(formatMessage("%s", work()))', 'operation'])]
    public function testDispatchIdentitySurvivesPreservedImports(string $expression, string $kind): void
    {
        $source = 'namespace App; use Domain\State as Kind; use const Domain\OPEN as OPEN_STATE;
            use function get_class as typeOf; use function sprintf as formatMessage; '.$expression.';';
        $results = [];
        foreach ([true, false] as $replace) {
            $resolver = new NameResolver(null, ['replaceNodes' => $replace]);
            $nodes = (new NodeTraverser($resolver))->traverse($this->parseSnippet($source));
            $body = $nodes[0]->stmts;
            $value = end($body)->expr;
            $results[] = match ($kind) {
                'instance'      => DispatchedTypeValues::instanceClass($value),
                'class'         => DispatchedTypeValues::className($value),
                'discriminator' => DispatchedTypeValues::discriminator($value),
                'condition'     => (new CompoundConditionFingerprint)->encode($value, []),
                'literal'       => (new LiteralDispatch)->literal($value),
                'subject'       => DispatchedTypeValues::subject($value)?->name,
                'operation'     => (new OperationSequence)->encode([$value]),
            };
        }

        self::assertNotNull($results[0]);
        self::assertSame($results[0], $results[1]);
    }

    #[TestWith([NoRedundantBooleanReturns::class, 'if ($flag) { return namespace\true; } return false;'])]
    #[TestWith([NoRedundantBooleanComparisons::class, 'return isset($flag) === namespace\true;'])]
    #[TestWith([NoUnneededTernary::class, 'return $flag ? namespace\false : true;'])]
    public function testRelativeConstantsAreNotBooleanLiterals(string $rule, string $body): void
    {
        $source = '<?php namespace App; function run($flag) { '.$body.' }';
        $file = new FileFacts('example.php', $source, $this->parsePhpFile($source), []);

        self::assertSame([], [...(new $rule)->checkFile($file)]);
    }

    #[TestWith([ClassBehaviorFacts::class])]
    #[TestWith([InheritedParameterContracts::class])]
    #[TestWith([UnusedMethodDeclarations::class])]
    #[TestWith([PrivateStateFacts::class])]
    #[TestWith([InterfaceFacts::class])]
    #[TestWith([RepresentationFacts::class])]
    #[TestWith([NamingVisitor::class])]
    #[TestWith([EfferentCouplingVisitor::class])]
    #[TestWith([MethodFingerprints::class])]
    public function testImportedDeclarationsAgreeAcrossResolverModes(string $collector): void
    {
        $source = <<<'PHP'
            namespace App;
            use Domain\{Base as ParentType, Contract as Task, First as One, Second as Two};
            use Override as Replaces;
            use function call_user_func as invoke;
            interface Local extends Task {}
            class Job extends ParentType implements Task {
                use One, Two { One::run insteadof Two; Two::run as backup; }
                public ?Task $task;
                #[Replaces]
                public function make(One|Two $input): Task {
                    return One::make(new Two($input));
                }
                public function select(Task|null $first, Task $second): Task {
                    if ($first instanceof Local) { return $first; }
                    if ($second instanceof Local) { return $second; }
                    throw new \LogicException;
                }
                public function forward($item) { return One::run($item); }
                public static function receive($item) {}
                public function report() {
                    invoke("App\\Job::receive", null);
                    try { run(); } catch (Two $error) { One::report($error); }
                }
            }
            PHP;
        $results = [];
        foreach ([true, false] as $replace) {
            $resolver = new NameResolver(null, ['replaceNodes' => $replace]);
            $naming = new NamingVisitor;
            $coupling = new EfferentCouplingVisitor;
            $nodes = (new NodeTraverser($resolver, new ParentConnectingVisitor, $naming, $coupling))->traverse($this->parseSnippet($source));
            $results[] = match ($collector) {
                MethodFingerprints::class      => (new MethodFingerprints)->collect($nodes),
                NamingVisitor::class           => $naming->facts(),
                EfferentCouplingVisitor::class => $coupling->dependenciesByClass(),
                default                        => $collector::collect($nodes),
            };
        }

        self::assertSame($results[0], $results[1]);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testImportedFieldTypesUseTheDeclaredClass(bool $replace): void
    {
        $nodes = $this->parseSnippet(<<<'PHP'
            namespace App;
            use Domain\Account as Owner;
            class Invoice {
                public ?Owner $payer;
                public Owner|null $recipient;
                public function __construct(public Owner $creator) {}
            }
            PHP);
        $resolver = new NameResolver(null, ['replaceNodes' => $replace]);
        $nodes = (new NodeTraverser($resolver, new ParentConnectingVisitor))->traverse($nodes);
        $facts = ClassBehaviorFacts::collect($nodes);
        self::assertSame([
            'payer'     => 'domain\\account',
            'recipient' => 'domain\\account',
            'creator'   => 'domain\\account',
        ], $facts['app\\invoice']['propertyTypes']);
    }

    #[TestWith(['use function App\run as again;', 'again', 'app\\run', 1])]
    #[TestWith(['use function Other\run as again;', 'again', 'other\\run', 0])]
    #[TestWith(['', 'run', 'app\\run', 1])]
    #[TestWith(['', '\\run', 'run', 0])]
    public function testFunctionTargetsSurviveBothResolverModes(string $imports, string $call, string $target, int $score): void
    {
        foreach ([true, false] as $replace) {
            $nodes = $this->parseSnippet('namespace App; '.$imports.' function run() { return '.$call.'(); }');
            $resolver = new NameResolver(null, ['replaceNodes' => $replace]);
            $nodes = (new NodeTraverser($resolver))->traverse($nodes);
            $rows = (new CognitiveComplexity)->collect($nodes);
            $facts = RepresentationFacts::collect($nodes);
            self::assertSame([$score], array_column($rows, 'cognitive_complexity'));
            self::assertSame($target, $facts['callables']['app\\run']['statements'][0]['value']['name']);
        }
    }

    #[TestWith([PrivateStateFacts::class])]
    #[TestWith([ClassBehaviorFacts::class])]
    #[TestWith([InterfaceFacts::class])]
    #[TestWith([RepresentationFacts::class])]
    public function testGlobalDeclarationsHaveTheSameFactsBeforeNameResolution(string $collector): void
    {
        $source = 'interface Size {} class Box { private int $id; } function size() {}';
        $resolved = (new NodeTraverser(new NameResolver))->traverse($this->parseSnippet($source));
        self::assertSame($collector::collect($resolved), $collector::collect($this->parseSnippet($source)));
    }

    public function testDeclarationIdentitiesUseLocalThenResolvedNames(): void
    {
        $nodes = $this->parseSnippet('namespace App; class Box { private int $id; } function size() {} new class {};');
        [$class, $function, $expression] = $nodes[0]->stmts;
        $anonymous = $expression->expr->class;
        $identity = CallableIdentity::type($anonymous);
        self::assertStringStartsWith('{anonymous}@', $identity);
        self::assertSame('Box', CallableIdentity::type($class));
        self::assertSame(['Box::$id'], PropertyMetrics::keys($class));
        self::assertSame('size', CallableIdentity::name($function));

        (new NodeTraverser(new NameResolver))->traverse($nodes);
        self::assertSame($identity, CallableIdentity::type($anonymous));
        self::assertSame('App\Box', CallableIdentity::type($class));
        self::assertSame(['App\Box::$id'], PropertyMetrics::keys($class));
        self::assertSame('App\size', CallableIdentity::name($function));
    }

    #[TestWith([PreferCombinedGuards::class, [4]])]
    #[TestWith([NoDeclarationsBeforeEarlyExit::class, [2]])]
    public function testGuardRulesUseStatementOrderWithSparseKeys(string $rule, array $lines): void
    {
        $source = '<?php function run($a, $b) {
            $value = 42;
            if ($a) { return; }
            if ($b) { return; }
            send($value);
        }';
        $nodes = $this->parsePhpFile($source);
        $function = $nodes[0];
        self::assertInstanceOf(Node\Stmt\Function_::class, $function);
        $function->stmts = array_combine([8, 2, 15, 20], $function->stmts);
        $file = new FileFacts('guards.php', $source, $nodes, []);

        self::assertSame($lines, array_column(iterator_to_array((new $rule)->checkFile($file)), 'line'));
    }

    #[TestWith(['trim($input, "x")', [8, 2], 0])]
    #[TestWith(['trim("x", $input)', [8, 0], 1])]
    #[TestWith(['str_replace("a", "b", $input)', [2, 8, 3], 0])]
    public function testNormalizationUsesArgumentOrder(string $expression, array $keys, int $expected): void
    {
        $source = '<?php function run($input) { $input = '.$expression.'; }';
        $nodes = $this->parsePhpFile($source);
        $call = (new NodeFinder)->findFirstInstanceOf($nodes, Node\Expr\FuncCall::class);
        self::assertInstanceOf(Node\Expr\FuncCall::class, $call);
        $call->args = array_combine($keys, $call->args);
        $file = new FileFacts('normalize.php', $source, $nodes, []);

        self::assertCount($expected, iterator_to_array((new NoReassignedParameters)->checkFile($file)));
    }

    #[TestWith([['first', 'second']])]
    #[TestWith([[8, 2]])]
    public function testTraitImportsKeepDeclarationOrderRegardlessOfParserKeys(array $keys): void
    {
        $nodes = $this->parseSnippet('class Job { use First, Second { run as execute; } }');
        $nodes = (new NodeTraverser(new NameResolver))->traverse($nodes);
        $use = $nodes[0]->getTraitUses()[0];
        $use->traits = array_combine($keys, $use->traits);

        $visitor = new NamingVisitor;
        (new NodeTraverser($visitor))->traverse($nodes);
        self::assertSame(['First', 'Second'], $visitor->facts()['types'][0]['traits']);
        $contracts = InheritedParameterContracts::collect($nodes);
        self::assertSame(['first', 'second'], $contracts['job']['traitAliases']['execute'][0]['traits']);
    }

    public function testInterfaceNamesRemainListsWithSparseParserKeys(): void
    {
        [$class, $interface] = $this->parseSnippet('class Job implements First, Second {} interface Task extends First, Second {}');
        $class->implements = array_combine([8, 2], $class->implements);
        $interface->extends = array_combine([8, 2], $interface->extends);

        self::assertSame(['First', 'Second'], ClassFactsExtractor::implementedInterfaceNames($class));
        self::assertSame(['First', 'Second'], ClassFactsExtractor::extendedInterfaceNames($interface));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testConstructorAliasesKeepTheirDependencyTarget(bool $replace): void
    {
        $nodes = $this->parseSnippet('namespace App; use Domain\Store as Storage;
            final class Cart { public function __construct(Storage $store) {} }');
        $resolver = new NameResolver(null, ['replaceNodes' => $replace]);
        $nodes = (new NodeTraverser($resolver))->traverse($nodes);
        $class = (new NodeFinder)->findFirstInstanceOf($nodes, Node\Stmt\Class_::class);

        $facts = ClassFactsExtractor::extract($class);

        self::assertSame(['domain\\store'], array_column($facts['construction'], 'target'));
    }

    public function testVisitorsDoNotIndexUnresolvedNamesAsGlobalDeclarations(): void
    {
        $nodes = $this->parseSnippet('namespace App; interface Size {} class Box { function size() { return 1; } } function size() {}');
        $structure = new StructureVisitor(1);
        $metrics = new CallableMetricsVisitor;
        $coupling = new EfferentCouplingVisitor;
        $naming = new NamingVisitor;
        (new NodeTraverser(new ParentConnectingVisitor, $structure, $metrics, $coupling, $naming))->traverse($nodes);

        self::assertSame([], $structure->metrics()['classes']);
        self::assertSame([], $structure->metrics()['typeDeclarations']);
        self::assertSame([], $structure->metrics()['methods']);
        self::assertSame([], $metrics->returnsByMethod());
        self::assertSame([], $coupling->dependenciesByClass());
        self::assertSame(['Box::size'], array_column($naming->facts()['methods'], 'name'));
        self::assertSame([], $naming->facts()['classes']);
    }

    public function testFileRulesKeepTheOriginalDeclarationNamesWithoutAResolver(): void
    {
        $source = '<?php class Box { function show() { send("ready"); send("ready"); send("ready"); } } function size() { logSize(); return 1; }';
        $nodes = (new NodeTraverser(new ParentConnectingVisitor))->traverse($this->parsePhpFile($source));
        $file = new FileFacts('box.php', $source, $nodes, []);
        $literals = iterator_to_array((new NoRepeatedStringLiterals)->checkFile($file));
        $methods = iterator_to_array((new MaxStatementsPerCallable(1))->checkFile($file));

        self::assertSame(['Box'], array_column($literals, 'class'));
        self::assertSame(['Box::show', 'size'], array_column($methods, 'method'));
    }

    #[TestWith([NoReturnInFinally::class, 'try { work(); } finally { return false; }', 1])]
    #[TestWith([NoReturnInFinally::class, 'try { work(); } finally { $later = function () { return false; }; }', 0])]
    #[TestWith([NoRedundantBooleanReturns::class, 'if ($input) { return true; } return false;', 1])]
    #[TestWith([PreferNullCoalesceAssignment::class, '$input = $input ?? fallback();', 0])]
    #[TestWith([NoReassignedParameters::class, 'unset($input);', 1])]
    public function testDirectFileChecksMatchTheRunner(string $rule, string $body, int $count): void
    {
        $source = '<?php function run($input) { '.$body.' }';
        $nodes = $this->parsePhpFile($source);
        $before = serialize($nodes);
        $file = new FileFacts('run.php', $source, $nodes, []);
        $expected = FiveRuleFixture::findings(new $rule, $source);
        self::assertCount($count, $expected);
        $actual = iterator_to_array((new $rule)->checkFile($file));
        self::assertSame(array_column($expected, 'message'), array_column($actual, 'message'));
        self::assertSame($before, serialize($nodes));
    }

    public function testDirectFileChecksPreserveTheMethodOwner(): void
    {
        $source = '<?php class Box { function show() { open(); close(); } }';
        $file = new FileFacts('box.php', $source, $this->parsePhpFile($source), []);
        $findings = iterator_to_array((new MaxStatementsPerCallable(1))->checkFile($file));
        self::assertSame(['Box::show'], array_column($findings, 'method'));
    }

    public function testDirectFileChecksConnectNewStatementsInsideAnExistingTree(): void
    {
        $nodes = (new NodeTraverser(new ParentConnectingVisitor))->traverse($this->parseSnippet('class Job { function run() {} }'));
        $method = $nodes[0]->getMethod('run');
        $method->stmts = $this->parseSnippet('try { work(); } finally { return; }');
        $before = serialize($nodes);
        $file = new FileFacts('job.php', '', $nodes, []);
        self::assertCount(1, iterator_to_array((new NoReturnInFinally)->checkFile($file)));
        self::assertSame($before, serialize($nodes));
    }

    public function testDirectFileChecksDetachExtractedRoots(): void
    {
        $nodes = (new NodeTraverser(new ParentConnectingVisitor))->traverse($this->parseSnippet('try { work(); } finally { return; }'));
        $returned = $nodes[0]->finally->stmts;
        $file = new FileFacts('return.php', '', $returned, []);
        self::assertSame([], iterator_to_array((new NoReturnInFinally)->checkFile($file)));
        self::assertSame($nodes[0]->finally, $returned[0]->getAttribute('parent'));
    }

    public function testFileFactsRejectsAnUninitializedSyntaxField(): void
    {
        $statement = new Node\Stmt\Expression(new Node\Expr\Variable('value'));
        unset($statement->expr);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Missing AST field Stmt_Expression::expr.');

        new FileFacts('broken.php', '', [$statement], []);
    }

    public function testConnectedFileKeepsItsOriginalNodes(): void
    {
        $nodes = (new NodeTraverser(new ParentConnectingVisitor))->traverse($this->parseSnippet('class Box { function show() { send(); } }'));
        $file = new FileFacts('box.php', '', $nodes, []);
        self::assertSame($nodes, $file->nodes);
    }

    public function testTraverseRunsVisitorOverNodes(): void
    {
        $visitor = new CountingVariableVisitor();

        (new NodeTraverser(new ParentConnectingVisitor(), $visitor))->traverse($this->parseSnippet('$a = $b;'));

        $this->assertSame(2, $visitor->variables);
    }

    public function testTraverseConnectsParentMetadata(): void
    {
        $visitor = new DynamicVariableParentVisitor();

        (new NodeTraverser(new ParentConnectingVisitor(), $visitor))->traverse($this->parseSnippet('$name = "value"; $$name = 1;'));

        $this->assertTrue($visitor->sawDynamicVariableNameWithParent);
    }

    public function testTraversePhpFileResolvesNamesAndConnectsParents(): void
    {
        $visitor = new ClassNameAndMethodParentVisitor();

        $this->traversePhpFile(
            <<<'PHP'
<?php
namespace App\Services;

class ReportService
{
    public function render(): void {}
}
PHP,
            $visitor,
        );

        $this->assertSame('App\Services\ReportService', $visitor->className);
        $this->assertTrue($visitor->methodHadClassParent);
    }

    public function testParentConnectionsDoNotResolveNames(): void
    {
        $visitor = new ClassNameAndMethodParentVisitor();

        (new NodeTraverser(new ParentConnectingVisitor(), $visitor))->traverse(
            $this->parseSnippet('namespace App\Services; class ReportService { public function render(): void {} }'),
        );

        $this->assertNull($visitor->className);
        $this->assertTrue($visitor->methodHadClassParent);
    }
}

final class CountingVariableVisitor extends NodeVisitorAbstract
{
    public int $variables = 0;

    public function enterNode(Node $node): ?int
    {
        if ($node instanceof Node\Expr\Variable) {
            $this->variables++;
        }

        return null;
    }
}

final class DynamicVariableParentVisitor extends NodeVisitorAbstract
{
    public bool $sawDynamicVariableNameWithParent = false;

    public function enterNode(Node $node): ?int
    {
        if (! $node instanceof Node\Expr\Variable || $node->name !== 'name') {
            return null;
        }

        $parent = $node->getAttribute('parent');

        if ($parent instanceof Node\Expr\Variable && $parent->name === $node) {
            $this->sawDynamicVariableNameWithParent = true;
        }

        return null;
    }
}

final class ClassNameAndMethodParentVisitor extends NodeVisitorAbstract
{
    public ?string $className = null;

    public bool $methodHadClassParent = false;

    public function enterNode(Node $node): ?int
    {
        if (
            $node instanceof Node\Stmt\Class_
            && isset($node->namespacedName)
            && $node->namespacedName instanceof Node\Name
        ) {
            $this->className = $node->namespacedName->toString();
        }

        if ($node instanceof Node\Stmt\ClassMethod && $node->getAttribute('parent') instanceof Node\Stmt\Class_) {
            $this->methodHadClassParent = true;
        }

        return null;
    }
}
