<?php

declare(strict_types=1);

namespace Cosmira\Soda\Config;

use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Support\ConfigException;
use Cosmira\Soda\Support\FnmatchPathExclusion;
use ReflectionClass;

/**
 * Configuration container for `soda.php`.
 *
 * Start with {@see Soda::configure()} and add rule instances directly:
 *
 * @example
 *   return Soda::configure()
 *       ->withPaths([
 *           'src/',
 *       ])
 *       ->with([
 *           new MaxFileLoc(700),
 *           new MaxMethodLength(100),
 *           new MaxCyclomaticComplexity(10),
 *       ]);
 */
final class SodaConfig
{
    /**
     * Rule instances executed in their registration order.
     *
     * @var list<Check>
     */
    private array $checkers = [];

    /**
     * Source paths registered through the fluent configuration API.
     *
     * @var list<non-empty-string>
     */
    private array $paths = [];

    /**
     * Exclusion paths expanded against each analysis root, matching CLI exclusions.
     *
     * @var list<non-empty-string>
     */
    private array $excludedPaths = [];

    /**
     * Traits measured at their declaration instead of in every consumer.
     *
     * @var list<non-empty-string>
     */
    private array $sharedTraits = [];

    /**
     * Register a single rule checker by class name.
     *
     * Prefer {@see with()} with an instance when the rule needs constructor args.
     *
     * @param class-string<Check> $ruleClass
     *
     * @throws ConfigException           when the rule cannot be constructed without arguments
     * @throws \InvalidArgumentException when the class does not exist or does not implement {@see Check}
     */
    public function rule(string $ruleClass): self
    {
        throw_if($ruleClass === '', \InvalidArgumentException::class, 'Rule class name must be non-empty.');
        $classExists = class_exists($ruleClass);

        if (! $classExists) {
            throw new \InvalidArgumentException(sprintf('Rule class not found: %s', $ruleClass));
        }

        $isA = is_a($ruleClass, Check::class, true);

        if (! $isA) {
            throw new \InvalidArgumentException(
                sprintf('%s must implement %s.', $ruleClass, Check::class)
            );
        }

        $rule = new ReflectionClass($ruleClass);
        throw_if(
            ! $rule->isInstantiable() || ($rule->getConstructor()?->getNumberOfRequiredParameters() ?? 0) > 0,
            ConfigException::class,
            $ruleClass.' cannot be constructed without arguments. Pass a configured instance to with().'
        );

        $this->checkers[] = $rule->newInstance();

        return $this;
    }

    /**
     * Register paths analyzed when `soda quality` is called without arguments.
     *
     * @param list<non-empty-string> $paths
     */
    public function withPaths(array $paths): self
    {
        array_push($this->paths, ...$this->validatedPaths($paths));

        return $this;
    }

    /**
     * Exclude generated or external sources without changing the analysis roots.
     *
     * @param list<non-empty-string> $paths Relative paths expand against each analysis root; absolute paths apply directly.
     */
    public function exclude(array $paths): self
    {
        array_push($this->excludedPaths, ...$this->validatedPaths($paths));

        return $this;
    }

    /**
     * Exclusions combined with CLI paths before source discovery.
     *
     * @return list<non-empty-string>
     */
    public function excludedPaths(): array
    {
        return $this->excludedPaths;
    }

    /**
     * Register rule instances directly.
     *
     * This is the primary API. Pass {@see Check} instances. Each rule class carries its own threshold
     * via its constructor — no global config object required.
     *
     * @param array<Check> $rules
     *
     * @throws \InvalidArgumentException when an element is not a Check
     *
     * @example
     *   return Soda::configure()
     *       ->with([
     *           new MaxFileLoc(700),
     *           new MaxCyclomaticComplexity(10),
     *           new UselessVariableRule(),
     *       ]);
     */
    public function with(array $rules): self
    {
        foreach ($rules as $rule) {
            if (! $rule instanceof Check) {
                throw new \InvalidArgumentException(sprintf(
                    'Each entry in with() must extend %s, got %s.',
                    Check::class,
                    get_debug_type($rule),
                ));
            }
        }

        array_push($this->checkers, ...array_values($rules));

        return $this;
    }

    /**
     * Returns all registered checkers in registration order.
     *
     * @return list<Check>
     */
    public function checks(): array
    {
        return $this->checkers;
    }

    /**
     * Return the source paths registered for analysis without command-line arguments.
     *
     * @return list<non-empty-string>
     */
    public function paths(): array
    {
        return $this->paths;
    }

    /**
     * Count shared behavior once without excluding its consumers from class metrics.
     *
     * @param array<non-empty-string> $traits Fully qualified trait names.
     */
    public function withSharedTraits(array $traits): self
    {
        foreach ($traits as $trait) {
            throw_if(
                ! is_string($trait) || trim(ltrim($trait, '\\')) === '',
                \InvalidArgumentException::class,
                'Each shared trait must have a non-empty name.',
            );
        }

        array_push($this->sharedTraits, ...array_values($traits));

        return $this;
    }

    /**
     * Return the trait names supplied across all configuration calls.
     *
     * @return list<non-empty-string>
     */
    public function sharedTraits(): array
    {
        return $this->sharedTraits;
    }

    /**
     * Validate the entire batch before changing the configured search roots or exclusions.
     *
     * @param array<array-key, mixed> $paths
     *
     * @return list<non-empty-string>
     */
    private function validatedPaths(array $paths): array
    {
        $valid = [];
        foreach ($paths as $path) {
            if (! is_string($path) || $path === '' || ! FnmatchPathExclusion::isValidOperand($path)) {
                throw new \InvalidArgumentException(sprintf('Paths must be non-empty strings without null bytes and shorter than %d bytes.', PHP_MAXPATHLEN));
            }

            $valid[] = $path;
        }

        return $valid;
    }
}
