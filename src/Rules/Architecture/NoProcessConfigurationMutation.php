<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Architecture;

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
            if ($call->isFirstClassCallable() || ! $call->name instanceof Name) {
                continue;
            }

            $name = $call->name->toLowerString();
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
        $arguments = $call->getArgs();
        $locale = ($arguments[0]->name ?? null)?->toString() === 'locales'
            ? $arguments[0]->value
            : ($arguments[1]->value ?? null);

        if ($locale instanceof Expr\Array_) {
            // A later explicit key can overwrite the first candidate.
            foreach ($locale->items as $item) {
                if ($item === null || $item->unpack || $item->key !== null) {
                    return false;
                }
            }

            $locale = $locale->items[0]->value ?? null;
        }

        return ($locale instanceof Node\Scalar\String_ && $locale->value === '0')
            || ($locale instanceof Node\Scalar\Int_ && $locale->value === 0);
    }

    /**
     * Return the stable identifier used in configuration and diagnostics.
     */
    public function id(): string
    {
        return 'no_process_configuration_mutation';
    }
}
