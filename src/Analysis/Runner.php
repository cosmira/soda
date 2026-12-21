<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Contracts\ResearchCheck;
use Cosmira\Soda\Reporting\QualityResult;
use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Support\ConfigException;
use PhpParser\Error;

class Runner
{
    /**
     * Paths where class metrics use only the class body.
     *
     * @var list<non-empty-string>
     */
    private array $classBodyPaths = [];

    /**
     * Supply the PHP fact collector used for this analysis run.
     *
     * @param FactCollector $collector Collects file and project facts requested by the selected checks.
     */
    public function __construct(private readonly FactCollector $collector = new FactCollector()) {}

    /**
     * Scope class metric settings to one run without changing an injected runner.
     *
     * @param list<non-empty-string> $paths Paths and filename masks.
     */
    public function withClassBodyPaths(array $paths): static
    {
        if ($paths === $this->classBodyPaths) {
            return $this;
        }

        $runner = clone $this;
        $runner->classBodyPaths = $paths;

        return $runner;
    }

    /**
     * Execute configured rules over each parsed file, then the scalar project facts.
     *
     * @param list<non-empty-string> $files
     * @param list<Check>            $checks
     *
     * @throws ConfigException
     */
    public function check(array $files, array $checks): QualityResult
    {
        $required = $this->requiredAnalyses($checks);
        $project = new ProjectFacts();
        $violations = $this->analyseFiles($files, $checks, $required, $project);

        [$projectViolations, $research] = $this->analyseProject($checks, $project);
        array_push($violations, ...$projectViolations);

        return new QualityResult($violations, $research);
    }

    /**
     * Parse every requested file, run the file checks and accumulate shared project facts.
     *
     * @param list<non-empty-string> $files
     * @param list<Check>            $checks
     * @param list<string>           $required
     *
     * @return list<Violation>
     */
    private function analyseFiles(array $files, array $checks, array $required, ProjectFacts $project): array
    {
        $violations = [];
        foreach (array_unique($files) as $path) {
            array_push($violations, ...$this->analyseFile($path, $checks, $required, $project));
        }

        return $violations;
    }

    /**
     * Analyze one file and record its facts, or report an unparseable source instead.
     *
     * @param list<Check>  $checks
     * @param list<string> $required
     *
     * @return list<Violation>
     */
    private function analyseFile(string $path, array $checks, array $required, ProjectFacts $project): array
    {
        try {
            $file = $this->collector->collect($path, $required);
        } catch (ParserException $parserException) {
            return [$this->parseErrorViolation($path, $parserException)];
        }

        $violations = [];
        foreach ($checks as $check) {
            if ($check->isExcludedPath($path)) {
                continue;
            }

            foreach ($check->checkFile($file) as $violation) {
                if ($violation->rule === 'parse_error') {
                    return [$violation];
                }

                $violations[] = $violation;
            }
        }

        $project->add($file);

        return $violations;
    }

    /**
     * Build the diagnostic raised when a file cannot be parsed at all.
     */
    private function parseErrorViolation(string $path, ParserException $error): Violation
    {
        $cause = $error->getPrevious();

        return new Violation(
            rule: 'parse_error', file: $path, value: 1, threshold: 0,
            line: $cause instanceof Error ? max(1, $cause->getStartLine()) : null,
            message: $error->getMessage(),
        );
    }

    /**
     * Resolve shared classes, then run project checks and collect opt-in research reports.
     *
     * @param list<Check> $checks
     *
     * @throws ConfigException
     *
     * @return array{0: list<Violation>, 1: array<string, array<string, mixed>>}
     */
    private function analyseProject(array $checks, ProjectFacts $project): array
    {
        $project->resolveClasses($this->classBodyPaths);
        $violations = [];
        $research = [];
        foreach ($checks as $check) {
            $facts = $this->projectFor($check, $project);
            if ($check instanceof ResearchCheck) {
                $research[$check->id()] = $check->researchProject($facts);
            }

            foreach ($check->checkProject($facts) as $violation) {
                $violations[] = $violation;
            }
        }

        return [$violations, $research];
    }

    /**
     * Restrict one rule's source files after resolving the complete inherited class surface.
     */
    private function projectFor(Check $check, ProjectFacts $project): ProjectFacts
    {
        $filtered = clone $project;
        $filtered->files = array_filter(
            $project->files,
            static fn (string $path): bool => ! $check->isExcludedPath($path),
            ARRAY_FILTER_USE_KEY,
        );

        return $filtered;
    }

    /**
     * Combine the explicitly requested collector groups without running unrelated analyses.
     *
     * @param list<Check> $checks
     *
     * @return list<string>
     */
    private function requiredAnalyses(array $checks): array
    {
        $groups = array_map(static fn (Check $check): array => $check->requiredAnalyses(), $checks);

        return array_values(array_unique(array_merge(...$groups)));
    }
}
