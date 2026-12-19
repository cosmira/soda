<?php

declare(strict_types=1);

namespace Cosmira\Soda\Analysis;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitor\NameResolver;
use PhpToken;

/**
 * Collects interface contracts and consumer edges without retaining ASTs.
 *
 * @phpstan-type InterfaceDeclaration array{
 *   name: string, line: int, isInterface: true, hasProperties: bool,
 *   parentNames: list<string>, methods: list<string>, parents: list<string>
 * }
 * @phpstan-type InterfaceUsage array{
 *   declarations: array<string, InterfaceDeclaration>, typeTests: array<string, true>,
 *   references: array<string, true>, dependencies: array<string, array<string, true>>
 * }
 */
final class InterfaceFacts
{
    /**
     * Namespace and import statements change name resolution without consuming a type.
     */
    private const NAME_CONTEXT = ['Stmt_Use', 'Stmt_GroupUse', 'Stmt_Namespace'];

    /**
     * Both classes and callables may introduce bounded type variables.
     */
    private const TEMPLATES = ['template', 'template-covariant', 'template-contravariant'];

    /**
     * PHP accepts bytes above 0x7F in identifiers regardless of the source encoding.
     */
    private const IDENTIFIER = '[A-Za-z_\x80-\xff][\w\x80-\xff]*';

    /**
     * A complete type prefix ends before a description, never inside an unfinished type.
     */
    private const TYPE_GRAMMAR = <<<'REGEX'
    ~
        (?(DEFINE)
            (?<identifier> [a-z_\x80-\xff][\w\x80-\xff]* )
            (?<name> \\? [a-z_\x80-\xff][\w\x80-\xff-]* (?: \\ (?&identifier) )* )
            (?<literal> \'(?:[^\'\\]++|\\.)*+\' | "(?:[^"\\]++|\\.)*+" | -?[0-9]+ )
            (?<type> \?? (?&atom) (?: \s* [|&] \s* \?? (?&atom) )* )
            (?<generic> < \s* (?&type) (?: \s*,\s* (?&type) )* \s* > )
            (?<arguments> (?&type) (?: \s* & )? (?: \s* \.\.\. )? (?: \s* \$(?&identifier) )? (?: \s* = )? )
            (?<entry> (?: (?: (?&name) | (?&literal) ) \?? \s* : \s* )? (?&type) )
            (?<shapeFields> \{ \s* (?: (?&entry) (?: \s*,\s* (?&entry) )* \s* (?: , \s* | (?= \} ) ) )? )
            (?<object>
                (?! (?:int|integer|string|bool|boolean|float|double|number|numeric|scalar|resource|mixed|array|iterable|list|null|true|false|void|never)(?![\w\x80-\xff]) )
                \\? (?&identifier) (?: \\ (?&identifier) )*
                (?&generic)?
                (?: \s* [|&] \s* (?&object) )?
            )
            (?<atom>
                (?: (?:class-string|interface-string|trait-string|enum-string) < \s* (?&object) \s* >
                    | (?:non-empty-)? (?:
                        array (?&shapeFields) (?: \.\.\. \s* (?: < \s* (?&type) (?: \s*,\s* (?&type) )? \s* > )? \s*,? )?
                        | list (?&shapeFields) (?: \.\.\. \s* (?: < \s* (?&type) \s* > )? \s*,? )?
                    ) \s* \}
                    | int < \s* (?:min|-?[0-9]+) \s*,\s* (?:max|-?[0-9]+) \s* >
                    | \\? (?&identifier) (?: \\ (?&identifier) )* :: (?&identifier)
                    | (?! (?:non-empty-)? (?:array|list) \{ ) (?! (?:class-string|interface-string|trait-string|enum-string|int)\s* < ) (?&name)
                    (?&generic)?
                    (?: (?&shapeFields) \} )?
                    (?: \( \s* (?: (?&arguments) (?: \s*,\s* (?&arguments) )* )? \s* \)
                        (?: \s* : \s* (?&type) )? )?
                    | (?&literal) | \( \s* (?&type) \s* \)
                ) (?: \[\] )*
            )
            (?<end> (?= \s | $ ) (?! \s* (?: [|<\[({] | & (?! \s* (?:\.\.\.\s*)? \$ ) ) ) )
        )
    REGEX;

    /**
     * Separate outside consumers from references that become useful with their interface owner.
     *
     * @param list<Node> $nodes
     *
     * @throws ParserException
     *
     * @return InterfaceUsage
     */
    public static function collect(array $nodes): array
    {
        $interfaces = self::declaredInterfaces($nodes);
        [$references, $dependencies, $typeTests] = self::referencedNames($nodes);
        [$references, $dependencies] = self::documentedReferences($nodes, $references, $dependencies);

        return ['typeTests' => $typeTests, 'declarations' => $interfaces, 'references' => $references, 'dependencies' => $dependencies];
    }

    /**
     * Only classes may be anonymous.
     *
     * @throws ParserException
     */
    private static function interfaceName(Stmt\Interface_ $interface): string
    {
        $name = $interface->namespacedName ?? $interface->name ?? throw new ParserException('Missing interface name at line '.$interface->getStartLine());

        return $name->toString();
    }

    /**
     * Index every declared interface with its method signatures and inherited contracts.
     *
     * @param list<Node> $nodes
     *
     * @throws ParserException
     *
     * @return array<string, InterfaceDeclaration>
     */
    private static function declaredInterfaces(array $nodes): array
    {
        $interfaces = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, Stmt\Interface_::class) as $index => $interface) {
            $name = self::interfaceName($interface);
            $parents = ClassFactsExtractor::extendedInterfaceNames($interface);
            $methods = [];
            foreach ($interface->getMethods() as $method) {
                $methods[] = strtolower($method->name->toString());
            }

            $key = strtolower($name);
            if (array_key_exists($key, $interfaces)) {
                $key .= '@'.$index;
            }

            $interfaces[$key] = [
                'name'          => $name,
                'isInterface'   => true,
                'hasProperties' => $interface->getProperties() !== [],
                'parentNames'   => $parents,
                'line'          => $interface->getStartLine(),
                'methods'       => $methods,
                'parents'       => array_map(strtolower(...), $parents),
            ];
        }

        return $interfaces;
    }

    /**
     * Separate free type references from dependencies owned by an interface declaration.
     *
     * @param list<Node> $nodes
     *
     * @throws ParserException
     *
     * @return array{0: array<string, true>, 1: array<string, array<string, true>>, 2: array<string, true>}
     */
    private static function referencedNames(array $nodes): array
    {
        $references = [];
        $typeTests = [];
        $dependencies = [];
        foreach ((new NodeFinder)->findInstanceOf($nodes, Node\Name::class) as $reference) {
            $parent = self::parentOf($reference);
            if (! self::isTypeReference($reference, $parent)) {
                continue;
            }

            $target = ClassFactsExtractor::resolvedName($reference)->toLowerString();
            if (self::isTypeTest($parent)) {
                $typeTests[$target] = true;
            }

            $owner = self::interfaceOwner($reference);
            if ($owner === null) {
                $references[$target] = true;

                continue;
            }

            $dependencies[$owner] ??= [];
            $dependencies[$owner] += [$target => true];
        }

        return [$references, $dependencies, $typeTests];
    }

    /**
     * A class-name literal counts only when it selects the right operand of instanceof.
     *
     * @throws ParserException
     */
    private static function isTypeTest(?Node $parent): bool
    {
        if ($parent?->getType() !== 'Expr_ClassConstFetch') {
            return $parent?->getType() === 'Expr_Instanceof';
        }

        /** @var Node\Expr\ClassConstFetch $parent */
        $member = $parent->name;
        $test = self::parentOf($parent);
        if ($member->getType() !== 'Identifier' || $test?->getType() !== 'Expr_Instanceof') {
            return false;
        }

        /**
         * @var Node\Identifier       $member
         * @var Node\Expr\Instanceof_ $test
         */
        return $test->class === $parent && $member->toLowerString() === 'class';
    }

    /**
     * Merge documented PHPDoc type references into free references and interface dependencies.
     *
     * @param list<Node>                         $nodes
     * @param array<string, true>                $references
     * @param array<string, array<string, true>> $dependencies
     *
     * @throws ParserException
     *
     * @return array{0: array<string, true>, 1: array<string, array<string, true>>}
     */
    private static function documentedReferences(array $nodes, array $references, array $dependencies): array
    {
        $free = $references;
        $resolver = new NameResolver;
        $resolver->beforeTraverse($nodes);

        $declarations = (new NodeFinder)->find($nodes, static fn (Node $node): bool => in_array($node->getType(), self::NAME_CONTEXT, true) || is_object($node->getDocComment()));
        foreach ($declarations as $node) {
            if (in_array($node->getType(), self::NAME_CONTEXT, true)) {
                $resolver->enterNode($node);

                continue;
            }

            $documented = self::documentedTypes($node, $resolver);
            $owner = self::interfaceOwner($node);
            if ($owner === null) {
                $free += $documented;

                continue;
            }

            $dependencies[$owner] ??= [];
            $dependencies[$owner] += $documented;
        }

        return [$free, $dependencies];
    }

    /**
     * Only a missing or null parent ends the lexical scope chain.
     *
     * @throws ParserException
     */
    private static function parentOf(Node $node): ?Node
    {
        $attributes = $node->getAttributes();
        if (($attributes['parent'] ?? null) !== null && ! $attributes['parent'] instanceof Node) {
            throw new ParserException('Invalid parent for '.$node->getType().' at line '.$node->getStartLine());
        }

        return $attributes['parent'] ?? null;
    }

    /**
     * Imports, declarations of implementation, and function or constant names do not consume a type.
     */
    private static function isTypeReference(Node\Name $reference, ?Node $parent): bool
    {
        if (($parent instanceof Stmt\Class_ || $parent instanceof Stmt\Enum_) && in_array($reference, $parent->implements, true)) {
            return false;
        }

        return ! in_array($parent?->getType(), [
            'Expr_FuncCall', 'Expr_ConstFetch', 'UseItem', ...self::NAME_CONTEXT,
        ], true);
    }

    /**
     * Interface signatures and inheritance only consume contracts when the owning interface is used.
     *
     * @throws ParserException
     */
    private static function interfaceOwner(Node $node): ?string
    {
        $parent = $node;
        while ($parent instanceof Node) {
            if ($parent instanceof Stmt\Interface_) {
                return strtolower(self::interfaceName($parent));
            }

            $parent = self::parentOf($parent);
        }

        return null;
    }

    /**
     * Preserve explicit class types in signatures, properties and delegation annotations.
     *
     * @throws ParserException
     *
     * @return array<string, true>
     */
    private static function documentedTypes(Node $node, NameResolver $resolver): array
    {
        $comment = $node->getDocComment();
        if (! is_object($comment)) {
            return [];
        }

        $references = [];
        $bindings = self::typeBindings($node);
        foreach (self::annotations($comment->getText()) as $tag => $payload) {
            $type = self::typeExpression($tag, $payload, $node, $resolver);
            $type = preg_replace('/(?<![\w\x80-\xff])int<\s*(?:min|-?[0-9]+)\s*,\s*(?:max|-?[0-9]+)\s*>/i', '', $type) ?? self::failDocblock();
            $type = preg_replace('/\'(?:[^\'\\\\]++|\\\\.)*+\'|"(?:[^"\\\\]++|\\\\.)*+"/s', '', $type) ?? self::failDocblock();
            if (preg_match_all('/(?<!::)(?<![\w\x80-\xff$\\\\-])\\\\?[A-Za-z_\x80-\xff][\w\x80-\xff-]*(?:\\\\'.self::IDENTIFIER.')*(?![\w\x80-\xff\\\\-]|\??\s*:(?!:))/', $type, $classes, PREG_SET_ORDER) === false) {
                self::failDocblock();
            }

            foreach (array_column($classes, 0) as $class) {
                $resolved = self::documentedName($class, $resolver, $bindings);
                if ($resolved !== null) {
                    $references[$resolved] = true;
                }
            }
        }

        return $references;
    }

    /**
     * Keep repeated tags and multiline payloads in source order, excluding the description.
     *
     * @throws ParserException
     *
     * @return iterable<string, string>
     */
    private static function annotations(string $comment): iterable
    {
        $annotations = preg_split('/^[ \t]*@(?=[a-z][a-z0-9_-]*(?:\s|$))/mi', self::annotationText($comment));
        if ($annotations === false) {
            self::failDocblock();
        }

        array_shift($annotations);
        foreach ($annotations as $annotation) {
            $length = strcspn($annotation, " \t\r\n");
            $tag = substr($annotation, 0, $length);
            yield $tag => substr($annotation, $length);
        }
    }

    /**
     * Report the PCRE error before another pattern can overwrite it.
     *
     * @throws ParserException
     */
    private static function failDocblock(): never
    {
        throw new ParserException('Cannot parse PHPDoc: '.preg_last_error_msg());
    }

    /**
     * Zero matches are valid. A failed search would silently drop type references.
     *
     * @throws ParserException
     */
    private static function prefix(string $pattern, string $text): string
    {
        if (preg_match($pattern, $text, $match) === false) {
            self::failDocblock();
        }

        return $match[0] ?? '';
    }

    /**
     * Docblock line decoration separates comment syntax from multiline annotation payloads.
     *
     * @throws ParserException
     */
    private static function annotationText(string $comment): string
    {
        return preg_replace([
            '~^/\*\*|\*/$~',
            '/^[ \t]*\*[ \t]?/m',
            '/^[ \t]*@(?:phpstan|psalm)-(?=param|return|var|method|property|template|mixin|extends|implements|use)/m',
        ], ['', '', '@'], trim(str_replace(["\r\n", "\r"], "\n", $comment))) ?? self::failDocblock();
    }

    /**
     * Read the declared type or generic bound, excluding descriptions and default values.
     *
     * @throws ParserException
     */
    private static function typeExpression(string $tag, string $text, Node $node, NameResolver $resolver): string
    {
        if (in_array($tag, ['extends', 'implements', 'use'], true)) {
            return self::genericArguments($node, $tag, $text, $resolver);
        }

        if ($node instanceof Node\FunctionLike && ! in_array($tag, self::TEMPLATES, true)) {
            return self::callableType($node, $tag, trim($text));
        }

        if (! self::isDeclarationTag($node, $tag)) {
            return '';
        }

        if ($tag === 'method') {
            return self::methodTypes(trim($text));
        }

        $type = str_starts_with($tag, 'template')
            ? self::prefix('/^'.self::IDENTIFIER.'\s+(?:of|as)\s+\K.+$/s', trim($text))
            : $text;

        return self::typePrefix($type);
    }

    /**
     * Assertions and output parameters require a target after the type.
     *
     * @throws ParserException
     */
    private static function callableType(Node\FunctionLike $node, string $tag, string $text): string
    {
        if (in_array($tag, ['param', 'return', 'throws', 'phpstan-throws'], true)) {
            return self::typePrefix($text);
        }

        if (in_array($tag, ['phpstan-this-out', 'phpstan-self-out', 'psalm-this-out', 'psalm-self-out'], true)) {
            return $node instanceof Stmt\ClassMethod && ! $node->isStatic() ? self::typePrefix($text) : '';
        }

        $modifier = match ($tag) {
            'phpstan-assert', 'phpstan-assert-if-true', 'phpstan-assert-if-false',
            'psalm-assert', 'psalm-assert-if-true', 'psalm-assert-if-false' => '!? =? \s* \K',
            'param-out', 'param-closure-this'                               => '',
            default                                                         => null,
        };

        return $modifier === null ? '' : self::prefix(self::TYPE_GRAMMAR.' ^ '.$modifier.' (?&type) (?= \s+ \$ (?&identifier) ) ~ix', $text);
    }

    /**
     * A malformed delimiter or trailing operator cannot leave a shorter valid prefix.
     *
     * @throws ParserException
     */
    private static function typePrefix(string $text): string
    {
        return self::prefix(self::TYPE_GRAMMAR.' ^ (?&type) (?&end) ~ix', trim($text));
    }

    /**
     * Method descriptions follow the closing parameter list, outside the declared signature.
     *
     * @throws ParserException
     */
    private static function methodTypes(string $text): string
    {
        $declaration = preg_replace('/^static\s+/', '', $text) ?? self::failDocblock();
        $method = '/^'.self::IDENTIFIER.'\s*\(/';
        $implicit = self::prefix($method, $declaration);
        if ($implicit === '' || in_array(strtolower(trim(substr($implicit, 0, -1))), ['callable', 'closure'], true)) {
            $returnType = self::typePrefix($declaration);
            $afterType = ltrim(substr($declaration, strlen($returnType)));
            $signature = self::prefix($method, $afterType);
            if ($signature !== '') {
                return self::methodParameterTypes(substr($afterType, strlen($signature)), $returnType);
            }
        }

        return $implicit === '' ? '' : self::methodParameterTypes(substr($declaration, strlen($implicit)), '');
    }

    /**
     * Parameter names end their type region; defaults can contain nested calls and quoted delimiters.
     *
     * @throws ParserException
     */
    private static function methodParameterTypes(string $text, string $returnType): string
    {
        $types = $returnType;
        [$parameter, $readingType] = ['', true];
        $depth = 0;
        $nesting = [ord('(') => 1, ord('[') => 1, ord('{') => 1, ord(')') => -1, ord(']') => -1, ord('}') => -1, T_CURLY_OPEN => 1, T_DOLLAR_OPEN_CURLY_BRACES => 1];
        foreach (array_slice(PhpToken::tokenize('<?php '.$text), 1) as $token) {
            $boundary = $depth === 0 ? $token->id : null;
            if ($boundary === ord(')')) {
                return $types.' '.self::typePrefix($parameter);
            }

            if ($boundary === ord(',')) {
                $types .= ' '.self::typePrefix($parameter);
                [$parameter, $readingType] = ['', true];

                continue;
            }

            if ($depth === 0 && $token->id === T_VARIABLE) {
                $parameter = preg_replace('/(?:&\s*)?(?:\.\.\.\s*)?$/', '', $parameter) ?? self::failDocblock();
                $readingType = false;
            }

            if ($readingType && $boundary === ord('=')) {
                return '';
            }

            $parameter .= $readingType ? $token->text : '';
            $depth += ($nesting[$token->id] ?? 0) + (int) $readingType * ([ord('<') => 1, ord('>') => -1, T_SR => -2][$token->id] ?? 0);
        }

        return '';
    }

    /**
     * Lexical PHPDoc bindings take precedence over class imports with the same spelling.
     *
     * @throws ParserException
     *
     * @return array<string, true>
     */
    private static function typeBindings(Node $node): array
    {
        $names = [];
        $owner = $node;
        do {
            if ($owner instanceof Stmt\ClassLike || $owner instanceof Node\FunctionLike) {
                $names += self::declaredBindings($owner);
            }

            if ($owner instanceof Stmt\ClassLike || $owner->getType() === 'Stmt_Function') {
                break;
            }

            $owner = self::parentOf($owner);
        } while ($owner instanceof Node);

        return $names;
    }

    /**
     * Unresolved local and imported type aliases cannot become native class consumers.
     *
     * @throws ParserException
     *
     * @return array<string, true>
     */
    private static function declaredBindings(Node $owner): array
    {
        $names = [];
        $class = $owner instanceof Stmt\ClassLike;
        foreach (self::annotations($owner->getDocComment()?->getText() ?? '') as $tag => $payload) {
            $name = match (true) {
                in_array($tag, self::TEMPLATES, true),
                $class && in_array($tag, ['phpstan-type', 'psalm-type'], true)               => self::prefix('/^'.self::IDENTIFIER.'(?=\s|=|$)/', trim($payload)),
                $class && in_array($tag, ['phpstan-import-type', 'psalm-import-type'], true) => self::importedName(trim($payload)),
                default                                                                      => '',
            };
            if ($name !== '') {
                $names[$name] = true;
            }
        }

        return $names;
    }

    /**
     * A rename replaces the imported name. An incomplete rename binds neither name.
     *
     * @throws ParserException
     */
    private static function importedName(string $payload): string
    {
        $source = '\\\\?'.self::IDENTIFIER.'(?:\\\\'.self::IDENTIFIER.')*';
        $import = self::prefix('/^'.self::IDENTIFIER.'\s+from\s+'.$source.'(?=\s|$)/', $payload);
        if ($import === '') {
            return '';
        }

        $tail = trim(substr($payload, strlen($import)));
        if (self::prefix('/^as\b/', $tail) !== '') {
            return self::prefix('/^as\s+\K'.self::IDENTIFIER.'(?=\s|$)/', $tail);
        }

        return self::prefix('/^'.self::IDENTIFIER.'/', $import);
    }

    /**
     * Only arguments of an actual parent, implementation or trait use consume types.
     *
     * @throws ParserException
     */
    private static function genericArguments(Node $node, string $tag, string $text, NameResolver $resolver): string
    {
        $type = self::prefix(self::TYPE_GRAMMAR.' ^ (?&name) (?&generic) (?&end) ~ix', trim($text));
        $root = strstr($type, '<', true);
        if ($root === false) {
            return '';
        }

        $name = self::documentedName($root, $resolver, []);
        foreach (self::genericTargets($node)[$tag] ?? [] as $target) {
            if (ClassFactsExtractor::resolvedName($target)->toLowerString() === $name) {
                return substr($type, strlen($root) + 1, -1);
            }
        }

        return '';
    }

    /**
     * Class parents are singular, while interfaces can extend multiple contracts.
     *
     * @return array<string, Node\Name[]>
     */
    private static function genericTargets(Node $node): array
    {
        return match (true) {
            $node instanceof Stmt\Class_     => ['extends' => array_filter([$node->extends]), 'implements' => $node->implements],
            $node instanceof Stmt\Interface_ => ['extends' => $node->extends],
            $node instanceof Stmt\Enum_      => ['implements' => $node->implements],
            $node instanceof Stmt\TraitUse   => ['use' => $node->traits],
            default                          => [],
        };
    }

    /**
     * Resolve whole class names without interpreting template variables as imported classes.
     *
     * @param array<string, true> $templates
     */
    private static function documentedName(string $class, NameResolver $resolver, array $templates): ?string
    {
        if (array_key_exists($class, $templates) || str_contains($class, '-')) {
            return null;
        }

        if (in_array(strtolower($class), [
            'int', 'integer', 'string', 'bool', 'boolean', 'float', 'double', 'number', 'numeric', 'scalar',
            'resource', 'mixed', 'array', 'iterable', 'list', 'null', 'true', 'false', 'void', 'never', 'empty', 'object', 'callable',
        ], true)) {
            return null;
        }

        if (str_starts_with($class, '\\')) {
            return strtolower(ltrim($class, '\\'));
        }

        $context = $resolver->getNameContext();
        if (str_starts_with(strtolower($class), 'namespace\\')) {
            return strtolower(ltrim(($context->getNamespace()?->toString() ?? '').'\\'.substr($class, 10), '\\'));
        }

        $name = new Node\Name($class);

        return $name->isSpecialClassName() ? null : $context->getResolvedClassName($name)->toLowerString();
    }

    /**
     * Match annotation roles to declarations rather than accepting arbitrary comment text.
     */
    private static function isDeclarationTag(Node $node, string $tag): bool
    {
        if (in_array($tag, self::TEMPLATES, true)) {
            return $node instanceof Node\FunctionLike || $node instanceof Stmt\ClassLike;
        }

        if ($node instanceof Stmt\ClassLike && in_array($tag, ['mixin', 'method', 'property', 'property-read', 'property-write'], true)) {
            return true;
        }

        return match ($node->getType()) {
            'Stmt_Trait'    => $tag === 'phpstan-require-implements',
            'Stmt_Property' => $tag === 'var',
            default         => $tag === 'var' && $node instanceof Node\Param && $node->isPromoted(),
        };
    }
}
