<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\AstFacts;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Analysis\LogicalLineMap;
use Cosmira\Soda\Analysis\ParserException;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Support\ConfigException;

/**
 * Rejects input selectors that dispatch multiple distinct operations.
 */
#[Rule(
    label: 'Mode parameters:',
    advice: 'Name the actions callers choose. Keep data-driven dispatch together.',
    severity: 'error',
)]
final class NoModeParameters extends Check
{
    /**
     * The runner resolves inherited positions after collecting all signatures.
     */
    public function requiredAnalyses(): array
    {
        return ['modeSelections'];
    }

    /**
     * Direct callers without project facts can still check a single syntax tree.
     *
     * @throws ConfigException
     * @throws ParserException
     */
    public function checkFile(FileFacts $file): iterable
    {
        if (array_key_exists('modeSelections', $file->metrics)) {
            return;
        }

        $project = new ProjectFacts;
        $project->files[$file->path] = AstFacts::collect(
            $file->nodes, LogicalLineMap::fromSource($file->source), $this->requiredAnalyses(), $file->source,
        );

        $project->resolveClasses();

        yield from $this->checkProject($project);
    }

    /**
     * A caller using a parent contract cannot choose a different signature on its implementation.
     */
    public function checkProject(ProjectFacts $project): iterable
    {
        foreach ($project->files as $path => $file) {
            foreach ($file['modeSelections'] ?? [] as $row) {
                yield new Violation(
                    rule: $this->id(), file: $path, value: 1, threshold: 0,
                    line: min($row['lines']),
                    message: sprintf(
                        'Parameter $%s selects distinct operations at lines %s. %s',
                        $row['name'],
                        implode(', ', $row['lines']),
                        $row['boolean']
                            ? 'Look for calls where true or false hides the action. Keep one setter if callers pass a state to apply.'
                            : 'Check for callers that hard-code a choice. If each caller would need the same switch on input data, keep it here.',
                    ),
                );
            }
        }
    }

    /**
     * Return the stable rule identifier.
     */
    public function id(): string
    {
        return 'no_mode_parameters';
    }
}
