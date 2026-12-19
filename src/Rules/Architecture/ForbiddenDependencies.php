<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use InvalidArgumentException;

/**
 * Rejects configured directions between namespace modules for class and trait dependencies.
 */
#[Rule(
    label: 'Forbidden module dependencies:',
    advice: 'Respect the configured dependency direction between namespace modules.',
    severity: 'error',
)]
final class ForbiddenDependencies extends Check
{
    /**
     * Directed namespace restrictions indexed by their normalized source prefix.
     *
     * @var array<string, list<string>>
     */
    private readonly array $forbidden;

    /**
     * Configure source namespace prefixes and the target prefixes they cannot depend on.
     *
     * @param array<string, list<string>> $forbidden Empty mappings impose no boundaries.
     */
    public function __construct(array $forbidden = [])
    {
        $prefixes = [];
        foreach ($forbidden as $source => $targets) {
            $prefix = $this->prefix($source);
            $prefixes[$prefix] = [...($prefixes[$prefix] ?? []), ...array_map($this->prefix(...), $targets)];
        }

        $this->forbidden = $prefixes;
    }

    /**
     * Include the namespace separator so similarly named siblings do not match.
     */
    private function prefix(mixed $prefix): string
    {
        $trimmed = is_string($prefix)
            ? trim($prefix, '\\')
            : throw new \TypeError('Dependency namespace prefixes must be strings.');
        throw_if($trimmed === '', InvalidArgumentException::class, 'Dependency namespace prefixes must not be empty.');

        return strtolower($trimmed).'\\';
    }

    /**
     * Identify the directed dependency policy in reports and configuration.
     */
    public function id(): string
    {
        return 'forbidden_dependencies';
    }

    /**
     * Reuse resolved type references without collecting unrelated analyses.
     *
     * @return list<string>
     */
    public function requiredAnalyses(): array
    {
        return ['structure', 'coupling'];
    }

    /**
     * Report each prohibited source-to-target edge once at the owning declaration.
     */
    public function checkFile(FileFacts $file): iterable
    {
        foreach ($file->metrics['classes'] as $name => $class) {
            foreach ($class['depends_on'] ?? [] as $dependency) {
                if (! $this->isForbidden($name, $dependency)) {
                    continue;
                }

                yield new Violation(
                    rule: $this->id(), file: $file->path, value: 1, threshold: 0,
                    class: $name, line: $class['line'],
                    message: sprintf('Forbidden dependency: %s -> %s. Move the dependency across the configured module boundary.', $name, $dependency),
                );
            }
        }
    }

    /**
     * Treat overlapping restrictions as a union without duplicating diagnostics.
     */
    private function isForbidden(string $source, string $target): bool
    {
        $sourceName = strtolower(ltrim($source, '\\')).'\\';
        $targetName = strtolower(ltrim($target, '\\')).'\\';
        foreach ($this->forbidden as $prefix => $targets) {
            if (! str_starts_with($sourceName, $prefix)) {
                continue;
            }

            foreach ($targets as $targetPrefix) {
                if (str_starts_with($targetName, $targetPrefix)) {
                    return true;
                }
            }
        }

        return false;
    }
}
