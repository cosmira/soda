<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Structure;

use Cosmira\Soda\Analysis\Composition\BehaviorComposition;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Rules\Structure\Delegation\TrivialDelegatingClassAnalyzer;

/**
 * Reports behavior-free classes that only pass their operations through to one dependency.
 *
 * @phpstan-import-type ProjectDeclaration from BehaviorComposition
 *
 * @example soda.php: `new NoTrivialDelegatingClasses()`
 */
#[Rule(
    label: 'Trivial delegating classes:',
    advice: 'Call the collaborator directly when the wrapper adds no concept. Keep genuine adapters and boundaries; adding an interface alone does not simplify the call path.',
)]
final class NoTrivialDelegatingClasses extends Check
{
    /**
     * Both a wrapper and its implemented interfaces can identify a required boundary.
     *
     * @var array<string, true>
     */
    private readonly array $contracts;

    /**
     * Preserve exact established boundary classes or interfaces supplied by the owning project.
     *
     * @param list<string> $contracts Qualified boundary class or interface names.
     */
    public function __construct(array $contracts = [])
    {
        $this->contracts = array_fill_keys(array_map(strtolower(...), $contracts), true);
    }

    /**
     * Request effective class behavior facts before this rule runs.
     *
     * @return list<string>
     */
    #[\Override]
    public function requiredAnalyses(): array
    {
        return ['classBehavior'];
    }

    /**
     * Evaluate inherited and trait-composed wrappers after all declarations are available.
     */
    public function checkProject(ProjectFacts $project): iterable
    {
        foreach ((new BehaviorComposition)->project($project) as $type) {
            if (! $this->isTransparentComposition($type)) {
                continue;
            }

            $methods = $type['methods'];
            unset($methods['__construct']);
            $names = array_column($methods, 'name');
            yield new Violation(
                rule: $this->id(), file: $type['file'], value: 1, threshold: 0, method: count($names) === 1 ? $names[0] : null,
                class: $type['name'], line: $type['line'],
                message: $type['name'].' only forwards unchanged arguments through its composed operations: '.implode(', ', $names).'. Remove the transparent wrapper; traits and inheritance do not add a responsibility.',
            );
        }
    }

    /**
     * Require a concrete composed class whose complete surface contributes only forwarding.
     *
     * @param ProjectDeclaration $type
     */
    private function isTransparentComposition(array $type): bool
    {
        $isComposed = $type['parent'] !== null || $type['uses'] !== [];
        $isConcrete = $type['kind'] === 'class' && ! $type['abstract'];
        if (! $isComposed || ! $isConcrete || $type['unknown'] !== [] || $this->isContract($type['name'], $type['contracts'])) {
            return false;
        }

        $methods = $type['methods'];
        $constructor = $methods['__construct'] ?? ['constructor' => '*'];
        unset($methods['__construct']);
        $delegates = array_unique(array_column($methods, 'delegate'));
        $delegate = array_key_first($type['properties']);

        return count($type['properties']) === 1 && $type['blockedReads'] === [] && $delegates === [$delegate]
            && in_array($constructor['constructor'], ['*', $delegate], true);
    }

    /**
     * Evaluate this rule using the already collected file facts.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        $findings = (new TrivialDelegatingClassAnalyzer)->analyze($file->nodes);
        $violations = [];

        foreach ($findings as $finding) {
            $declarations = $file->metrics['classBehavior'] ?? [];
            $type = $declarations[strtolower($finding->class)] ?? [];
            if ($this->isContract($finding->class, $type['contracts'] ?? [])) {
                continue;
            }

            $methods = implode(', ', $finding->methods);
            $isSingleMethod = count($finding->methods) === 1;
            $violations[] = new Violation(
                rule: $this->id(),
                file: $file->path,
                value: 1,
                threshold: 0,
                method: $isSingleMethod ? $finding->methods[0] : null,
                class: $finding->class,
                line: $finding->line,
                message: sprintf(
                    '%s only forwards unchanged arguments to $this->%s in: %s. Call the collaborator directly unless this boundary has a concrete responsibility; adding an interface alone does not simplify it.',
                    $finding->class,
                    $finding->delegate,
                    $methods,
                ),
            );
        }

        return $violations;
    }

    /**
     * Source markers alone never exempt a class; a matching configured contract is required.
     *
     * @param list<string> $contracts
     */
    private function isContract(string $name, array $contracts): bool
    {
        foreach ([strtolower($name), ...$contracts] as $identity) {
            if (array_key_exists($identity, $this->contracts)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return the stable rule identifier used in configuration and reports.
     */
    #[\Override]
    public function id(): string
    {
        return 'no_trivial_delegating_classes';
    }
}
