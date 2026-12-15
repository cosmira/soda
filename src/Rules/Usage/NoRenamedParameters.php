<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Usage;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\Composition\BehaviorComposition;
use Cosmira\Soda\Analysis\Dependencies\ExternalParameterContracts;
use Cosmira\Soda\Analysis\InheritedParameterContracts;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Support\ConfigException;

/**
 * A call by name uses the selected implementation's parameter names at runtime.
 *
 * @phpstan-import-type Methods from BehaviorComposition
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
        return ['parameterContracts', 'classBehavior'];
    }

    /**
     * Only project declarations receive findings. Dependencies supply contracts.
     *
     * @throws ConfigException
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
        $surfaces = (new BehaviorComposition)->project($project);
        $types = array_filter($types, static fn (array $type): bool => ! ($type['ambiguous'] ?? false));
        $expected = [];
        foreach ($types as $owner => $type) {
            if ($type['isTrait'] || $type['parents'] === []) {
                continue;
            }

            $surface = $surfaces[$owner] ?? [];
            foreach ($this->implementations($owner, $type, $surface['methods'] ?? []) as $method => $origin) {
                $expected[$origin] = $this->inheritedNames($type['parents'], $method, $contracts, $expected[$origin] ?? []);
            }
        }

        foreach ($types as $owner => $type) {
            yield from $this->overrides($owner, $type['file'], $type, $expected);
        }
    }

    /**
     * A trait alias has its own contract name but shares the original parameter declaration.
     *
     * @param ParameterType $type
     * @param Methods       $methods
     *
     * @return iterable<string, string>
     */
    private function implementations(string $owner, array $type, array $methods): iterable
    {
        foreach ($type['methods'] as $name => $signature) {
            if ($signature['private'] || $signature['parameters'] === []) {
                continue;
            }

            yield $name => $owner.'::'.$name;
        }

        foreach (array_diff_key($methods, $type['methods']) as $name => $body) {
            if ($body['scope'] !== $owner || $body['abstract'] || $body['visibility'] === 'private') {
                continue;
            }

            yield $name => $body['origin'];
        }
    }

    /**
     * Optional additions have no inherited name. A variadic slot collects arbitrary keys.
     *
     * @param ParameterType                          $type
     * @param array<string, array<int, string|null>> $contracts
     *
     * @return iterable<Violation>
     */
    private function overrides(string $owner, string $file, array $type, array $contracts): iterable
    {
        foreach ($type['methods'] as $method => $signature) {
            $names = $contracts[$owner.'::'.$method] ?? [];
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
     * @param array<int, string|null> $names
     * @param list<string>            $pending
     * @param ParameterTypes          $contracts
     *
     * @return array<int, string|null>
     */
    private function inheritedNames(array $pending, string $method, array $contracts, array $names): array
    {
        $seen = [];
        while ($pending !== []) {
            $key = array_pop($pending);
            $type = $contracts[$key] ?? null;
            if (($type['ambiguous'] ?? false) || array_key_exists($key, $seen)) {
                continue;
            }

            $seen[$key] = true;
            $methods = $type['methods'] ?? [];
            $signature = $methods[$method] ?? null;
            if ($type !== null && $signature === null) {
                array_push($pending, ...$type['parents']);

                continue;
            }

            $parameters = $signature === null
                ? $this->nativeNames($key, $method)
                : $this->declaredNames($method, $signature);
            foreach ($parameters as $position => $name) {
                $names[$position] = array_key_exists($position, $names) && $names[$position] !== $name ? null : $name;
            }
        }

        return $names;
    }

    /**
     * Concrete constructors and private methods do not impose an override signature.
     *
     * @param MethodSignature $signature
     *
     * @return array<int, string>
     */
    private function declaredNames(string $method, array $signature): array
    {
        if ($signature['private'] || ($method === '__construct' && ! $signature['constructorContract'])) {
            return [];
        }

        return array_column($signature['parameters'], 'name');
    }

    /**
     * Only the running PHP's internal declarations are authoritative outside the source graph.
     *
     * @return array<int, string>
     */
    private function nativeNames(string $type, string $method): array
    {
        if (! class_exists($type, false) && ! interface_exists($type, false)) {
            return [];
        }

        try {
            $signature = new \ReflectionMethod($type, $method);
        } catch (\ReflectionException) {
            return [];
        }

        if (! $signature->isInternal() || $signature->isPrivate() || ($signature->isConstructor() && ! $signature->isAbstract())) {
            return [];
        }

        $names = [];
        foreach ($signature->getParameters() as $parameter) {
            if ($parameter->isVariadic()) {
                break;
            }

            $names[] = $parameter->getName();
        }

        return $names;
    }
}
