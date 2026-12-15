<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;

#[Rule(
    label: 'Forwarding arrow functions:',
    advice: 'Pass the method directly when the consumer calls it positionally.',
)]
final class PreferFirstClassCallable extends Check
{
    /**
     * Identify the rule in configuration and reports.
     */
    public function id(): string
    {
        return 'prefer_first_class_callable';
    }

    /**
     * Resolve named static targets without retaining syntax trees.
     *
     * @return list<string>
     */
    #[\Override]
    public function requiredAnalyses(): array
    {
        return ['forwardingArrows'];
    }

    /**
     * Local callbacks have both declarations in the same lexical scope.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        $arrows = $file->metrics['forwardingArrows'] ?? [];
        foreach ($arrows['local'] ?? [] as $call) {
            yield $this->finding($file->path, $call['line'], $call['name']);
        }
    }

    /**
     * A duplicate class name prevents choosing a signature by file order.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkProject(ProjectFacts $project): iterable
    {
        $targets = [];
        foreach ($project->files as $facts) {
            $arrows = $facts['forwardingArrows'] ?? [];
            foreach ($arrows['targets'] ?? [] as $target) {
                $class = $target['class'];
                $targets[$class] = array_key_exists($class, $targets) ? [] : $target['methods'];
            }
        }

        foreach ($project->files as $path => $facts) {
            $arrows = $facts['forwardingArrows'] ?? [];
            foreach ($arrows['calls'] ?? [] as $call) {
                $methods = $targets[$call['class']] ?? [];
                if (($methods[$call['method']] ?? null) === $call['signature']) {
                    yield $this->finding($path, $call['line'], $call['name']);
                }
            }
        }
    }

    /**
     * Named invocation or reflection can observe a different parameter name.
     */
    private function finding(string $path, int $line, string $name): Violation
    {
        return new Violation(
            rule: $this->id(), file: $path, value: 1, threshold: 0,
            line: $line,
            message: sprintf('For positional callbacks, pass %s(...) directly.', $name),
        );
    }
}
