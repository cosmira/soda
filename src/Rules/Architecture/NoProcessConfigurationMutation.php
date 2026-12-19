<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

use Cosmira\Soda\Analysis\CallableIdentity;
use Cosmira\Soda\Analysis\ClassFactsExtractor;
use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\NodeFinder;

#[Rule(
    label: 'Process configuration mutation:',
    advice: 'Configure ini, cwd, locale, and timezone once at the composition boundary.',
)]
final class NoProcessConfigurationMutation extends Check
{
    /**
     * Report each matching PHP construct at its original source position.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, Expr\FuncCall::class) as $call) {
            if (! CallableIdentity::isInvocation($call) || ! $call->name instanceof Name) {
                continue;
            }

            $name = ClassFactsExtractor::resolvedName($call->name)->toLowerString();
            if (! in_array($name, ['ini_set', 'chdir', 'setlocale', 'date_default_timezone_set'], true)) {
                continue;
            }

            if ($name === 'setlocale' && $this->isLocaleQuery($call)) {
                continue;
            }

            yield new Violation(
                rule: $this->id(),
                file: $file->path,
                value: 1,
                threshold: 0,
                line: $call->getStartLine(),
                message: 'Process configuration mutation creates action-at-a-distance. Configure the runtime at the application boundary.',
            );
        }
    }

    /**
     * A literal zero asks for the current locale. An empty string selects the environment locale.
     */
    private function isLocaleQuery(Expr\FuncCall $call): bool
    {
        $arguments = array_values($call->getArgs());
        $locale = ($arguments[0]->unpack ?? false) ? null : ($arguments[1]->value ?? null);
        foreach ($arguments as $argument) {
            if ($argument->name?->toString() !== 'locales') {
                continue;
            }

            $locale = $argument->value;
            break;
        }

        if ($locale instanceof Expr\Array_) {
            $locale = $this->firstLocale($locale);
        }

        return ($locale instanceof Node\Scalar\String_ && $locale->value === '0')
            || ($locale instanceof Node\Scalar\Int_ && $locale->value === 0);
    }

    /**
     * An explicit key can change the first candidate only when there are multiple items.
     */
    private function firstLocale(Expr\Array_ $locales): ?Expr
    {
        foreach ($locales->items as $item) {
            if ($item->key !== null && count($locales->items) > 1) {
                return null;
            }
        }

        $first = array_values($locales->items)[0] ?? null;

        return $first?->unpack ? null : $first?->value;
    }

    /**
     * Return the stable identifier used in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_process_configuration_mutation';
    }
}
