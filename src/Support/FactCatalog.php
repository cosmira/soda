<?php

declare(strict_types=1);

namespace Cosmira\Soda\Support;

/**
 * @phpstan-type Fact array{type: 'number'|'string'|'dependencies', unit: string, description: string, source: string, analysis: ?string}
 */
final class FactCatalog
{
    /**
     * Describe every supported expression field from the same schema used by the compiler.
     *
     * @return array{file: array<string, Fact>, class: array<string, Fact>, method: array<string, Fact>}
     */
    public static function all(): array
    {
        static $facts = null;

        return $facts ??= require __DIR__.'/../../resources/facts.php';
    }
}
