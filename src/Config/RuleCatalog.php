<?php

declare(strict_types=1);

namespace Cosmira\Soda\Config;

use Cosmira\Soda\Contracts\Check;
use Cosmira\Soda\Reporting\Rule;
use Cosmira\Soda\Support\ConfigException;
use LogicException;
use ReflectionClass;
use SebastianBergmann\FileIterator\Facade;

/**
 * @phpstan-type Definition array{
 *     class: class-string<Check>, section: string, severity: 'error'|'warning',
 *     default: int|float, label: string, advice: non-empty-string,
 *     comparison: 'min'|'max'|null, standard: bool
 * }
 */
final class RuleCatalog
{
    /**
     * Discover concrete checks and read their class attributes without constructing optional rules.
     *
     * @throws ConfigException
     *
     * @return array<string, Definition>
     */
    public static function definitions(): array
    {
        static $cached;
        if ($cached !== null) {
            return $cached;
        }

        $standard = array_fill_keys(array_map(static fn (Check $check): string => $check::class, self::standard()), true);
        $definitions = [];
        foreach (self::classes() as $reflection) {
            $class = $reflection->getName();
            $attribute = $reflection->getAttributes(Rule::class)[0] ?? throw new LogicException('Missing Rule attribute on '.$class.'.');
            $metadata = $attribute->newInstance();
            $id = $reflection->newInstanceWithoutConstructor()->id();
            throw_if(array_key_exists($id, $definitions), LogicException::class, 'Duplicate rule identifier: '.$id.'.');

            $section = explode('\\', substr($class, strlen('Cosmira\\Soda\\Rules\\')))[0];
            $definitions[$id] = [
                'class'      => $class,
                'section'    => $metadata->section ?? (in_array($section, ['Complexity', 'Naming', 'Laravel'], true) ? strtolower($section) : 'structural'),
                'severity'   => $metadata->severity,
                'default'    => $metadata->default,
                'label'      => $metadata->label,
                'advice'     => $metadata->advice,
                'comparison' => $metadata->comparison,
                'standard'   => array_key_exists($class, $standard),
            ];
        }

        ksort($definitions);

        $cached = $definitions;

        return $definitions;
    }

    /**
     * Standard definitions follow the explicit configuration's execution order.
     *
     * @throws ConfigException
     *
     * @return array<string, Definition>
     */
    public static function standardDefinitions(): array
    {
        $definitions = self::definitions();
        $standard = [];
        foreach (self::standard() as $check) {
            $id = $check->id();
            $standard[$id] = $definitions[$id] ?? throw new LogicException('Missing standard rule: '.$id);
        }

        return $standard;
    }

    /**
     * Load the same explicit configuration distributed by init.
     *
     * @throws ConfigException
     *
     * @return list<Check>
     */
    public static function standard(): array
    {
        return (new ConfigLoader)->load(__DIR__.'/../../resources/standard.php')->checks();
    }

    /**
     * Select standard sections, or all checks when a section is exclusively optional.
     *
     * @throws ConfigException
     *
     * @return list<Check>
     */
    public static function checks(?string $section = null): array
    {
        $checks = self::standard();
        if ($section === null) {
            return $checks;
        }

        $sections = array_column(self::definitions(), 'section', 'class');
        $selected = array_values(array_filter($checks, static fn (Check $check): bool => ($sections[$check::class] ?? throw new LogicException('Missing rule section for '.$check::class)) === $section));
        if ($selected !== []) {
            return $selected;
        }

        $config = Soda::configure();
        foreach (self::definitions() as $entry) {
            if ($entry['section'] !== $section) {
                continue;
            }

            $config->rule($entry['class']);
        }

        $optional = $config->checks();
        throw_if($optional === [], ConfigException::class, "Unknown rule section '{$section}'.");

        return $optional;
    }

    /**
     * Resolve only concrete checks from PSR-4 paths, ignoring sibling algorithm classes.
     *
     * @return iterable<ReflectionClass<Check>>
     */
    private static function classes(): iterable
    {
        $directory = dirname(__DIR__).DIRECTORY_SEPARATOR.'Rules'.DIRECTORY_SEPARATOR;
        foreach ((new Facade)->getFilesAsArray($directory, '.php') as $path) {
            $class = 'Cosmira\\Soda\\Rules\\'.str_replace(DIRECTORY_SEPARATOR, '\\', substr($path, strlen($directory), -4));
            if (! is_subclass_of($class, Check::class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);
            if (! $reflection->isAbstract()) {
                yield $reflection;
            }
        }
    }
}
