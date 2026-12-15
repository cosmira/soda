<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\Dependencies\ExternalParameterContracts;
use Cosmira\Soda\Analysis\InheritedParameterContracts;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;

/**
 * A call by name uses the selected implementation's parameter names at runtime.
 *
 * @phpstan-import-type ParameterTypes from InheritedParameterContracts
 * @phpstan-import-type ParameterType from InheritedParameterContracts
 * @phpstan-import-type MethodSignature from InheritedParameterContracts
 */
#[Rule(
    label: 'Renamed parameters in overrides:',
    advice: 'Keep inherited parameter names for named calls. Check callers of the concrete method before renaming.',
)]
final class NoRenamedParameters extends Check
{
    /**
     * Stable identifier for configuration and reports.
     */
    #[\Override]
    public function id(): string
    {
        return 'no_renamed_parameters';
    }

    /**
     * Use the same resolved parent and interface signatures as the unused-parameter rule.
     *
     * @return list<string>
     */
    #[\Override]
    public function requiredAnalyses(): array
    {
        return ['parameterContracts'];
    }

    /**
     * Only project declarations receive findings. Dependencies supply contracts.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkProject(ProjectFacts $project): iterable
    {
        $types = [];
        foreach ($project->files as $path => $facts) {
            foreach ($facts['parameterContracts'] ?? [] as $name => $type) {
                $key = CallableIdentity::contractKey($path, $name);
                if (array_key_exists($key, $types)) {
                    $type['ambiguous'] = true;
                }

                $types[$key] = ['file' => $path] + $type;
            }
        }

        $contracts = ExternalParameterContracts::resolve($types, array_keys($project->files));
        foreach ($types as $type) {
            if (($type['ambiguous'] ?? false) || $type['isTrait'] || $type['parents'] === []) {
                continue;
            }

            yield from $this->overrides($type['file'], $type, $contracts);
        }
    }

    /**
     * Optional additions have no inherited name. A variadic slot collects arbitrary keys.
     *
     * @param ParameterType  $type
     * @param ParameterTypes $contracts
     *
     * @return iterable<Violation>
     */
    private function overrides(string $file, array $type, array $contracts): iterable
    {
        foreach ($type['methods'] as $method => $signature) {
            if ($signature['private'] || $signature['parameters'] === []) {
                continue;
            }

            $names = $this->inheritedNames($type['parents'], $method, $contracts);
            foreach ($signature['parameters'] as $position => $parameter) {
                $expected = $names[$position] ?? null;
                if ($expected === null || $parameter['name'] === $expected) {
                    continue;
                }

                yield new Violation(
                    rule: $this->id(), file: $file, value: 1, threshold: 0,
                    method: $signature['name'], class: $type['name'], line: $parameter['line'],
                    message: sprintf('Parameter #%d is $%s. The inherited contract names it $%s. Calls using %s: may fail.', $position + 1, $parameter['name'], $expected, $expected),
                );
            }
        }
    }

    /**
     * Follow each path to its nearest declaration. Conflicting contracts have no single safe spelling.
     *
     * @param list<string>   $pending
     * @param ParameterTypes $contracts
     *
     * @return array<int, string|null>
     */
    private function inheritedNames(array $pending, string $method, array $contracts): array
    {
        $seen = [];
        $names = [];
        while ($pending !== []) {
            $key = array_pop($pending);
            $type = $contracts[$key] ?? null;
            if ($type === null || ($type['ambiguous'] ?? false) || array_key_exists($key, $seen)) {
                continue;
            }

            $seen[$key] = true;
            $methods = $type['methods'];
            $signature = $methods[$method] ?? null;
            if ($signature === null) {
                array_push($pending, ...$type['parents']);

                continue;
            }

            if (! $this->isContract($method, $signature)) {
                continue;
            }

            foreach ($signature['parameters'] as $position => $parameter) {
                $name = $parameter['name'];
                $names[$position] = array_key_exists($position, $names) && $names[$position] !== $name ? null : $name;
            }
        }

        return $names;
    }

    /**
     * Concrete constructors and private methods do not impose an override signature.
     *
     * @param MethodSignature $signature
     */
    private function isContract(string $method, array $signature): bool
    {
        return ! $signature['private'] && ($method !== '__construct' || $signature['constructorContract']);
    }
}
