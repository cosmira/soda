<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Naming;

use Illuminate\Support\Str;

use function similar_text;

/**
 * Проверка избыточности в именах методов (add/has/getAll и т.п.).
 *
 * @internal
 *
 * @phpstan-type Method array{
 *     methodName: string, class: string, line: int, firstParamType: ?string, returnType: ?string,
 *     hasOverrideAttribute?: bool, hasNativeNameContract?: bool, hasUnresolvedNameContract?: bool,
 *     occupiedMethods?: list<string>, ...
 * }
 * @phpstan-type Suggestion array{
 *     type: 'method', current: string, suggested: string, reason: string, similarity: float, line: int, className: string
 * }
 */
final readonly class MethodRedundancyChecker
{
    /**
     * Verbs whose suffix should name the parameter or return type.
     */
    private const METHOD_PREFIX_ADD = ['add', 'has', 'remove', 'append', 'prepend', 'push', 'attach'];

    /**
     * Read verbs whose suffix may repeat the collection return type.
     */
    private const METHOD_PREFIX_GET = ['get', 'find', 'list', 'all', 'fetch', 'load'];

    /**
     * Defines collection marker word used by this policy.
     */
    private const COLLECTION_MARKER = 'all';

    /**
     * Finding discriminator marking suggestions scoped to a single method.
     */
    private const FINDING_TYPE_METHOD = 'method';

    /**
     * Freeze the sensitivity of the repeated-naming comparison.
     *
     * @param float $similarityThreshold Minimum percentage similarity required to flag repeated naming.
     * @param int   $minWordLength       Minimum token length considered when comparing names.
     */
    public function __construct(
        private float $similarityThreshold = 80.0,
        private int $minWordLength = 4,
    ) {}

    /**
     * Find method-name words that repeat the parameter, return type, or class context.
     *
     * @param Method $methodData
     *
     * @return Suggestion|null
     */
    public function check(array $methodData): ?array
    {
        $isOverride = ($methodData['hasOverrideAttribute'] ?? false) || ($methodData['hasNativeNameContract'] ?? false) || ($methodData['hasUnresolvedNameContract'] ?? false);
        if ($isOverride) {
            return null;
        }

        $paramShortName = $this->parameterType($methodData['firstParamType']);
        $words = $this->splitCamelCase($methodData['methodName']);
        $isInterfaceType = $paramShortName !== null && str_ends_with($paramShortName, 'Interface');

        $finding = ($isInterfaceType)
            ? null
            : ($this->checkAddLike($words, $paramShortName, $methodData)
                ?? $this->checkFromClassContext($words, $methodData)
                ?? $this->checkGetAllLike($words, $methodData));

        return $finding !== null && ! $this->hasOccupiedDestination($finding, $methodData) ? $finding : null;
    }

    /**
     * A shorter name cannot identify a different method already present on the same public surface.
     *
     * @param Suggestion $finding
     * @param Method     $methodData
     */
    private function hasOccupiedDestination(array $finding, array $methodData): bool
    {
        $name = strstr($finding['suggested'], '(', true);

        return $name !== false && in_array(strtolower($name), $methodData['occupiedMethods'] ?? [], true);
    }

    /**
     * Measure redundant entity naming in an add-style method against its parameter type.
     *
     * @param list<string> $words
     */
    private function addLikeSimilarity(array $words, ?string $paramShortName): ?float
    {
        if ($paramShortName === null) {
            return null;
        }

        $nameAfterPrefix = implode('', array_slice($words, 1));
        $similarity = $this->similarity($nameAfterPrefix, $paramShortName);
        $isRedundant = $similarity >= $this->similarityThreshold && strlen($paramShortName) >= $this->minWordLength;

        if ($isRedundant) {
            return $similarity;
        }

        $typeFirst = $this->splitCamelCase($paramShortName)[0] ?? '';
        $nameFirst = $words[1] ?? '';
        $prefixSimilarity = $this->similarity($nameFirst, $typeFirst);
        $isCompletePrefix = str_starts_with($paramShortName, $nameAfterPrefix)
            && strlen($nameFirst) >= $this->minWordLength
            && strlen($typeFirst) >= $this->minWordLength
            && $prefixSimilarity >= $this->similarityThreshold;

        return $isCompletePrefix ? $prefixSimilarity : null;
    }

    /**
     * Extract the domain name used when checking redundant method prefixes.
     */
    private function entityFromClass(string $classShort): ?string
    {
        $words = $this->splitCamelCase($classShort);
        if (! in_array(end($words), self::CLASS_ENTITY_SUFFIXES, true)) {
            return null;
        }

        array_pop($words);
        $entity = implode('', array_filter(
            $words,
            static fn (string $word): bool => ! in_array($word, self::CLASS_CONTEXT_FILLERS, true),
        ));

        return $entity !== '' ? $entity : null;
    }

    /**
     * Remove the namespace prefix from a qualified class name.
     */
    private function shortClassName(string $fqcn): string
    {
        $pos = strrpos($fqcn, '\\');

        return $pos !== false ? substr($fqcn, $pos + 1) : $fqcn;
    }

    /**
     * Check whether an identifier repeats context already supplied by its declaring class.
     */
    private function doesRepeatClassContext(string $firstWord, string $entity, string $nameAfterPrefix): bool
    {
        return $firstWord !== ''
            && strlen($entity) >= $this->minWordLength
            && $nameAfterPrefix !== ''
            && $this->similarity($nameAfterPrefix, $entity) >= $this->similarityThreshold;
    }

    /**
     * Role suffixes stripped before comparing a method name with its owner.
     */
    private const CLASS_ENTITY_SUFFIXES = [
        'Collection', 'Service', 'Repository', 'Manager', 'Controller', 'Handler',
        'Provider', 'Factory', 'Gateway', 'Store',
    ];

    /**
     * Owner words that add no meaning once the role suffix is removed.
     */
    private const CLASS_CONTEXT_FILLERS = ['Item', 'Items', 'Entity', 'Entities', 'Model', 'Models'];

    /**
     * Determine whether add like applies to the supplied input.
     */
    private function isAddLike(string $word): bool
    {
        return in_array(strtolower($word), self::METHOD_PREFIX_ADD, true);
    }

    /**
     * Require a complete collection marker rather than a substring of a longer word.
     *
     * @param list<string> $words
     */
    private function isGetAllLike(array $words): bool
    {
        $lower = array_map(strtolower(...), $words);
        $first = $lower[0] ?? '';

        return in_array($first, self::METHOD_PREFIX_GET, true)
            && array_intersect($lower, [self::COLLECTION_MARKER, 'list']) !== [];
    }

    /**
     * Only a single domain type can supply the role, regardless of union member order.
     */
    private function parameterType(?string $type): ?string
    {
        if ($type === null || $type === '') {
            return null;
        }

        $members = array_diff(explode('|', $type), [
            'string', 'int', 'float', 'bool', 'false', 'true', 'null', 'array', 'iterable', 'object', 'mixed', 'callable',
        ]);

        return count($members) === 1 ? $this->shortClassName(reset($members)) : null;
    }

    /**
     * Split a camel-case identifier into nonempty word segments.
     *
     * @return list<string>
     */
    private function splitCamelCase(string $name): array
    {
        return array_values(array_filter(Str::ucsplit($name), static fn (string $p) => $p !== ''));
    }

    /**
     * Suggest removing entity words already conveyed by an add-style method parameter.
     *
     * @param list<string> $words
     * @param Method       $methodData
     *
     * @return Suggestion|null
     */
    private function checkAddLike(array $words, ?string $paramShortName, array $methodData): ?array
    {
        $firstWord = $words[0] ?? '';
        $finalSimilarity = $this->addLikeSimilarity($words, $paramShortName);
        $cannotCompare = ! $this->isAddLike($firstWord) || $paramShortName === null || $finalSimilarity === null;

        return ($cannotCompare)
            ? null
            : [
                'type'       => self::FINDING_TYPE_METHOD,
                'current'    => $methodData['methodName'].'('.$paramShortName.' $...)',
                'suggested'  => $firstWord.'('.$paramShortName.' $...)',
                'reason'     => '"'.$paramShortName.'" already conveyed by parameter type',
                'similarity' => $finalSimilarity,
                'line'       => $methodData['line'],
                'className'  => $methodData['class'],
            ];
    }

    /**
     * Suggest removing entity words already conveyed by the owning class.
     *
     * @param list<string> $words
     * @param Method       $methodData
     *
     * @return Suggestion|null
     */
    private function checkFromClassContext(array $words, array $methodData): ?array
    {
        $firstWord = $words[0] ?? '';
        $className = $methodData['class'];
        $nameAfterPrefix = implode('', array_slice($words, 1));
        $entity = $this->entityFromClass($this->shortClassName($className));

        return $entity !== null && $this->doesRepeatClassContext($firstWord, $entity, $nameAfterPrefix)
            ? [
                'type'       => self::FINDING_TYPE_METHOD,
                'current'    => $methodData['methodName'].'()',
                'suggested'  => $firstWord.'()',
                'reason'     => '"'.$entity.'" redundant (class context)',
                'similarity' => $this->similarity($nameAfterPrefix, $entity),
                'line'       => $methodData['line'],
                'className'  => $className,
            ]
            : null;
    }

    /**
     * Suggest removing collection entity words already conveyed by the return type.
     *
     * @param list<string> $words
     * @param Method       $methodData
     *
     * @return Suggestion|null
     */
    private function checkGetAllLike(array $words, array $methodData): ?array
    {
        $methodName = $methodData['methodName'];
        $firstWord = $words[0] ?? '';
        $nameAfterPrefix = implode('', array_slice($words, 1));
        $returnShortName = $methodData['returnType'];
        if (! in_array($returnShortName, ['array', 'iterable'], true) || ! $this->isGetAllLike($words) || strlen($nameAfterPrefix) < $this->minWordLength) {
            return null;
        }

        $hasAll = in_array('All', $words, true) || in_array(self::COLLECTION_MARKER, $words, true);
        $suggested = $hasAll ? self::COLLECTION_MARKER : $firstWord;

        return [
            'type'       => self::FINDING_TYPE_METHOD,
            'current'    => $methodName.'(): '.$returnShortName,
            'suggested'  => $suggested.'(): '.$returnShortName,
            'reason'     => 'The return type already identifies a collection',
            'similarity' => 100.0,
            'line'       => $methodData['line'],
            'className'  => $methodData['class'],
        ];
    }

    /**
     * Measure normalized identifier overlap for the naming policy.
     */
    private function similarity(string $a, string $b): float
    {
        similar_text($a, $b, $percent);

        return $percent;
    }
}
