<?php

declare(strict_types=1);

namespace Tests\Support\Prose;

use App\Core\Utils\NameMark;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitor\ParentConnectingVisitor;
use PhpParser\ParserFactory;

/**
 * The plain texts a PHP file joins from pieces with `.`, such as a literal and a constant, read
 * whole, so a name a constant brings into a sentence is read where the sentence is written.
 *
 * `MarkupTexts::ofPlainLiterals()` reads each literal on its own, so a name that a constant gives
 * a sentence, such as `SettingsPath::Tools->value` in "Set its location under Settings → Media
 * Tools → Custom Executable Paths.", is read by neither. A join is read when no piece of it holds
 * a tag. A literal and an interpolated string are their own words, a constant whose class and name
 * the file gives is its value, an enum case's `->value` is the case's value, `NameMark::of()` is
 * its name in a mark, and any other piece is a value the text is filled with, which holds no text
 * of the sentence.
 *
 * A finding of a joined text is one the readers of single literals cannot make: a name across two
 * pieces, a name a constant whose whole value is a name brings, such as a page's path, or a name
 * in a literal that is no sentence of its own, such as "Custom Executable Paths." at the end of a
 * join. The path of a Settings page that `SettingsPath::Case->value` brings into a sentence is a
 * name too, so it is found unless a mark holds it or an exception allows it. A name inside any
 * other constant is read where that constant is declared, so each of its uses does not report it
 * again.
 */
final class JoinedTexts
{
    /** A literal, whose words are read where they are written. */
    public const string LITERAL = 'literal';

    /** A constant whose whole value is a name of the list, such as a page's path. */
    public const string NAME = 'name';

    /** Any other constant, read where it is declared. */
    public const string CONSTANT = 'constant';

    /** The path of a Settings page that `SettingsPath` gives, which is a name wherever a sentence joins it. */
    public const string PAGE = 'page';

    /** A value the text is filled with, or a name in its mark, which holds no unmarked word. */
    public const string VALUE = 'value';

    /**
     * Each joined plain text of every PHP file under src/ outside the views, as
     * `MarkupTexts::plainFromRepository()` reads their literals.
     *
     * @return list<array{text: MarkupText, pieces: list<array{start: int, end: int, kind: string, alone: bool}>}>
     */
    public static function fromRepository(string $repository, UiNameList $list): array
    {
        $texts = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($repository . '/src', \FilesystemIterator::SKIP_DOTS));
        $paths = [];
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $paths[] = str_replace('\\', '/', $file->getPathname());
            }
        }
        sort($paths);
        $root = str_replace('\\', '/', $repository);
        foreach ($paths as $path) {
            $relative = ltrim(substr($path, strlen($root)), '/');
            if (!str_starts_with($relative, 'src/Web/Views/') && !MarkupTexts::isMigrationStep($relative)) {
                array_push($texts, ...self::ofSource($relative, (string) file_get_contents($path), $list));
            }
        }

        return $texts;
    }

    /**
     * Each plain text the source joins with `.`, whole, with where each piece stands in it and
     * what it is. `alone` says whether a literal piece is read on its own by
     * `MarkupTexts::ofPlainLiterals()`, which it is when it reads as a sentence and is more than
     * one name.
     *
     * @return list<array{text: MarkupText, pieces: list<array{start: int, end: int, kind: string, alone: bool}>}>
     */
    public static function ofSource(string $file, string $source, UiNameList $list): array
    {
        if (!str_contains($source, '.')) {
            return [];
        }
        $parser = (new ParserFactory())->createForNewestSupportedVersion();
        // A file of src/ that does not parse fails the test here, which is where it should fail.
        $ast = $parser->parse($source) ?? [];
        $traverser = new NodeTraverser(new NameResolver(), new ParentConnectingVisitor());
        $ast = $traverser->traverse($ast);
        // The constants the file declares, so a class that is not loaded, such as a fixture's,
        // still gives its constants' values.
        self::$declared = [];
        foreach ((new NodeFinder())->findInstanceOf($ast, Node\Stmt\ClassConst::class) as $constants) {
            $owner = self::owner($constants);
            foreach ($constants->consts as $constant) {
                if ($owner !== null) {
                    self::$declared[$owner . '::' . $constant->name->toString()] = $constant->value;
                }
            }
        }
        $texts = [];
        foreach ((new NodeFinder())->findInstanceOf($ast, Node\Expr\BinaryOp\Concat::class) as $join) {
            if ($join->getAttribute('parent') instanceof Node\Expr\BinaryOp\Concat) {
                continue;
            }
            $read = self::read($join, $list);
            if ($read === null) {
                continue;
            }
            [$text, $pieces] = $read;
            if (MarkupTexts::isCode($text) || !MarkupTexts::isSentence($text)) {
                continue;
            }
            $texts[] = ['text' => new MarkupText($file, 'plain text', $text, [[0, $join->getStartLine()]]), 'pieces' => $pieces];
        }

        return $texts;
    }

    /**
     * The findings of a joined text that no reader of a single literal makes.
     *
     * @param array{text: MarkupText, pieces: list<array{start: int, end: int, kind: string, alone: bool}>} $joined
     * @return list<array{name: string, line: int, text: string, offset: int, length: int}>
     */
    public static function findings(array $joined, UnmarkedNames $unmarked): array
    {
        $findings = [];
        foreach ($unmarked->in($joined['text']) as $finding) {
            $end = $finding['offset'] + $finding['length'];
            foreach ($joined['pieces'] as $piece) {
                if ($finding['offset'] < $piece['start'] || $finding['offset'] >= $piece['end']) {
                    continue;
                }
                $within = $end <= $piece['end'];
                if (!$within || $piece['kind'] === self::NAME || ($piece['kind'] === self::LITERAL && !$piece['alone'])) {
                    $findings[] = $finding;
                }
                break;
            }
        }
        // A page's path is a name wherever a sentence joins it, though no name of the list is
        // its whole value, so it is found here unless a finding above already holds it.
        $sentence = array_filter($joined['pieces'], static fn(array $piece): bool => $piece['kind'] === self::LITERAL && preg_match('/\p{L}{2,}/u', substr($joined['text']->text, $piece['start'], $piece['end'] - $piece['start'])) === 1) !== [];
        foreach ($sentence ? $joined['pieces'] : [] as $piece) {
            $covered = array_filter($findings, static fn(array $finding): bool => $finding['offset'] < $piece['end'] && $finding['offset'] + $finding['length'] > $piece['start']) !== [];
            $before = substr($joined['text']->text, 0, $piece['start']);
            $inMark = substr_count($before, MarkupText::MARK_OPEN) > substr_count($before, MarkupText::MARK_CLOSE);
            $name = str_replace("\u{00A0}", ' ', substr($joined['text']->text, $piece['start'], $piece['end'] - $piece['start']));
            if ($piece['kind'] === self::PAGE && !$covered && !$inMark && !$unmarked->allows($name, $joined['text']->plain(), $joined['text']->file)) {
                $findings[] = [
                    'name'   => $name,
                    'line'   => $joined['text']->lineAt($piece['start']),
                    'text'   => $joined['text']->text,
                    'offset' => $piece['start'],
                    'length' => $piece['end'] - $piece['start'],
                ];
            }
        }

        return $findings;
    }

    /**
     * The text of a join and its pieces, or null when a piece holds a tag, which makes the join
     * markup that `MarkupTexts::ofPhpLiterals()` reads.
     *
     * @return array{0: string, 1: list<array{start: int, end: int, kind: string, alone: bool}>}|null
     */
    private static function read(Node\Expr\BinaryOp\Concat $join, UiNameList $list): ?array
    {
        $text = '';
        $pieces = [];
        $hasConstant = false;
        foreach (self::operands($join) as $operand) {
            [$words, $kind] = self::piece($operand, $list);
            if ($kind === self::LITERAL && (preg_match('/<[a-zA-Z\/]/', $words) === 1 || MarkupTexts::isPattern($words))) {
                return null;
            }
            $hasConstant = $hasConstant || $kind === self::NAME || $kind === self::CONSTANT;
            $alone = $kind === self::LITERAL && MarkupTexts::isSentence($words)
                && !$list->has((string) preg_replace('/[\s.…:]+$/u', '', trim(str_replace("\u{00A0}", ' ', $words))));
            $pieces[] = ['start' => strlen($text), 'end' => strlen($text) + strlen($words), 'kind' => $kind, 'alone' => $alone];
            $text .= $words;
        }

        return count($pieces) < 2 ? null : [$text, $pieces];
    }

    /**
     * The operands of a join, in order, with each nested join opened.
     *
     * @return list<Node\Expr>
     */
    private static function operands(Node\Expr $expr): array
    {
        if ($expr instanceof Node\Expr\BinaryOp\Concat) {
            return [...self::operands($expr->left), ...self::operands($expr->right)];
        }

        return [$expr];
    }

    /**
     * The words of one piece and what it is.
     *
     * @return array{0: string, 1: string}
     */
    private static function piece(Node\Expr $expr, UiNameList $list): array
    {
        if ($expr instanceof Node\Scalar\String_) {
            return [self::marked(NameMark::fromStars($expr->value)), self::LITERAL];
        }
        if ($expr instanceof Node\Scalar\InterpolatedString) {
            $words = '';
            foreach ($expr->parts as $part) {
                $words .= $part instanceof Node\InterpolatedStringPart ? self::marked(NameMark::fromStars($part->value)) : MarkupText::OBJECT;
            }

            return [$words, self::LITERAL];
        }
        if ($expr instanceof Node\Expr\StaticCall && $expr->class instanceof Node\Name && $expr->class->toString() === NameMark::class && $expr->name instanceof Node\Identifier) {
            $argument = $expr->args[0] ?? null;
            if ($argument instanceof Node\Arg && $expr->name->toString() === 'of') {
                return [MarkupText::MARK_OPEN . self::piece($argument->value, $list)[0] . MarkupText::MARK_CLOSE, self::VALUE];
            }
            if ($argument instanceof Node\Arg && $expr->name->toString() === 'fromStars') {
                $words = '';
                foreach (self::operands($argument->value) as $operand) {
                    $words .= self::piece($operand, $list)[0];
                }

                return [$words, self::LITERAL];
            }
        }
        $value = self::constantValue($expr);
        if (is_string($value) && self::isSettingsPage($expr)) {
            return [self::marked($value), self::PAGE];
        }
        if (is_string($value)) {
            $words = self::marked($value);
            $isName = $list->has(trim(str_replace("\u{00A0}", ' ', $words)));

            return [$words, $isName ? self::NAME : self::CONSTANT];
        }

        return [MarkupText::OBJECT, self::VALUE];
    }

    /** @var array<string, Node\Expr> The constants of the file being read, by class and name. */
    private static array $declared = [];

    /** The name of the class, the interface, the trait, or the enum around the node, or null. */
    private static function owner(Node $node): ?string
    {
        $owner = $node->getAttribute('parent');
        while ($owner instanceof Node && !$owner instanceof Node\Stmt\ClassLike) {
            $owner = $owner->getAttribute('parent');
        }

        return $owner instanceof Node\Stmt\ClassLike && $owner->namespacedName !== null ? $owner->namespacedName->toString() : null;
    }

    /** The value of a constant or an enum case's `->value` the expression names, or null. */
    private static function constantValue(Node\Expr $expr): mixed
    {
        if ($expr instanceof Node\Expr\PropertyFetch && $expr->name instanceof Node\Identifier && $expr->name->toString() === 'value') {
            $case = self::constantValue($expr->var);

            return $case instanceof \BackedEnum ? $case->value : null;
        }
        if (!$expr instanceof Node\Expr\ClassConstFetch || !$expr->name instanceof Node\Identifier || !$expr->class instanceof Node\Name) {
            return null;
        }
        $class = $expr->class->toString();
        if (in_array(strtolower($class), ['self', 'static'], true)) {
            $class = self::owner($expr);
            if ($class === null) {
                return null;
            }
        }
        if (!class_exists($class) && !interface_exists($class) && !enum_exists($class) && !trait_exists($class)) {
            $local = self::$declared[$class . '::' . $expr->name->toString()] ?? null;
            if ($local === null) {
                return null;
            }
            $words = '';
            foreach (self::operands($local) as $operand) {
                $piece = $operand instanceof Node\Scalar\String_ ? $operand->value : self::constantValue($operand);
                if (!is_string($piece)) {
                    return null;
                }
                $words .= $piece;
            }

            return $words;
        }
        // Reflection reads a private constant too, which a sentence of its own class joins.
        $reflection = new \ReflectionClass($class);
        $name = $expr->name->toString();

        return $reflection->hasConstant($name) ? $reflection->getConstant($name) : null;
    }

    /** Whether the expression is a Settings page's path, `SettingsPath::Case->value`. */
    private static function isSettingsPage(Node\Expr $expr): bool
    {
        return $expr instanceof Node\Expr\PropertyFetch && $expr->var instanceof Node\Expr\ClassConstFetch
            && $expr->var->class instanceof Node\Name && $expr->var->class->toString() === \App\Core\Utils\SettingsPath::class;
    }

    /** The words with each NameMark the guard's own marks. */
    private static function marked(string $words): string
    {
        return str_replace([NameMark::OPEN, NameMark::CLOSE], [MarkupText::MARK_OPEN, MarkupText::MARK_CLOSE], $words);
    }
}
