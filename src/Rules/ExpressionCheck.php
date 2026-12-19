<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Support\ConfigException;
use Cosmira\Soda\Support\RuleExpression;

/** @phpstan-import-type ExpressionRow from FileFacts */
abstract class ExpressionCheck extends Check
{
    /**
     * The compiled predicate belongs to this configured rule instance.
     */
    private ?RuleExpression $compiled = null;

    /**
     * Keep the rule's condition visible in its PHP implementation.
     */
    abstract protected function expression(): string;

    /**
     * Build a diagnostic with the actual measurement and configured threshold.
     *
     * @param ExpressionRow $row
     *
     * @throws ConfigException
     */
    abstract protected function violation(FileFacts $file, array $row): Violation;

    /**
     * File rows have no owner. Named functions have a method label but no declaring class.
     *
     * @internal
     *
     * @param ExpressionRow $row
     *
     * @throws ConfigException
     */
    protected function metricViolation(FileFacts $file, array $row, string $field, int $limit, ?string $message = null): Violation
    {
        $scope = $this->compiled()->scope;
        $name = $scope === 'file' ? null : ($row['name'] ?? throw new \LogicException('Missing declaration name.'));
        $value = is_int($row[$field] ?? null) ? $row[$field] : throw new \LogicException('Expected an integer measurement for '.$field.'.');
        $method = $scope === 'method' ? $name : null;
        $owner = $method === null ? $name : strstr($method, '::', true);

        return new Violation(
            rule: $this->id(), file: $file->path,
            value: $value, threshold: $limit,
            method: $method, class: $owner === false ? null : $owner,
            line: $row['line'] ?? null, message: $message,
        );
    }

    /**
     * Allow threshold rules to preserve their documented disabled boundary values.
     */
    protected function isEnabled(): bool
    {
        return true;
    }

    /**
     * Request the fact collectors required by the configured expression.
     *
     * @throws ConfigException
     *
     * @return list<string>
     */
    #[\Override]
    public function requiredAnalyses(): array
    {
        return $this->compiled()->requiredAnalyses();
    }

    /**
     * Evaluate the configured expression against collected file, class, or method rows.
     *
     * @throws ConfigException
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        $isClass = $this->compiled()->scope === 'class';
        if ($isClass) {
            return [];
        }

        return $this->matchingRows($file);
    }

    /**
     * Class checks use the complete inherited surface after project aggregation.
     *
     * @throws ConfigException
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkProject(ProjectFacts $project): iterable
    {
        $isClass = $this->compiled()->scope === 'class';
        if (! $isClass) {
            return;
        }

        foreach ($project->files as $path => $metrics) {
            yield from $this->matchingRows(new FileFacts($path, '', [], $metrics));
        }
    }

    /**
     * Select the facts evaluated by this check without changing the shared executor.
     *
     * @throws ConfigException
     *
     * @return iterable<ExpressionRow>
     */
    protected function rows(FileFacts $file): iterable
    {
        return $file->rows($this->compiled()->scope);
    }

    /**
     * Compile once and attach the rule identifier to configuration errors.
     *
     * @throws ConfigException
     */
    private function compiled(): RuleExpression
    {
        try {
            return $this->compiled ??= new RuleExpression($this->expression());
        } catch (ConfigException $configException) {
            throw new ConfigException("Rule '".$this->id()."': ".$configException->getMessage(), 0, $configException);
        }
    }

    /**
     * Select fact rows matching the compiled predicate within its configured scope.
     *
     * @throws ConfigException
     *
     * @return iterable<Violation>
     */
    private function matchingRows(FileFacts $file): iterable
    {
        $isEnabled = $this->isEnabled();
        if (! $isEnabled) {
            return;
        }

        foreach ($this->rows($file) as $row) {
            $isMatch = $this->compiled()->isMatch($row);
            if ($isMatch) {
                yield $this->violation($file, $row);
            }
        }
    }
}
