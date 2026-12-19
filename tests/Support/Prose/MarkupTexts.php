<?php

declare(strict_types=1);

namespace Tests\Support\Prose;

use App\Core\AppVersion;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * Reads every text a person reads that can show markup, so a name in it can be held to its mark.
 *
 * {@see self::KINDS} lists the kinds of text it reads, and {@see self::PLAIN} the kinds that can
 * show no markup and that it leaves alone. A text is a run of inline content between two block
 * edges, such as a paragraph, a list item, a setting's description, or a table cell. The content
 * of a button, a link, a label, a heading, a code span, an icon, and a badge is a name or a value
 * of its own, so it stands as one placeholder in the sentence around it, and the content of a
 * select, a script, a style, and a text area is no text of the page at all. A run is a text only
 * when it reads as a sentence, with a closing punctuation mark or a word of four letters or more
 * in lowercase, so a label that is a name alone, such as a menu's heading, and a title in Title
 * Case are none.
 */
final class MarkupTexts
{
    /** The kinds of text that can show markup, by the name a failure gives them. */
    public const array KINDS = [
        'view' => 'the text of a view under src/Web/Views outside its PHP: a setting\'s description, Setup, a dialog, a callout, an empty state, and a menu\'s note',
        'php markup' => 'a string literal under src/Web that holds a tag, such as a presenter\'s sentence',
        'script markup' => 'a string or template literal under web/assets/js/app that holds a tag, or that a script assigns to innerHTML, passes to insertAdjacentHTML(), or shows with markup: true',
        'help page' => 'a guide or manual page under site/content, whose mark is a name written as *Name*',
        'section description' => 'the description of a section a Settings page declares in $shellSections, which the shell escapes except for the marks OptionName::html() wrote into it',
        'class sentence' => 'a sentence a class builds that a view echoes into a paragraph or a description, escaped or with its marks, which EchoedCallTexts reads from the class',
        'plain text' => 'a sentence a string literal under src/ outside the views writes as plain text, such as a task\'s reason for a file or a tool\'s line, which carries each name in a NameMark the page draws',
    ];

    /** The kinds of text that can show no markup, each with the reason, for the evidence and the docs. */
    public const array PLAIN = [
        'tooltip' => 'a title or data-tooltip attribute, which the browser and app/tooltip show as plain text',
        'aria-label' => 'an aria-label, which a screen reader speaks and never draws',
        'placeholder' => 'an input\'s placeholder, which the browser draws as plain text',
        'option' => 'an <option> of a native select, which holds no markup',
        'toast' => 'a toast a script shows as plain text through textContent',
        'log line' => 'a log line, which is written to a file',
        'event' => 'an Events message, which the Events page escapes',
        'command line' => 'the output of bin/ and tools/, which a terminal shows',
        'api' => 'an /api/v1 answer, which is data a client renders',
        'escaped string' => 'a string a view or a script escapes before it shows it, such as a task\'s description or an option line\'s effect',
    ];

    /** Elements whose content is no text of the page. */
    private const array SKIPPED = ['script', 'style', 'title', 'textarea', 'select', 'option', 'svg', 'noscript'];

    /** Elements whose content is a name or a value of its own. */
    private const array NAMED = ['button', 'a', 'label', 'code', 'kbd', 'samp', 'pre', 'strong', 'b', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'summary', 'legend', 'dt', 'th', 'i', 'output'];

    /** Classes whose element holds a name or a value of its own. */
    private const string NAMED_CLASS = '/(?:^|\s)(?:btn|badge|[\w-]*chip|menu-item|[\w-]*token|[\w-]*(?:__|-)(?:title|label|name)|reference-link|text-emphasis|kbd)(?:\s|$)/';

    /** Classes that mark a name. */
    private const string MARK_CLASS = '/(?:^|\s)(?:option-name|help-name)(?:\s|$)/';

    /**
     * Stands in a view's markup where PHP code that echoes nothing sits, such as an `if` or an
     * `else`, which may join two texts a page never shows together.
     */
    private const string BRANCH = '<!--branch-->';

    /** Classes of an `<ol>` whose items are the steps a person takes, such as `modal-steps` and `gate-steps`. */
    private const string STEPS_CLASS = '/(?:^|\s)[\w-]*steps(?:\s|$)/';

    /** Elements that end a text where they open or close. */
    private const array BLOCKS = ['p', 'div', 'li', 'ul', 'ol', 'dl', 'dd', 'dt', 'section', 'article', 'header', 'footer', 'nav', 'aside', 'main', 'form', 'fieldset', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'details', 'summary', 'figure', 'figcaption', 'blockquote', 'pre', 'template', 'dialog', 'menu', 'legend', 'label'];

    /** Elements that never close. */
    private const array VOID = ['br', 'hr', 'img', 'input', 'meta', 'link', 'source', 'wbr', 'col', 'area', 'base', 'embed', 'param', 'track'];

    /** A call that writes the mark in a script's template literal. */
    private const string SCRIPT_MARK = '/^\s*(?:optionNameHtml|controlName)\(\s*(?:"([^"\\\\]*)"|\'([^\'\\\\]*)\')?/';

    /**
     * Every text of the repository that can show markup.
     *
     * @return list<MarkupText>
     */
    public static function fromRepository(string $repository): array
    {
        $texts = [];
        foreach (self::files($repository . '/src/Web', 'php') as $file) {
            $relative = self::relative($repository, $file);
            $source = (string) file_get_contents($file);
            if (str_starts_with($relative, 'src/Web/Views/')) {
                array_push($texts, ...self::ofView($relative, $source), ...self::ofSectionDescriptions($relative, $source));
            }
            array_push($texts, ...self::ofPhpLiterals($relative, $source));
        }
        foreach (self::files($repository . '/web/assets/js/app', 'js') as $file) {
            array_push($texts, ...self::ofScript(self::relative($repository, $file), (string) file_get_contents($file)));
        }
        foreach (['guides', 'manual'] as $section) {
            foreach (self::files($repository . '/site/content/' . $section, 'md') as $file) {
                array_push($texts, ...self::ofHelpPage(self::relative($repository, $file), (string) file_get_contents($file)));
            }
        }
        array_push($texts, ...EchoedCallTexts::fromRepository($repository)->texts);

        return $texts;
    }

    /**
     * The texts of a view, read from its markup outside the PHP. An echo of `OptionName::html()`
     * is a mark, an echo of a `SettingsPath` is the path as it reads, unmarked, and any other echo
     * is a placeholder.
     *
     * @return list<MarkupText>
     */
    public static function ofView(string $file, string $source): array
    {
        $html = '';
        /** @var list<array{0: int, 1: int}> $segments */
        $segments = [];
        $tokens = token_get_all($source);
        $line = 1;
        for ($i = 0, $count = count($tokens); $i < $count; $i++) {
            $token = $tokens[$i];
            if (is_array($token) && $token[0] === T_INLINE_HTML) {
                $segments[] = [strlen($html), $token[2]];
                $html .= $token[1];
                continue;
            }
            if (!is_array($token) || ($token[0] !== T_OPEN_TAG_WITH_ECHO && $token[0] !== T_OPEN_TAG)) {
                continue;
            }
            $line = $token[2];
            $echo = $token[0] === T_OPEN_TAG_WITH_ECHO;
            $code = '';
            for ($i++; $i < $count && !(is_array($tokens[$i]) && $tokens[$i][0] === T_CLOSE_TAG); $i++) {
                $code .= is_array($tokens[$i]) ? $tokens[$i][1] : $tokens[$i];
            }
            if ($echo) {
                $segments[] = [strlen($html), $line];
                $html .= self::echoed($code);
            } elseif ((int) strrpos($html, '>') >= (int) strrpos($html, '<')) {
                // Code inside a tag, such as an attribute an `if` adds, splits no text.
                $html .= self::BRANCH;
            }
        }

        $lineAt = static function (int $offset) use ($segments, $html): int {
            $start = 0;
            $line = 1;
            foreach ($segments as [$at, $segmentLine]) {
                if ($at > $offset) {
                    break;
                }
                $start = $at;
                $line = $segmentLine;
            }

            return $line + substr_count($html, "\n", $start, max(0, $offset - $start));
        };

        return self::walk($html, $lineAt, $file, 'view', true);
    }

    /**
     * The description of each section a Settings page declares in `$shellSections`, which the
     * shell shows with the marks `OptionName::html()` wrote into it. A literal reads as its words,
     * a mark as a mark, a Settings path as the path, unmarked, and anything else as a placeholder.
     *
     * @return list<MarkupText>
     */
    public static function ofSectionDescriptions(string $file, string $source): array
    {
        if (!str_contains($source, '$shellSections')) {
            return [];
        }
        $literal = "'(?:[^'\\\\]|\\\\.)*'";
        $piece = '(?:OptionName::html\(\s*(?:' . $literal . '|SettingsPath::[^()]*(?:\([^()]*\))?)\s*\)|' . $literal . '|SettingsPath::\w+->(?:value|then\([^()]*\))|\$\w+)';
        $pattern = "/'[a-z0-9-]+'\s*=>\s*\[(?=[^\[\]]*'title'\s*=>)[^\[\]]*?'description'\s*=>\s*(" . $piece . '(?:\s*\.\s*' . $piece . ')*)/s';
        if (preg_match_all($pattern, $source, $sections, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === 0) {
            return [];
        }

        $texts = [];
        foreach ($sections as $section) {
            [$expression, $offset] = $section[1];
            preg_match_all('/' . $piece . '/s', $expression, $pieces);
            $html = '';
            foreach ($pieces[0] as $code) {
                $html .= match (true) {
                    str_starts_with($code, 'OptionName::') => self::echoed($code),
                    str_starts_with($code, "'") => htmlspecialchars(stripcslashes(substr($code, 1, -1))),
                    default => self::echoed($code),
                };
            }
            $line = substr_count($source, "\n", 0, $offset) + 1;
            array_push($texts, ...self::walk($html, static fn(int $at): int => $line, $file, 'section description', false));
        }

        return $texts;
    }

    /**
     * Every text of the repository that is written as plain text outside a view: each string
     * literal of a PHP file under src/ that reads as a sentence and holds no tag, such as a tool's
     * line on Settings → Media Tools, a task's reason for a file, a health issue, or an Events
     * message. Such a text carries a name in a `NameMark`, which it writes as `*Name*` or with
     * `NameMark::of()`, and the page draws the mark.
     *
     * A migration step is not read, because a step that shipped in a release is never edited, and
     * its words are the history it keeps or the data it writes and looks for, such as a preset's
     * name, which a mark would change.
     *
     * @return list<MarkupText>
     */
    public static function plainFromRepository(string $repository): array
    {
        $texts = [];
        foreach (self::files($repository . '/src', 'php') as $file) {
            $relative = self::relative($repository, $file);
            if (!str_starts_with($relative, 'src/Web/Views/') && !self::isMigrationStep($relative)) {
                array_push($texts, ...self::ofPlainLiterals($relative, (string) file_get_contents($file)));
            }
        }

        return $texts;
    }

    /** Whether the file is a migration step of the main database or of runtime.db, which is never read for texts. */
    public static function isMigrationStep(string $relative): bool
    {
        return str_starts_with($relative, 'src/Core/Database/Migration/Steps/')
            || str_starts_with($relative, 'src/Core/Database/Migration/RuntimeSteps/');
    }

    /**
     * Whether a literal is code that a program reads rather than words a person reads: a regular
     * expression, an SQL statement, a path of a web address, or a single token such as a field
     * name of MediaInfo's output. A mark would change what the program matches or sends.
     */
    public static function isCode(string $literal): bool
    {
        return self::isPattern($literal) || preg_match('/\s/u', trim($literal)) !== 1;
    }

    /**
     * Whether a literal is a regular expression or a piece of one, an SQL statement or a piece of
     * one, a path of a web address, a declaration of C, or a line of a file Tabularr writes, which a
     * piece of a joined text can be too, unlike a single token such as a comma.
     */
    public static function isPattern(string $literal): bool
    {
        $trimmed = trim($literal);

        return preg_match('/^([\/~#]).*\1[a-zA-Z]*$/s', $trimmed) === 1
            || preg_match('/^(?:SELECT|INSERT|UPDATE|DELETE|WITH|CREATE|ALTER|DROP)\b|\bGLOB\b|\bTHEN\b/', $trimmed) === 1
            || str_contains($trimmed, '/* bulk-read-allow')
            || preg_match('/^\/\w/', $trimmed) === 1
            // A piece of a regular expression, with an escape such as \. or \d, or its end and flags.
            || preg_match('/\\\\[.dswbDSWB]|\$\/[a-z]*$/', $trimmed) === 1
            // A declaration of C, which a call through FFI reads.
            || str_contains($trimmed, 'typedef struct')
            // A line of a file Tabularr writes, such as the comment that opens a .plexmatch file or an NFO file.
            || preg_match('/^(?:# |<!--)/', $trimmed) === 1;
    }

    /**
     * The texts of each string literal of a PHP file that reads as a sentence and holds no tag, with
     * each name written as `*Name*` read as marked, as `NameMark::fromStars()` marks it.
     *
     * @return list<MarkupText>
     */
    public static function ofPlainLiterals(string $file, string $source): array
    {
        $texts = [];
        foreach (token_get_all($source) as $token) {
            if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            $literal = $token[1][0] === "'"
                ? str_replace(['\\\\', "\\'"], ['\\', "'"], substr($token[1], 1, -1))
                : stripcslashes(substr($token[1], 1, -1));
            if (preg_match('/<[a-zA-Z\/]/', $literal) === 1 || self::isCode($literal) || !self::isSentence($literal)) {
                continue;
            }
            $marked = str_replace([NameMark::OPEN, NameMark::CLOSE], [MarkupText::MARK_OPEN, MarkupText::MARK_CLOSE], NameMark::fromStars($literal));
            $texts[] = new MarkupText($file, 'plain text', $marked, [[0, $token[2]]]);
        }

        return $texts;
    }

    /**
     * The texts of each string literal of a PHP file that holds a tag.
     *
     * @return list<MarkupText>
     */
    public static function ofPhpLiterals(string $file, string $source): array
    {
        $texts = [];
        foreach (token_get_all($source) as $token) {
            if (!is_array($token) || ($token[0] !== T_CONSTANT_ENCAPSED_STRING && $token[0] !== T_ENCAPSED_AND_WHITESPACE)) {
                continue;
            }
            $literal = $token[1];
            if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $literal = $literal[0] === "'"
                    ? str_replace(['\\\\', "\\'"], ['\\', "'"], substr($literal, 1, -1))
                    : stripcslashes(substr($literal, 1, -1));
            }
            if (preg_match('/<[a-zA-Z\/]/', $literal) !== 1) {
                continue;
            }
            $line = $token[2];
            array_push($texts, ...self::walk($literal, static fn(int $offset): int => $line + substr_count($literal, "\n", 0, $offset), $file, 'php markup', false));
        }

        return $texts;
    }

    /**
     * The texts of each literal a script builds as HTML: one that holds a tag, or one the
     * statement around it assigns to `innerHTML`, passes to `insertAdjacentHTML()`, or shows with
     * `markup: true`. A template literal's `optionNameHtml()` is a mark, and any other
     * substitution a placeholder.
     *
     * @return list<MarkupText>
     */
    public static function ofScript(string $file, string $source): array
    {
        $texts = [];
        foreach (self::scriptLiterals($source) as [$literal, $start, $end]) {
            $before = substr($source, max(0, $start - 200), min(200, $start));
            $cut = max((int) strrpos($before, ';'), (int) strrpos($before, '{'), (int) strrpos($before, '}'));
            $before = substr($before, $cut);
            $after = substr($source, $end, 200);
            $after = substr($after, 0, ($semicolon = strpos($after, ';')) === false ? 200 : $semicolon);
            $html = preg_match('/<[a-zA-Z\/]/', $literal) === 1
                || preg_match('/\.(?:inner|outer)HTML\s*\+?=|insertAdjacentHTML\(|\bhtml\s*:\s*$/', $before) === 1
                || preg_match('/^[^)]*\bmarkup\s*:\s*true/', $after) === 1;
            if (!$html) {
                continue;
            }
            $line = substr_count($source, "\n", 0, $start) + 1;
            array_push($texts, ...self::walk($literal, static fn(int $offset): int => $line + substr_count($literal, "\n", 0, $offset), $file, 'script markup', false));
        }

        return $texts;
    }

    /**
     * The texts of a guide or manual page: each paragraph, list item, and table cell, outside its
     * front matter, its headings, its code, and its comments. A name written as `*Name*` or
     * `**Name**` is a mark, and a code span, a link, and a reference such as `{setting:key}` are
     * placeholders, because the page draws each as a name or a value of its own.
     *
     * @return list<MarkupText>
     */
    public static function ofHelpPage(string $file, string $source): array
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $source));
        $texts = [];
        $block = '';
        $blockLine = 0;
        $inFront = isset($lines[0]) && trim($lines[0]) === '---';
        $inFence = false;
        $flush = static function () use (&$block, &$blockLine, &$texts, $file): void {
            if (trim($block) !== '') {
                $text = self::helpInline($block);
                if (self::isSentence($text)) {
                    $texts[] = new MarkupText($file, 'help page', $text, [[0, $blockLine]]);
                }
            }
            $block = '';
        };
        foreach ($lines as $index => $raw) {
            $number = $index + 1;
            if ($inFront) {
                if ($index > 0 && trim($raw) === '---') {
                    $inFront = false;
                }
                continue;
            }
            if (preg_match('/^\s*(```|~~~)/', $raw) === 1) {
                $flush();
                $inFence = !$inFence;
                continue;
            }
            $line = trim((string) preg_replace('/<!--.*?-->/', '', $raw));
            if ($inFence || $line === '' || str_starts_with($line, '#') || preg_match('/^\|?\s*:?-{3,}/', $line) === 1) {
                $flush();
                continue;
            }
            if (str_starts_with($line, '|')) {
                $flush();
                foreach (explode('|', trim($line, '|')) as $cell) {
                    $block = $cell;
                    $blockLine = $number;
                    $flush();
                }
                continue;
            }
            $line = (string) preg_replace('/^>\s?(?:\[![A-Z]+\]\s*)?/', '', $line);
            if (preg_match('/^(?:[-*+]|\d+\.)\s+/', $line) === 1) {
                $flush();
                $line = (string) preg_replace('/^(?:[-*+]|\d+\.)\s+/', '', $line);
            }
            if ($block === '') {
                $blockLine = $number;
            }
            $block .= ($block === '' ? '' : "\n") . $line;
        }
        $flush();

        return $texts;
    }

    /** A help page's inline Markdown as a text with its marks and placeholders. */
    private static function helpInline(string $markdown): string
    {
        $object = MarkupText::OBJECT;
        $text = (string) preg_replace(
            ['/`[^`]*`/', '/!?\[[^\]]*\]\([^)]*\)/', '/\{[a-z-]+:[^}]*\}/', '/<[^>]+>/'],
            [$object, $object, $object, ''],
            $markdown,
        );

        return (string) preg_replace('/\*\*?([^*\n]+?)\*\*?/', MarkupText::MARK_OPEN . '$1' . MarkupText::MARK_CLOSE, $text);
    }

    /**
     * What an echo of a view prints, as the guard reads it.
     */
    private static function echoed(string $code): string
    {
        if (preg_match('/^\s*OptionName::html\(\s*(.*)\)\s*;?\s*$/s', $code, $mark) === 1) {
            $name = preg_match("/^'((?:[^'\\\\]|\\\\.)*)'$/s", trim($mark[1]), $literal) === 1
                ? stripcslashes($literal[1])
                : (self::settingsPathOf($mark[1]) ?? MarkupText::OBJECT);

            return MarkupText::MARK_OPEN . htmlspecialchars($name) . MarkupText::MARK_CLOSE;
        }
        if (!str_contains($code, 'AppLink::') && !str_contains($code, 'LinkHtml') && ($path = self::settingsPathOf($code)) !== null) {
            return htmlspecialchars($path);
        }
        if (preg_match('/^\s*ViewEscape::escape\(\s*AppVersion::NAME\s*\)\s*;?\s*$/', $code) === 1) {
            return AppVersion::NAME;
        }

        return MarkupText::OBJECT;
    }

    /** The Settings path an expression writes with literal arguments, or null when it writes none. */
    private static function settingsPathOf(string $code): ?string
    {
        $steps = static function (string $list): array {
            preg_match_all("~'((?:[^'\\\\]|\\\\.)*)'~s", $list, $found);

            return array_map(stripcslashes(...), $found[1]);
        };
        if (preg_match("~SettingsPath::of\\(((?:\\s*'(?:[^'\\\\]|\\\\.)*'\\s*,?)+)\\)~", $code, $of) === 1) {
            $parts = $steps($of[1]);

            return count($parts) < 2 ? null : SettingsPath::of(...$parts);
        }
        if (preg_match("~SettingsPath::(\\w+)->(?:value|then\\(((?:\\s*'(?:[^'\\\\]|\\\\.)*'\\s*,?)+)\\))~", $code, $case) === 1) {
            foreach (SettingsPath::cases() as $page) {
                if ($page->name === $case[1]) {
                    $later = ($case[2] ?? '') === '' ? [] : $steps($case[2]);

                    return $later === [] ? $page->value : $page->then(...$later);
                }
            }
        }

        return null;
    }

    /**
     * Walks markup and returns its texts.
     *
     * @param \Closure(int): int $lineAt The source line of a byte offset of `$html`.
     * @param bool $page Whether `$html` is a whole page or partial, rather than a literal that holds a piece of one.
     * @return list<MarkupText>
     */
    private static function walk(string $html, \Closure $lineAt, string $file, string $kind, bool $page): array
    {
        if (!$page) {
            // A literal may open inside a tag, as in `'-start">Start</label>'`, or end inside
            // one, and neither piece of the tag is text.
            $html = (string) preg_replace('/<[a-zA-Z\/][^<>]*$/', '', $html);
            if (preg_match('/^[^<]*>/', $html, $tail) === 1) {
                $html = str_repeat(' ', strlen($tail[0])) . substr($html, strlen($tail[0]));
            }
        }
        $texts = [];
        /** @var list<array{tag: string, mode: string, class: string}> $stack */
        $stack = [];
        $buffer = '';
        $anchors = [];
        $breaks = [];
        $flush = static function () use (&$buffer, &$anchors, &$breaks, &$texts, &$stack, $file, $kind): void {
            if (self::isSentence($buffer)) {
                $step = array_filter($stack, static fn(array $frame): bool => $frame['tag'] === 'ol' && preg_match(self::STEPS_CLASS, $frame['class']) === 1) !== [];
                $texts[] = new MarkupText($file, $kind, $buffer, $anchors, $step, $breaks);
            }
            $buffer = '';
            $anchors = [];
            $breaks = [];
        };
        $context = static function () use (&$stack): string {
            $modes = array_column($stack, 'mode');

            return in_array('skip', $modes, true) ? 'skip' : (in_array('name', $modes, true) ? 'name' : 'text');
        };

        $parts = preg_split('/(<!--.*?-->|<[a-zA-Z\/!][^<>]*>)/s', $html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_OFFSET_CAPTURE) ?: [];
        foreach ($parts as $index => [$part, $offset]) {
            if ($index % 2 === 0) {
                if ($part !== '' && $context() === 'text') {
                    $anchors[] = [strlen($buffer), $lineAt($offset)];
                    $buffer .= html_entity_decode($part, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
                continue;
            }
            if (str_starts_with($part, '<!')) {
                if ($part === self::BRANCH && $context() === 'text') {
                    $breaks[] = strlen($buffer);
                }
                continue;
            }
            if (preg_match('/^<\/([a-zA-Z][a-zA-Z0-9-]*)/', $part, $close) === 1) {
                $tag = strtolower($close[1]);
                for ($j = count($stack) - 1; $j >= 0; $j--) {
                    if ($stack[$j]['tag'] === $tag) {
                        $popped = array_splice($stack, $j);
                        if ($context() === 'text') {
                            foreach (array_reverse($popped) as $frame) {
                                $buffer .= match (true) {
                                    $frame['mode'] === 'mark' => MarkupText::MARK_CLOSE,
                                    $frame['mode'] === '' && !in_array($frame['tag'], self::BLOCKS, true) => MarkupText::EDGE,
                                    default => '',
                                };
                            }
                            if (in_array($tag, self::BLOCKS, true)) {
                                $flush();
                            }
                        }
                        break;
                    }
                }
                continue;
            }
            if (preg_match('/^<([a-zA-Z][a-zA-Z0-9-]*)/', $part, $open) !== 1) {
                continue;
            }
            $tag = strtolower($open[1]);
            $class = preg_match('/\bclass\s*=\s*(["\'])(.*?)\1/s', $part, $classes) === 1 ? $classes[2] : '';
            $outer = $context();
            if (in_array($tag, self::VOID, true) || str_ends_with($part, '/>')) {
                if ($outer === 'text') {
                    if ($tag === 'br' || $tag === 'hr') {
                        $flush();
                    } elseif ($tag === 'input' || $tag === 'img') {
                        $buffer .= MarkupText::OBJECT;
                    }
                }
                continue;
            }
            $mode = match (true) {
                in_array($tag, self::SKIPPED, true) => 'skip',
                preg_match(self::MARK_CLASS, $class) === 1 => 'mark',
                in_array($tag, self::NAMED, true), preg_match(self::NAMED_CLASS, $class) === 1 => 'name',
                default => '',
            };
            if ($outer === 'text') {
                if (in_array($tag, self::BLOCKS, true)) {
                    $flush();
                }
                $buffer .= match ($mode) {
                    'mark' => MarkupText::MARK_OPEN,
                    'name', 'skip' => MarkupText::OBJECT,
                    default => in_array($tag, self::BLOCKS, true) ? '' : MarkupText::EDGE,
                };
            }
            $stack[] = ['tag' => $tag, 'mode' => $mode, 'class' => $class];
        }
        $flush();

        return $texts;
    }

    /**
     * Whether a run reads as a sentence: it holds a letter, and a closing punctuation mark or a
     * word of four letters or more in lowercase, outside its marks.
     */
    public static function isSentence(string $text): bool
    {
        $outside = (string) preg_replace('/' . MarkupText::MARK_OPEN . '.*?' . MarkupText::MARK_CLOSE . '/us', ' ', $text);
        $outside = trim(str_replace([MarkupText::OBJECT, MarkupText::EDGE, "\u{00A0}"], ' ', $outside));
        if (preg_match('/\p{L}/u', $outside) !== 1) {
            return false;
        }
        // A title in Title Case, such as a guide's "Media Server Shows the Wrong Episode", is a
        // name of its own rather than a sentence.
        if (preg_match('/[.?!:…]$/u', $outside) !== 1 && preg_match('/(?<![\p{L}\p{N}\'’])\p{Ll}[\p{L}\'’]{3,}/u', $outside) !== 1) {
            return false;
        }

        return preg_match('/(?<![\p{L}\p{N}\'’])\p{Ll}/u', $outside) === 1 || preg_match('/[.?!:…]$/u', $outside) === 1;
    }

    /**
     * Each string and template literal of a script with its text and the byte offsets where it
     * starts and ends, outside the script's comments and regular expressions. A template
     * literal's substitutions are read for the literals inside them, and stand in the text as a
     * mark or a placeholder.
     *
     * @return list<array{0: string, 1: int, 2: int}>
     */
    public static function scriptLiterals(string $source): array
    {
        $literals = [];
        self::scanScript($source, 0, strlen($source), $literals);

        return $literals;
    }

    /**
     * Scans `$source` from `$at` up to `$end`, or up to the `}` that closes a substitution when
     * `$inSubstitution`, and returns the offset after it.
     *
     * @param list<array{0: string, 1: int, 2: int}> $literals
     */
    private static function scanScript(string $source, int $at, int $end, array &$literals, bool $inSubstitution = false): int
    {
        $depth = 0;
        $previous = '';
        while ($at < $end) {
            $char = $source[$at];
            $next = $source[$at + 1] ?? '';
            if ($char === '/' && $next === '/') {
                $newline = strpos($source, "\n", $at);
                $at = $newline === false ? $end : $newline;
                continue;
            }
            if ($char === '/' && $next === '*') {
                $close = strpos($source, '*/', $at + 2);
                $at = $close === false ? $end : $close + 2;
                continue;
            }
            if ($char === '/' && ($previous === '' || str_contains('(,=:[!&|?{};+-*%<>~^', $previous) || preg_match('/\b(?:return|typeof|case|in|of|void|delete)\s*$/', substr($source, max(0, $at - 10), 10)) === 1)) {
                $at = self::skipRegex($source, $at, $end);
                $previous = '/';
                continue;
            }
            if ($char === '"' || $char === "'") {
                $start = $at;
                $text = '';
                for ($at++; $at < $end && $source[$at] !== $char && $source[$at] !== "\n"; $at++) {
                    if ($source[$at] === '\\') {
                        $text .= self::scriptEscape($source[$at + 1] ?? '');
                        $at++;
                        continue;
                    }
                    $text .= $source[$at];
                }
                $at++;
                $literals[] = [$text, $start, $at];
                $previous = 'x';
                continue;
            }
            if ($char === '`') {
                $start = $at;
                $text = '';
                for ($at++; $at < $end && $source[$at] !== '`';) {
                    if ($source[$at] === '\\') {
                        $text .= self::scriptEscape($source[$at + 1] ?? '');
                        $at += 2;
                        continue;
                    }
                    if ($source[$at] === '$' && ($source[$at + 1] ?? '') === '{') {
                        $expressionStart = $at + 2;
                        $at = self::scanScript($source, $expressionStart, $end, $literals, true);
                        $expression = substr($source, $expressionStart, $at - 1 - $expressionStart);
                        $text .= preg_match(self::SCRIPT_MARK, $expression, $mark) === 1
                            ? MarkupText::MARK_OPEN . (($mark[1] ?? '') !== '' ? $mark[1] : ($mark[2] ?? MarkupText::OBJECT)) . MarkupText::MARK_CLOSE
                            : MarkupText::OBJECT;
                        continue;
                    }
                    $text .= $source[$at];
                    $at++;
                }
                $at++;
                $literals[] = [$text, $start, $at];
                $previous = 'x';
                continue;
            }
            if ($inSubstitution) {
                if ($char === '{') {
                    $depth++;
                } elseif ($char === '}') {
                    if ($depth === 0) {
                        return $at + 1;
                    }
                    $depth--;
                }
            }
            if (!ctype_space($char)) {
                $previous = ctype_alnum($char) || $char === '_' || $char === '$' || $char === ')' || $char === ']' ? 'x' : $char;
            }
            $at++;
        }

        return $at;
    }

    /** The offset after a regular expression literal that starts at `$at`. */
    private static function skipRegex(string $source, int $at, int $end): int
    {
        $inClass = false;
        for ($at++; $at < $end && $source[$at] !== "\n"; $at++) {
            $char = $source[$at];
            if ($char === '\\') {
                $at++;
            } elseif ($char === '[') {
                $inClass = true;
            } elseif ($char === ']') {
                $inClass = false;
            } elseif ($char === '/' && !$inClass) {
                $at++;
                while ($at < $end && ctype_alpha($source[$at])) {
                    $at++;
                }

                return $at;
            }
        }

        return $at;
    }

    /** The character a script's escape writes, with `\u` left as written, because no name holds one. */
    private static function scriptEscape(string $char): string
    {
        return match ($char) {
            'n' => "\n",
            't' => "\t",
            default => $char,
        };
    }

    private static function relative(string $repository, string $file): string
    {
        return ltrim(substr(str_replace('\\', '/', $file), strlen(str_replace('\\', '/', $repository))), '/');
    }

    /** @return list<string> */
    private static function files(string $directory, string $extension): array
    {
        if (!is_dir($directory)) {
            return [];
        }
        $files = [];
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile() && $item->getExtension() === $extension) {
                $files[] = str_replace('\\', '/', $item->getPathname());
            }
        }
        sort($files);

        return $files;
    }
}
