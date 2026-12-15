<?php

declare(strict_types=1);

namespace Cosmira\Soda\Rules\Naming;

use Cosmira\Soda\Analysis\FileFacts;
use Illuminate\Support\Str;

/**
 * Анализ избыточного именования: имя повторяет информацию из типов.
 *
 * Алгоритм сравнения слов:
 * - Разбивка camelCase через Str::ucsplit (Laravel)
 * - Порог схожести: similar_text ≥ 80%
 * - Минимальная длина слова: 4 (игнор коротких: add, get, has)
 *
 * @phpstan-import-type NamingFacts from FileFacts
 */
final readonly class RedundantNamingAnalyzer
{
    /**
     * Percentage of shared words above which a name repeats its context.
     */
    private const SIMILARITY_THRESHOLD = 80.0;

    /**
     * Shortest token considered meaningful during word comparison.
     */
    private const MIN_WORD_LENGTH = 4;

    /**
     * Declared suffixes owned by the language or test tooling, never by taste.
     */
    private const CLASS_SUFFIX_IGNORE = [
        'Exception', 'Interface', 'Trait', 'Abstract', 'Test',
    ];

    /**
     * Role words stripped before a class name is compared with its members.
     */
    private const GENERIC_SUFFIXES = ['Collection', 'Repository', 'Service', 'Manager', 'Factory', 'Handler', 'Provider'];

    /**
     * Middle words repeating the entity already named by the class.
     */
    private const REDUNDANT_MIDDLE = ['Item', 'Items', 'Entity', 'Entities', 'Model', 'Models'];

    /**
     * Freeze the sensitivity of the repeated-naming comparison.
     *
     * @param float $similarityThreshold Minimum percentage similarity required to flag repeated naming.
     * @param int   $minWordLength       Minimum token length considered when comparing names.
     */
    public function __construct(
        private float $similarityThreshold = self::SIMILARITY_THRESHOLD,
        private int $minWordLength = self::MIN_WORD_LENGTH,
    ) {}

    /**
     * Collect redundant naming suggestions across class and method facts.
     *
     * @param NamingFacts|array{
     *     existingTypes?: list<string>,
     *     classes: list<array{class: string, line: int}>,
     *     methods: list<array{name: string, methodName: string, class: string|null, firstParamType: string|null, returnType: string|null, line: int, isPublic: bool}>
     * } $data
     *
     * @return list<array{type: 'class'|'method', current: string, suggested: string, reason: string, similarity: float, line: int, className: string}>
     */
    public function analyze(array $data): array
    {
        $violations = [];
        $methodChecker = new MethodRedundancyChecker($this->similarityThreshold, $this->minWordLength);

        foreach ($data['classes'] as $classData) {
            $v = $this->checkClass($classData, $data['existingTypes'] ?? []);
            if ($v !== null) {
                $violations[] = $v;
            }
        }

        foreach ($data['methods'] as $methodData) {
            if (! $methodData['isPublic'] || $methodData['class'] === null) {
                continue;
            }

            $finding = $methodChecker->check($methodData);
            if ($finding !== null) {
                $violations[] = $finding;
            }
        }

        return $violations;
    }

    /**
     * Find namespace or type context repeated in a class name.
     *
     * @param array{class: string, line: int} $classData
     * @param list<string>                    $existingTypes
     *
     * @return array{type: 'class', className: string, current: string, suggested: string, reason: string, similarity: float, line: int}|null
     */
    private function checkClass(array $classData, array $existingTypes): ?array
    {
        $shortName = $this->shortClassName($classData['class']);
        if ($this->shouldIgnoreClass($shortName)) {
            return null;
        }

        $words = $this->splitCamelCase($shortName);
        if (count($words) < 3) {
            return null;
        }

        $lastWord = array_pop($words);
        $middle = array_pop($words);
        $prefix = implode('', $words);
        $suggested = $prefix.$lastWord;

        $position = strrpos($classData['class'], '\\');
        $qualified = $position === false ? $suggested : substr($classData['class'], 0, $position + 1).$suggested;
        $occupied = in_array(strtolower($qualified), $existingTypes, true);

        $ok = ! $occupied && strlen($lastWord) >= $this->minWordLength
            && in_array($lastWord, self::GENERIC_SUFFIXES, true)
            && in_array($middle, self::REDUNDANT_MIDDLE, true)
            && $prefix !== ''
            && $suggested !== $shortName;

        return $ok ? [
            'type'       => 'class',
            'className'  => $classData['class'],
            'current'    => $shortName,
            'suggested'  => $suggested,
            'reason'     => sprintf('"%s" redundant before "%s"', $middle, $lastWord),
            'similarity' => 100.0,
            'line'       => $classData['line'],
        ] : null;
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
     * Decide whether to ignore class under the current policy.
     */
    private function shouldIgnoreClass(string $shortName): bool
    {
        foreach (self::CLASS_SUFFIX_IGNORE as $suffix) {
            if (str_ends_with($shortName, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Split a camel-case identifier into nonempty words for similarity checks.
     *
     * @return list<string>
     */
    private function splitCamelCase(string $name): array
    {
        return array_values(array_filter(Str::ucsplit($name), static fn (string $p) => $p !== ''));
    }
}
