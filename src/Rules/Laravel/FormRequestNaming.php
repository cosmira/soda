<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Laravel;

use Cosmira\Soda\Analysis\FileFacts;
use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Reporting\Violation;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\Class_;
use PhpParser\NodeFinder;

#[Rule(
    label: 'Form request name:',
    advice: 'Use a PascalCase name with a Request suffix for a Laravel form request.',
)]
final class FormRequestNaming extends Check
{
    /**
     * The resolved direct parent of Laravel form request classes.
     */
    private const FORM_REQUEST = 'Illuminate\\Foundation\\Http\\FormRequest';

    /**
     * Identify the form request naming policy in reports.
     */
    #[\Override]
    public function id(): string
    {
        return 'form_request_naming';
    }

    /**
     * Use the resolved parent to distinguish Laravel requests from other classes.
     *
     * @return iterable<Violation>
     */
    #[\Override]
    public function checkFile(FileFacts $file): iterable
    {
        foreach ((new NodeFinder)->findInstanceOf($file->nodes, Class_::class) as $class) {
            if (! $class->name instanceof Identifier || strcasecmp($class->extends?->toString() ?? '', self::FORM_REQUEST) !== 0) {
                continue;
            }

            $name = $class->name->toString();
            if (preg_match('/\A[A-Z][A-Za-z0-9]*Request\z/', $name) === 1) {
                continue;
            }

            yield new Violation(
                rule: $this->id(),
                file: $file->path,
                value: 1,
                threshold: 0,
                class: isset($class->namespacedName) ? $class->namespacedName->toString() : $name,
                line: $class->name->getStartLine(),
                message: sprintf('Rename %s to a PascalCase name ending in Request.', $name),
            );
        }
    }
}
