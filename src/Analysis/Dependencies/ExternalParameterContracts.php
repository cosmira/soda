<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis\Dependencies;

use Cosmira\Soda\Analysis\AstFacts;
use Cosmira\Soda\Analysis\InheritedParameterContracts;
use Cosmira\Soda\Analysis\LogicalLineMap;
use Cosmira\Soda\Analysis\ParserException;
use Cosmira\Soda\Support\ConfigException;
use PhpParser\Error;
use PhpParser\ParserFactory;

/**
 * Reads only missing ancestor declarations; dependency code is never executed or linted.
 *
 * @phpstan-import-type ParameterType from InheritedParameterContracts
 * @phpstan-import-type ParameterTypes from InheritedParameterContracts
 */
final readonly class ExternalParameterContracts
{
    /**
     * Resolve reachable ancestors from installed dependency source metadata.
     *
     * @template T of array{parentNames: list<string>, traitNames?: list<string>, ...}
     *
     * @param array<string, T> $types
     * @param list<string>     $files
     *
     * @throws ConfigException
     *
     * @return array<string, T|ParameterType>
     */
    public static function resolve(array $types, array $files): array
    {
        $sources = ComposerTypeSources::discover($files);
        $pending = array_values($types);
        $visited = [];
        $loaded = [];
        $external = [];
        $ambiguous = [];
        while ($pending !== []) {
            $type = array_pop($pending);
            foreach ([...$type['parentNames'], ...($type['traitNames'] ?? [])] as $parent) {
                if (array_key_exists(strtolower($parent), $types) || array_key_exists($parent, $visited)) {
                    continue;
                }

                $visited[$parent] = true;
                foreach (self::declarationsFor($parent, $sources, $loaded) as $path => $declarations) {
                    $loaded[$path] = true;
                    $ambiguous += array_intersect_key($declarations, $external);
                    $external += $declarations;
                    array_push($pending, ...array_values($declarations));
                }
            }
        }

        $unique = array_diff_key($external, $ambiguous);

        return $types + array_filter($unique, static fn (array $type): bool => ! ($type['ambiguous'] ?? false));
    }

    /**
     * A file can declare several ancestors. Count it once, even through different spellings.
     *
     * @param array<string, true> $loaded
     *
     * @throws ConfigException
     *
     * @return array<string, ParameterTypes>
     */
    private static function declarationsFor(string $class, ComposerTypeSources $sources, array $loaded): array
    {
        $matches = [];
        $key = strtolower($class);
        foreach ($sources->locate($class) as $path) {
            if (array_key_exists($path, $loaded)) {
                continue;
            }

            $declarations = self::read($path);
            if (array_key_exists($key, $declarations)) {
                $matches[$path] = $declarations;
            }
        }

        return $matches;
    }

    /**
     * Parse signature facts with resolved names and lexical scopes, never require the source.
     *
     * @throws ConfigException
     *
     * @return ParameterTypes
     */
    private static function read(string $path): array
    {
        $contents = is_readable($path) ? file_get_contents($path) : false;
        $source = $contents === false ? throw new ConfigException('Cannot read '.$path) : $contents;

        try {
            $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse($source) ?? throw new ConfigException('Cannot parse '.$path);
            $facts = AstFacts::collect(array_values($nodes), LogicalLineMap::fromSource($source), ['parameterContracts'], $source);

            return $facts['parameterContracts'] ?? throw new ConfigException('Missing parameter contracts for '.$path);
        } catch (Error|ParserException $error) {
            throw new ConfigException('Cannot parse '.$path.': '.$error->getMessage(), 0, $error);
        }
    }
}
