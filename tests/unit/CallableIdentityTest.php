<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Rules\Architecture\NoProcessConfigurationMutation;
use PhpParser\Node\ArgPlaceholder;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class CallableIdentityTest extends TestCase
{
    use ParsesPhpSnippets;

    #[TestWith(['run();', true])]
    #[TestWith(['run(...$args);', true])]
    #[TestWith(['$this->run(name: $value);', true])]
    #[TestWith(['$object?->run(...);', false])]
    #[TestWith(['Jobs::run(...);', false])]
    #[TestWith(['run(...);', false])]
    #[TestWith(['new Job();', true])]
    #[TestWith(['$value;', false])]
    public function testOnlyCallsWithBoundArgumentsAreInvocations(string $source, bool $expected): void
    {
        self::assertSame($expected, CallableIdentity::isInvocation($this->firstExpression($source)));
    }

    public function testPartialApplicationsDoNotTriggerInvocationRules(): void
    {
        if (! class_exists(ArgPlaceholder::class)) {
            self::markTestSkipped('This PHP-Parser version predates partial application syntax.');
        }

        $path = tempnam(sys_get_temp_dir(), 'soda-callable-');
        file_put_contents($path, <<<'PHP'
            <?php
            function prepare($text) {
                return [
                    setlocale(LC_ALL, ?),
                    getenv(?),
                    strpos($text, ?) !== false,
                    substr(?, 0, 3) === 'abc',
                    sprintf('%s', ?) . '!',
                    compact('text', ?),
                ];
            }
            function change() { setlocale(LC_ALL, 'C'); }
            PHP);

        try {
            $rule = new NoProcessConfigurationMutation;
            foreach ([[$rule], RuleCatalog::standard()] as $checks) {
                $results = (new Runner)->check([$path], $checks);
                $matches = $results->violations->where('rule', $rule->id());
                self::assertSame([12], $matches->pluck('line')->all());
            }
        } finally {
            unlink($path);
        }
    }
}
