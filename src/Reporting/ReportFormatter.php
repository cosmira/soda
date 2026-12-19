<?php

declare(strict_types=1);

namespace Cosmira\Soda\Reporting;

use function basename;

use Illuminate\Console\OutputStyle;
use Illuminate\Support\Collection;

use function sprintf;
use function str_repeat;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

use Symfony\Component\Console\Formatter\OutputFormatter;

final readonly class ReportFormatter
{
    /**
     * Character width of the horizontal rules framing report sections.
     */
    private const SEPARATOR_WIDTH = 60;

    /**
     * Defines the closing console markup tag used by this formatter.
     */
    private const TAG_CLOSE = '</>';

    /**
     * Bind the metadata used to resolve rule labels, advice and severity.
     *
     * @param RuleMetadata $ruleMetadata Supplies labels and policy metadata for reported rule identifiers.
     */
    public function __construct(
        private RuleMetadata $ruleMetadata,
    ) {}

    /**
     * Write using the current analysis state.
     */
    public function write(OutputStyle $output, QualityResult $result, string $projectRoot): void
    {
        $output->writeln([
            '<fg=bright-blue;options=bold>Soda Quality</>',
            '<fg=gray>'.str_repeat('-', self::SEPARATOR_WIDTH).self::TAG_CLOSE,
        ]);
        $output->newLine();

        $count = $result->violations->count();
        $summary = $count === 1 ? '1 issue' : $count.' issues';
        if ($count > 0) {
            $output->writeln(sprintf(
                '<fg=default>%s</>',
                OutputFormatter::escape($summary),
            ));
            $output->newLine();

            $this->writeViolationsGrouped($output, $result->violations, $projectRoot);
            $output->writeln('<fg=gray>'.str_repeat('-', self::SEPARATOR_WIDTH).self::TAG_CLOSE);
            $output->newLine();
        }

        if ($result->isPassing()) {
            $output->writeln('<fg=green;options=bold>[OK]</> No issues');

            return;
        }

        $output->writeln(sprintf(
            '<fg=red;options=bold>[FAIL]</> %s',
            $summary,
        ));
    }

    /**
     * Render diagnostics grouped by file with source locations and remediation advice.
     *
     * @param Collection<int, Violation> $violations
     */
    private function writeViolationsGrouped(OutputStyle $output, Collection $violations, string $projectRoot): void
    {
        $byFile = [];
        foreach ($violations as $violation) {
            $byFile[$violation->file][] = $violation;
        }

        ksort($byFile);
        foreach ($byFile as $list) {
            $rel = $this->shortenPath($list[0]->file, $projectRoot);
            $output->writeln('<fg=cyan;options=bold>'.OutputFormatter::escape($rel).self::TAG_CLOSE);

            foreach ($list as $v) {
                $this->writeViolationDetail($output, $v);
            }

            $output->newLine();
        }
    }

    /**
     * Format the measured value and the limit it violates.
     */
    private function formatThresholdDetail(Violation $v): string
    {
        $label = OutputFormatter::escape($this->ruleMetadata->label($v->rule));
        $comparison = $this->ruleMetadata->comparison($v->rule);

        return sprintf('<fg=default>%s</> %d (%s %d)', $label, $v->value, OutputFormatter::escape($comparison), $v->threshold);
    }

    /**
     * Make an absolute diagnostic path relative to the displayed project root.
     */
    private function shortenPath(string $path, string $root): string
    {
        $prefix = rtrim(str_replace('\\', '/', $root), '/').'/';
        $normalizedPath = str_replace('\\', '/', $path);
        if ($root !== '' && str_starts_with($normalizedPath.'/', $prefix)) {
            $relative = substr($normalizedPath, strlen($prefix));

            return $relative === '' ? basename($normalizedPath) : $relative;
        }

        return $normalizedPath;
    }

    /**
     * Write violation detail using the current analysis state.
     */
    private function writeViolationDetail(OutputStyle $output, Violation $v): void
    {
        $isError = $this->ruleMetadata->severity($v->rule) === RuleMetadata::SEVERITY_ERROR;
        $mark = $isError ? '<fg=red;options=bold>×</>' : '<fg=yellow;options=bold>!</>';
        $hasLine = $v->line !== null;

        $lineCol = $hasLine ? (string) $v->line : '—';
        $scope = $v->method ?? $v->class;
        $locLine = '<options=bold>Line '.$lineCol.self::TAG_CLOSE;
        if ($scope !== null) {
            $locLine .= ' <fg=gray>('.OutputFormatter::escape($scope).')</>';
        }

        $detail = $v->message !== null
            ? OutputFormatter::escape($v->message)
            : $this->formatThresholdDetail($v);
        $output->writeln(sprintf('  %s %s', $mark, $locLine));
        $output->writeln('    '.$detail);

        $advice = $this->ruleMetadata->advice($v->rule);
        if ($advice !== null) {
            $output->writeln('    <fg=gray>↳ '.OutputFormatter::escape($advice).self::TAG_CLOSE);
        }
    }
}
