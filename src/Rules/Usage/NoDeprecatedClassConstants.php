<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\Dependencies\ComposerTypeSources;
use Cosmira\Soda\Analysis\FactCollector;
use Cosmira\Soda\Analysis\ParserException;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Support\ConfigException;
use PhpParser\Error;

#[Rule(
    label: 'Deprecated class constants:',
    advice: 'Use the supported replacement recommended by the constant declaration.',
)]
final class NoDeprecatedClassConstants extends Check
{
    /**
     * Stable identifier for configuration and reports.
     */
    #[\Override]
    public function id(): string
    {
        return 'no_deprecated_class_constants';
    }

    /**
     * Resolve references only after all project declarations are available.
     *
     * @return list<string>
     */
    #[\Override]
    public function requiredAnalyses(): array
    {
        return ['classConstants'];
    }

    /**
     * Cache dependency declarations only within this run.
     *
     * @throws ConfigException
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkProject(ProjectFacts $project): iterable
    {
        $owners = [];
        foreach ($project->files as $facts) {
            foreach ($facts['constantOwners'] ?? [] as $class => $constants) {
                $owners[$class] = array_key_exists($class, $owners) ? [] : $constants;
            }
        }

        $sources = ComposerTypeSources::discover(array_keys($project->files));
        $collector = new FactCollector;
        foreach ($project->files as $path => $facts) {
            foreach ($facts['constantReads'] ?? [] as $read) {
                $class = $read['class'];
                $key = strtolower($class);
                $owners[$key] ??= $this->externalConstants($class, $sources, $collector);
                $constants = $owners[$key];
                $note = $constants[$read['name']] ?? null;
                if ($note === null) {
                    continue;
                }

                yield new Violation(
                    rule: $this->id(), file: $path, value: 1, threshold: 0, line: $read['line'],
                    message: trim(sprintf('%s::%s is deprecated. %s', $class, $read['name'], $note)),
                );
            }
        }
    }

    /**
     * Read PSR-4 candidates as syntax only. Ambiguous source paths cannot identify one declaration.
     *
     * @throws ConfigException
     *
     * @return array<string, string>
     */
    private function externalConstants(string $class, ComposerTypeSources $sources, FactCollector $collector): array
    {
        $paths = $sources->locate($class);
        if (count($paths) !== 1) {
            return [];
        }

        try {
            $facts = $collector->collect($paths[0], ['classConstants']);
        } catch (ParserException $error) {
            throw new ConfigException($error->getMessage(), 0, $error);
        } catch (Error $error) {
            throw new ConfigException('Cannot parse '.$paths[0].': '.$error->getMessage(), 0, $error);
        }

        $owners = $facts->metrics['constantOwners'] ?? [];

        return $owners[strtolower($class)] ?? [];
    }
}
