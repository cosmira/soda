<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Design;

use Cosmira\Soda\Analysis\Design\DesignEvidence;
use Cosmira\Soda\Analysis\ProjectFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;

/**
 * Find copied decision logic even when methods and local variables were renamed.
 */
#[Rule(
    label: 'Duplicate methods:',
    advice: 'Check whether these implementations should change together before sharing their logic.',
)]
final class DuplicateMethods extends Check
{
    /**
     * Identify the optional project check in reports.
     */
    public function id(): string
    {
        return 'duplicate_methods';
    }

    /**
     * Request fingerprints only when this check runs.
     */
    public function requiredAnalyses(): array
    {
        return ['methodFingerprints'];
    }

    /**
     * Point to the first copy and include every declaration in the evidence.
     */
    public function checkProject(ProjectFacts $project): iterable
    {
        $groups = [];
        foreach ($project->files as $file => $metrics) {
            foreach ($metrics['methodFingerprints'] ?? [] as $row) {
                $name = $row['class'].'::'.$row['method'];
                $key = $row['key'];
                $copies = $groups[$key] ?? [];
                $copies[] = [...$row, 'file' => $file, 'name' => $name];
                $groups[$key] = $copies;
            }
        }

        foreach ($groups as $copies) {
            if (count($copies) < 2) {
                continue;
            }

            $copy = $copies[1];
            yield new Violation(
                rule: $this->id(), file: $copy['file'], value: count($copies) - 1, threshold: 0,
                method: $copy['method'], class: $copy['class'], line: $copy['line'],
                message: 'Matching method implementations: '.DesignEvidence::locations($copies),
            );
        }
    }
}
