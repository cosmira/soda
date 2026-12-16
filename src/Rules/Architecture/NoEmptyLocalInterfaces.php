<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\Dependencies\ExternalParameterContracts;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Support\ConfigException;

/**
 * Rejects local marker interfaces unless an explicit external protocol requires them.
 *
 * @phpstan-import-type MethodSignature from \Cosmira\Soda\Analysis\InheritedParameterContracts
 *
 * @phpstan-type Contract array{
 *     isInterface: bool, hasProperties: bool, parents: list<string>,
 *     methods: list<string>|array<string, MethodSignature>, ...
 * }
 */
#[Rule(
    label: 'Empty local interfaces:',
    advice: 'Remove decorative marker interfaces; list required external protocols explicitly.',
    severity: 'error',
)]
final class NoEmptyLocalInterfaces extends Check
{
    /**
     * Allow marker interfaces required by explicitly named external protocols.
     *
     * @param list<string> $protocols Qualified marker interfaces required by an external protocol.
     */
    public function __construct(
        /**
         * External marker interfaces exempted from the empty-contract restriction.
         */
        private readonly array $protocols = [],
    ) {}

    /**
     * Report interfaces whose complete declared and inherited contract is empty.
     *
     * @throws ConfigException
     *
     * @return iterable<Violation>
     */
    public function checkProject(ProjectFacts $project): iterable
    {
        $interfaces = [];
        $tested = [];
        $excluded = array_fill_keys(array_map(strtolower(...), $this->protocols), false);
        foreach ($project->files as $file => $facts) {
            $usage = $facts['interfaceUsage'] ?? [];
            $tested += $usage['typeTests'] ?? [];
            foreach ($usage['declarations'] ?? [] as $declaration) {
                $key = strtolower($declaration['name']);
                if (array_key_exists($key, $interfaces)) {
                    $excluded[$key] = false;
                }

                $interfaces[$key] = $declaration + ['file' => $file];
            }
        }

        $contracts = ExternalParameterContracts::resolve($interfaces, array_keys($project->files));
        foreach ($interfaces as $key => $declaration) {
            $seen = $excluded;
            if (array_key_exists($key, $tested) || ! $this->isEmpty($key, $contracts, $seen)) {
                continue;
            }

            yield new Violation(
                rule: $this->id(), file: $declaration['file'], value: 1, threshold: 0,
                class: $declaration['name'], line: $declaration['line'],
                message: $declaration['name'].' declares no methods or properties and its complete inherited contract is empty. Remove the marker interface or declare its required protocol explicitly.',
            );
        }
    }

    /**
     * Excluded contracts stop the search. Revisiting a cycle adds no members.
     *
     * @param array<string, Contract> $interfaces
     * @param array<string, bool>     $seen
     */
    private function isEmpty(string $key, array $interfaces, array &$seen): bool
    {
        if (array_key_exists($key, $seen)) {
            return $seen[$key];
        }

        $seen[$key] = true;

        $declaration = $interfaces[$key] ?? null;
        if ($declaration === null) {
            return $this->isEmptyNativeInterface($key);
        }

        if (! $declaration['isInterface'] || $declaration['hasProperties'] || $declaration['methods'] !== []) {
            return false;
        }

        foreach ($declaration['parents'] as $parent) {
            if (! $this->isEmpty($parent, $interfaces, $seen)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Only internal interfaces expose trusted runtime contracts without autoloading.
     */
    private function isEmptyNativeInterface(string $name): bool
    {
        if (! interface_exists($name, false)) {
            return false;
        }

        $interface = new \ReflectionClass($name);

        return $interface->isInternal() && $interface->getMethods() === [] && $interface->getProperties() === [];
    }

    /**
     * Identify this check in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_empty_local_interfaces';
    }

    /**
     * Declare the fact collectors required by this check.
     */
    public function requiredAnalyses(): array
    {
        return ['interfaceUsage'];
    }
}
