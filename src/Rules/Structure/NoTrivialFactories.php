<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Structure;

use Cosmira\Soda\Analysis\Dependencies\ExternalParameterContracts;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\InheritedParameterContracts;
use Cosmira\Soda\Analysis\ParserException;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Analysis\Usage\ForwardedConstruction;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Support\ConfigException;

/**
 * Reports methods that only forward construction arguments, regardless of decorative metadata.
 *
 * @phpstan-import-type FactoryFacts from ForwardedConstruction
 * @phpstan-import-type FactoryType from ForwardedConstruction
 * @phpstan-import-type ParameterType from InheritedParameterContracts
 * @phpstan-import-type ParameterTypes from InheritedParameterContracts
 */
#[Rule(
    label: 'Trivial factories:',
    advice: 'Consider direct construction. Preserve parameter and return type contracts, named arguments and useful creation boundaries.',
)]
final class NoTrivialFactories extends Check
{
    /**
     * Published factory entry points remain available even when they only forward arguments.
     *
     * @var array<string, true>
     */
    private readonly array $contracts;

    /**
     * Preserve explicitly identified published entry points, never decorative source markers.
     *
     * @param list<string> $contracts Qualified Class::method names whose API must remain available.
     */
    public function __construct(array $contracts = [])
    {
        $this->contracts = array_fill_keys(array_map(strtolower(...), $contracts), true);
    }

    use ForwardedConstruction;

    /**
     * Direct file consumers retain local behavior; the Runner defers to project facts.
     *
     * @throws ConfigException
     * @throws ParserException
     *
     * @return iterable<Violation>
     */
    public function checkFile(FileFacts $file): iterable
    {
        if (array_key_exists('factoryConstruction', $file->metrics)) {
            return;
        }

        $types = InheritedParameterContracts::collect($file->nodes);
        $hooks = ExternalParameterContracts::resolve($types, [$file->path]);
        yield from $this->violations($file->path, self::factoryConstruction($file->nodes), $hooks, [], []);
    }

    /**
     * Match observed native inputs against the selected open declaration in this project.
     *
     * @throws ConfigException
     *
     * @return iterable<Violation>
     */
    public function checkProject(ProjectFacts $project): iterable
    {
        $types = [];
        $calls = [];
        foreach ($project->files as $facts) {
            $construction = $facts['factoryConstruction'] ?? [];
            foreach ($construction['types'] ?? [] as $name => $type) {
                $types[$name] = array_key_exists($name, $types) ? ['open' => false, 'methods' => [], 'parent' => null, 'traits' => true] : $type;
            }

            array_push($calls, ...($construction['calls'] ?? []));
        }

        $observed = [];
        foreach ($calls as $call) {
            $origin = $this->incomingFactoryOrigin($types, $call['receiver'], $call['method'], $call['arity']);
            if ($origin !== null) {
                $observed[$origin] = true;
            }
        }

        $declared = $this->projectDeclarations($project);
        foreach ($project->files as $file => $facts) {
            $construction = $facts['factoryConstruction'] ?? null;
            if ($construction === null || $construction['candidates'] === []) {
                continue;
            }

            $hooks = ExternalParameterContracts::resolve($facts['parameterContracts'] ?? [], [$file]);
            yield from $this->violations($file, $construction, $hooks, $observed, $declared);
        }
    }

    /**
     * Only unique project declarations can fill gaps in a file's Composer ancestry.
     *
     * @return ParameterTypes
     */
    private function projectDeclarations(ProjectFacts $project): array
    {
        $declared = [];
        foreach ($project->files as $facts) {
            foreach ($facts['parameterContracts'] ?? [] as $name => $type) {
                if (array_key_exists($name, $declared)) {
                    $type['ambiguous'] = true;
                }

                $declared[$name] = $type;
            }
        }

        return $declared;
    }

    /**
     * Trait adaptations and unresolved ancestry do not establish an incoming dispatch target.
     *
     * @param array<string, FactoryType> $types
     */
    private function incomingFactoryOrigin(array $types, string $receiver, string $method, int $arity): ?string
    {
        $bound = $types[$receiver] ?? [];
        if (! ($bound['open'] ?? false)) {
            return null;
        }

        $seen = [];
        $current = $receiver;
        while (array_key_exists($current, $types) && ! array_key_exists($current, $seen)) {
            $seen[$current] = true;
            $type = $types[$current];
            if ($type['traits']) {
                return null;
            }

            $methods = $type['methods'];
            if (array_key_exists($method, $methods)) {
                $selected = $methods[$method];

                return $selected['open'] && $selected['arity'] === $arity ? $selected['origin'] : null;
            }

            $current = strtolower($type['parent'] ?? '');
        }

        return null;
    }

    /**
     * Preserve diagnostic provenance and existing declared hook contracts for every candidate.
     *
     * @param FactoryFacts        $construction
     * @param ParameterTypes      $hooks
     * @param array<string, true> $observed
     * @param ParameterTypes      $declared
     *
     * @return iterable<Violation>
     */
    private function violations(string $file, array $construction, array $hooks, array $observed, array $declared): iterable
    {
        foreach ($construction['candidates'] as $candidate) {
            if (array_key_exists($candidate['identity'], $this->contracts) || array_key_exists($candidate['identity'], $observed)
                || $this->isRequired($hooks, $declared, $candidate['class'], $candidate['method'])) {
                continue;
            }

            yield new Violation(
                rule: $this->id(), file: $file, value: 1, threshold: 0,
                method: $candidate['method'], class: $candidate['class'], line: $candidate['line'],
                message: sprintf('%s::%s() only constructs %s and forwards all parameters unchanged. Consider constructing %s at the call site.',
                    $candidate['class'], $candidate['method'], $candidate['creation'], $candidate['creation']),
            );
        }
    }

    /**
     * Identify this standard check in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_trivial_factories';
    }

    /**
     * Retain scalar creation candidates and source contract declarations until project resolution.
     *
     * @return list<string>
     */
    public function requiredAnalyses(): array
    {
        return ['factoryConstruction'];
    }

    /**
     * A hook requires positive contract evidence, not a conventional method name alone.
     *
     * @param ParameterTypes $types
     * @param ParameterTypes $declared
     */
    private function isRequired(array $types, array $declared, string $class, string $method): bool
    {
        $class = strtolower($class);
        $method = strtolower($method);
        $pending = [$class];
        $visited = [];
        while ($pending !== []) {
            $name = array_pop($pending);
            if (array_key_exists($name, $visited)) {
                continue;
            }

            $visited[$name] = true;
            $type = $types[$name] ?? $declared[$name] ?? null;
            if ($type === null || ($type['ambiguous'] ?? false)) {
                continue;
            }

            if ($this->isDispatchMatch($type, $method, $class)) {
                return true;
            }

            array_push($pending, ...$type['parents'], ...array_map(strtolower(...), $type['traitNames']));
        }

        return false;
    }

    /**
     * Match method names proved by calls on the declaring receiver.
     *
     * @param ParameterType $type
     */
    private function isDispatchMatch(array $type, string $method, string $class): bool
    {
        $methods = $type['methods'];
        $signature = $methods[$method] ?? [];
        $isInherited = strtolower($type['name']) !== $class && ! ($signature['private'] ?? true);
        if ($isInherited || array_key_exists($method, $type['factoryHooks'])) {
            return true;
        }

        if (! ($signature['overridable'] ?? true)) {
            return false;
        }

        foreach ($type['factoryDispatch'] as $pattern) {
            if (preg_match($pattern, $method) === 1) {
                return true;
            }
        }

        return false;
    }
}
