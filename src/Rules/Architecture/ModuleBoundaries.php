<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use InvalidArgumentException;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\NodeFinder;

/**
 * Keep sibling modules private except for their exported namespaces.
 */
#[Rule(
    label: 'Private module dependencies:',
    advice: "Use the target module's exported namespaces instead of its internals.",
    severity: 'error',
)]
final class ModuleBoundaries extends Check
{
    /**
     * Normalized root namespace including the trailing separator.
     */
    private readonly string $namespace;

    /**
     * Exported namespaces relative to a module, including a trailing separator.
     *
     * @var list<string>
     */
    private readonly array $exports;

    /**
     * Module names that permit unrestricted sibling access.
     *
     * @var list<string>
     */
    private readonly array $except;

    /**
     * Modules are the immediate children of the configured root namespace.
     *
     * @param list<string> $exports Public namespace prefixes relative to each module.
     * @param list<string> $except  Module names whose internals remain accessible.
     */
    public function __construct(string $namespace, array $exports, array $except = [])
    {
        $this->namespace = self::normalizedName($namespace).'\\';
        $this->exports = array_map(static fn (mixed $export): string => self::normalizedName($export).'\\', $exports);
        $this->except = array_map(self::normalizedName(...), $except);
    }

    /**
     * Each configured name must survive removal of optional namespace separators.
     */
    private static function normalizedName(mixed $name): string
    {
        $normalized = is_string($name)
            ? strtolower(trim($name, '\\'))
            : throw new \TypeError('Module boundary prefixes must be strings.');
        throw_if($normalized === '', InvalidArgumentException::class, 'Module boundary prefixes must not be empty.');

        return $normalized;
    }

    /**
     * Identify violations of module encapsulation.
     */
    public function id(): string
    {
        return 'module_boundaries';
    }

    /**
     * Use the same resolved type references as the dependency direction checks.
     *
     * @return list<string>
     */
    public function requiredAnalyses(): array
    {
        return ['structure', 'coupling'];
    }

    /**
     * Report each private cross-module reference at its owning declaration.
     */
    public function checkFile(FileFacts $file): iterable
    {
        $dependencies = $file->metrics['typeDependencies'] ?? [];
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, ClassLike::class) as $type) {
            $name = ($type->namespacedName ?? null)?->toString();
            if ($name === null) {
                continue;
            }

            $source = $this->relativeType($name);
            if ($source === null) {
                continue;
            }

            [$sourceModule] = $source;
            foreach ($dependencies[$name] ?? [] as $dependency) {
                if (! $this->isPrivateDependency($sourceModule, $dependency)) {
                    continue;
                }

                yield new Violation(
                    rule: $this->id(), file: $file->path, value: 1, threshold: 0,
                    class: $name, line: $type->getStartLine(),
                    message: sprintf('Private module dependency: %s -> %s. Use an exported namespace of the target module.', $name, $dependency),
                );
            }
        }
    }

    /**
     * Same-module references and explicitly public target namespaces remain accessible.
     */
    private function isPrivateDependency(string $sourceModule, string $dependency): bool
    {
        $target = $this->relativeType($dependency);
        if ($target === null) {
            return false;
        }

        [$targetModule, $type] = $target;
        if ($sourceModule === $targetModule || in_array($targetModule, $this->except, true)) {
            return false;
        }

        foreach ($this->exports as $export) {
            if (str_starts_with($type, $export)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Strip the root without confusing similarly named namespaces or root-level types with modules.
     *
     * @return array{string, string}|null
     */
    private function relativeType(string $type): ?array
    {
        $normalized = strtolower(ltrim($type, '\\'));
        if (! str_starts_with($normalized, $this->namespace)) {
            return null;
        }

        $relative = substr($normalized, strlen($this->namespace));
        $separator = strpos($relative, '\\');

        return $separator === false ? null : [substr($relative, 0, $separator), substr($relative, $separator + 1)];
    }
}
