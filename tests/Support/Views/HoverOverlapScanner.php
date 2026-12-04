<?php

declare(strict_types=1);

namespace Tests\Support\Views;

/**
 * Finds a native `title` that shares a hover with the app's own help.
 *
 * The browser shows the `title` of the nearest element under the pointer that has one, and
 * app/tooltip.js shows the `data-tooltip` of the nearest element that has one. A `title` on,
 * inside or around a `data-tooltip` or `data-help` trigger therefore puts two hovers on one
 * spot: the app's, and the browser's on its own delay, in its own font. The scanner reads
 * markup as a tree of tags and reports every such pair.
 *
 * It reads three kinds of source. A view is read with its PHP blocks masked, so a tag split
 * by `<?= ?>` still parses, and a block counts as a source when it echoes either attribute,
 * echoes a variable or closure whose value writes one, calls a presenter that writes one or
 * requires a partial that holds one. The string literals of a PHP statement or a script
 * expression are joined and read as one piece of markup. A script that sets both a `title`
 * and a tooltip on one element by property is caught by name.
 *
 * Branches of an `if` are read as written, one after the other, which is how the views are
 * laid out. A string built in one function and wrapped in another is out of reach.
 */
final class HoverOverlapScanner
{
    public const string TITLE = 'title';
    public const string HELP = 'help';

    private const array VOID_ELEMENTS = [
        'area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source',
        'track', 'wbr',
    ];

    /** Elements whose body is not markup, so a `<` inside one opens nothing. */
    private const array RAW_TEXT_ELEMENTS = ['script', 'style', 'textarea'];

    private const string TITLE_ATTRIBUTE = '(?<![\w-])title\s*=';
    private const string HELP_ATTRIBUTE = '(?<![\w-])(?:data-tooltip\s*=|data-help(?=[\s>\/"\'=]|$))';

    /**
     * A `title=` or tooltip written inside a string literal, with or without an escaped quote,
     * or a clipped value's title from app/value-title's `valueTitleHtml`.
     */
    private const string TITLE_IN_CODE = '/(?<![\w-])title=\\\\?["\']|\bvalueTitleHtml\s*\(/';
    private const string HELP_IN_CODE = '/(?<![\w-])data-(?:tooltip=\\\\?["\']|help\b(?!-))|[\'"]data-tooltip[\'"]\s*=>/';

    /** How far apart, in lines, a script's two property writes on one name may be. */
    private const int SAME_ELEMENT_WINDOW = 30;

    /** @var array<string, list<string>> partial path => the kinds it holds anywhere */
    private array $partialKinds = [];

    /** @var array<string, true> partials being read, which breaks a require cycle */
    private array $reading = [];

    /** How many opening tags every scan so far has read, the floor a guard checks. */
    private int $tagsRead = 0;

    /**
     * @param array<string, list<string>> $presenterKinds short class name => kinds its markup carries
     * @param array<string, array{0: string, 1: int}> $optionalTitles `Class::method` => the
     *        argument name and position that carries its title, for a presenter that writes
     *        one only when that argument is passed
     */
    public function __construct(
        private readonly array $presenterKinds = [],
        private readonly array $optionalTitles = [],
    ) {}

    /**
     * The kinds a piece of PHP writes as literal text, its comments aside.
     *
     * @return list<string>
     */
    public static function kindsInPhpSource(string $source): array
    {
        return self::kindsInText(self::withoutComments($source));
    }

    public function tagsRead(): int
    {
        return $this->tagsRead;
    }

    /**
     * Every overlap in one view file.
     *
     * @return list<string> one line per overlap, ready to print
     */
    public function scanView(string $path, string $label): array
    {
        [$masked, $blocks, $lines] = $this->maskPhp((string) file_get_contents($path));
        $directory = dirname($path);
        $variables = $this->variablesIn($blocks, $directory);

        $violations = $this->scan($masked, $label, function (string $code) use ($directory, $variables): array {
            return $this->kindsOfPhp($code, $directory, $variables);
        }, $blocks);
        foreach ($blocks as $index => $block) {
            $violations = array_merge(
                $violations,
                $this->scanPhpStrings($block, $label, $lines[$index], $directory, $variables),
            );
        }

        return $violations;
    }

    /**
     * Every overlap in the markup a PHP class builds out of string literals.
     *
     * @return list<string>
     */
    public function scanPhpFile(string $path, string $label): array
    {
        $source = (string) file_get_contents($path);

        return $this->scanPhpStrings($source, $label, 1, dirname($path), []);
    }

    /**
     * Every overlap in one script: its markup strings, and an element given both by property.
     *
     * @return list<string>
     */
    public function scanJs(string $source, string $label): array
    {
        $violations = [];
        foreach ($this->jsRuns($source) as [$masked, $holes]) {
            $violations = array_merge($violations, $this->scan(
                $masked,
                $label,
                static fn(string $code): array => self::kindsInText($code),
                $holes,
            ));
        }

        return array_merge($violations, $this->jsPropertyPairs($source, $label));
    }

    /**
     * Every overlap in a piece of plain markup, where a `${…}` hole is read by its own text.
     *
     * @return list<string>
     */
    public function scanMarkup(string $markup, string $label): array
    {
        $holes = [];
        $masked = (string) preg_replace_callback(
            '/\$\{((?:[^{}]|\{[^{}]*\})*)\}/',
            static function (array $match) use (&$holes): string {
                $holes[] = $match[1];

                return "\x01" . (count($holes) - 1) . "\x02";
            },
            $markup,
        );

        return $this->scan($masked, $label, static fn(string $code): array => self::kindsInText($code), $holes);
    }

    /**
     * Walks masked markup as a tree of tags and reports each title and tooltip that meet.
     *
     * @param callable(string): list<string> $kindsOfHole
     * @param list<string> $holes the code each `\x01N\x02` marker stands for
     * @return list<string>
     */
    private function scan(string $masked, string $label, callable $kindsOfHole, array $holes): array
    {
        $masked = (string) preg_replace_callback(
            '/<!--.*?-->/s',
            static fn(array $m): string => str_repeat("\n", substr_count($m[0], "\n")),
            $masked,
        );

        /** @var list<array{name: string, kinds: list<string>, line: int}> $stack */
        $stack = [];
        $violations = [];
        $tag = '/<(\/?)([a-zA-Z][a-zA-Z0-9-]*)((?:[^<>"\']|"[^"]*"|\'[^\']*\')*)>|\x01(\d+)\x02/';
        $offset = 0;
        while (preg_match($tag, $masked, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $at = $match[0][1];
            $offset = $at + strlen($match[0][0]);
            $line = substr_count($masked, "\n", 0, $at) + 1;

            if (isset($match[4]) && $match[4][1] !== -1) {
                $kinds = $kindsOfHole($holes[(int) $match[4][0]] ?? '');
                $violations = array_merge($violations, $this->clashes($stack, $kinds, $label, $line, 'content'));
                continue;
            }

            $name = strtolower($match[2][0]);
            if ($match[1][0] === '/') {
                for ($i = count($stack) - 1; $i >= 0; $i--) {
                    if ($stack[$i]['name'] === $name) {
                        $stack = array_slice($stack, 0, $i);
                        break;
                    }
                }
                continue;
            }

            $this->tagsRead++;
            $attributes = $match[3][0];
            $kinds = $this->kindsOfAttributes($attributes, $kindsOfHole, $holes);
            if (in_array(self::TITLE, $kinds, true) && in_array(self::HELP, $kinds, true)) {
                $violations[] = sprintf('%s:%d <%s> carries a title and a tooltip', $label, $line, $name);
            }
            $violations = array_merge($violations, $this->clashes($stack, $kinds, $label, $line, '<' . $name . '>'));

            if (in_array($name, self::RAW_TEXT_ELEMENTS, true)) {
                $close = stripos($masked, '</' . $name, $offset);
                $offset = $close === false ? strlen($masked) : $close;
                continue;
            }
            if (in_array($name, self::VOID_ELEMENTS, true) || str_ends_with(rtrim($attributes), '/')) {
                continue;
            }
            $stack[] = ['name' => $name, 'kinds' => $kinds, 'line' => $line];
        }

        return $violations;
    }

    /**
     * @param list<array{name: string, kinds: list<string>, line: int}> $stack
     * @param list<string> $kinds
     * @return list<string>
     */
    private function clashes(array $stack, array $kinds, string $label, int $line, string $what): array
    {
        $out = [];
        foreach ($kinds as $kind) {
            $other = $kind === self::TITLE ? self::HELP : self::TITLE;
            for ($i = count($stack) - 1; $i >= 0; $i--) {
                if (!in_array($other, $stack[$i]['kinds'], true)) {
                    continue;
                }
                $out[] = sprintf(
                    '%s:%d %s with a %s sits inside <%s> at line %d, which carries a %s',
                    $label,
                    $line,
                    $what,
                    $kind === self::TITLE ? 'title' : 'tooltip',
                    $stack[$i]['name'],
                    $stack[$i]['line'],
                    $other === self::TITLE ? 'title' : 'tooltip',
                );
                break;
            }
        }

        return $out;
    }

    /**
     * @param callable(string): list<string> $kindsOfHole
     * @param list<string> $holes
     * @return list<string>
     */
    private function kindsOfAttributes(string $attributes, callable $kindsOfHole, array $holes): array
    {
        $kinds = [];
        $plain = (string) preg_replace_callback(
            '/\x01(\d+)\x02/',
            static function (array $m) use (&$kinds, $kindsOfHole, $holes): string {
                $kinds = array_merge($kinds, $kindsOfHole($holes[(int) $m[1]] ?? ''));

                return ' ';
            },
            $attributes,
        );
        if (preg_match('/' . self::TITLE_ATTRIBUTE . '/i', $plain) === 1) {
            $kinds[] = self::TITLE;
        }
        if (preg_match('/' . self::HELP_ATTRIBUTE . '/i', $plain) === 1) {
            $kinds[] = self::HELP;
        }

        return array_values(array_unique($kinds));
    }

    /**
     * @return list<string>
     */
    private static function kindsInText(string $text): array
    {
        $kinds = [];
        if (preg_match(self::TITLE_IN_CODE, $text) === 1) {
            $kinds[] = self::TITLE;
        }
        if (preg_match(self::HELP_IN_CODE, $text) === 1) {
            $kinds[] = self::HELP;
        }

        return $kinds;
    }

    /**
     * What one PHP block writes: its own literals, the variables it echoes, the presenters it
     * calls and the partials it requires.
     *
     * @param array<string, list<string>> $variables variable name => kinds its value carries
     * @return list<string>
     */
    private function kindsOfPhp(string $code, string $directory, array $variables): array
    {
        $code = self::withoutComments($code);
        $kinds = self::kindsInText($code);
        if ($variables !== [] && preg_match_all('/\$([A-Za-z_]\w*)\b(?!\s*\.?=(?![=>]))/', $code, $uses) > 0) {
            foreach ($uses[1] as $name) {
                $kinds = array_merge($kinds, $variables[$name] ?? []);
            }
        }
        if (preg_match_all('/\b([A-Z][A-Za-z0-9]*)::([a-zA-Z_]\w*)\s*\(/', $code, $calls, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) > 0) {
            foreach ($calls as $call) {
                $class = $call[1][0];
                $callKinds = $this->presenterKinds[$class] ?? [];
                $optional = $this->optionalTitles[$class . '::' . $call[2][0]] ?? null;
                if ($optional !== null && !$this->passesArgument($code, $call[0][1] + strlen($call[0][0]), $optional)) {
                    $callKinds = array_values(array_diff($callKinds, [self::TITLE]));
                }
                $kinds = array_merge($kinds, $callKinds);
            }
        }
        foreach ($this->requiredPartials($code, $directory) as $partial) {
            $kinds = array_merge($kinds, $this->kindsOfPartial($partial));
        }

        return array_values(array_unique($kinds));
    }

    /**
     * Whether the call whose argument list opens just before `$start` passes one argument.
     *
     * @param array{0: string, 1: int} $argument the name, and its 1-based position
     */
    private function passesArgument(string $code, int $start, array $argument): bool
    {
        $depth = 1;
        $positional = 0;
        $current = '';
        $arguments = [];
        $length = strlen($code);
        for ($i = $start; $i < $length && $depth > 0; $i++) {
            $char = $code[$i];
            if ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
            } elseif ($char === ')' || $char === ']' || $char === '}') {
                $depth--;
            }
            if (($char === ',' && $depth === 1) || $depth === 0) {
                $arguments[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $char;
        }
        foreach ($arguments as $text) {
            if ($text === '') {
                continue;
            }
            if (preg_match('/^([a-zA-Z_]\w*)\s*:(?!:)/', $text, $named) === 1) {
                if ($named[1] === $argument[0]) {
                    return true;
                }
                continue;
            }
            $positional++;
        }

        return $positional >= $argument[1];
    }

    /**
     * @return list<string> absolute paths of the partials a block requires
     */
    private function requiredPartials(string $code, string $directory): array
    {
        $pattern = '/\b(?:require|include)(?:_once)?\s*\(?\s*__DIR__\s*\.\s*([\'"])([^\'"]+)\1/';
        if (preg_match_all($pattern, $code, $requires) === 0) {
            return [];
        }

        return array_map(static fn(string $relative): string => $directory . $relative, $requires[2]);
    }

    /**
     * The variables a view and the partials it requires assign markup to.
     *
     * A statement `$x = …` whose right side writes a `title=` or a tooltip, or names a
     * variable already known to, makes `$x` a source wherever the view echoes it. A closure
     * that returns ` title="…"` is the case this exists for. Statements are read in order.
     *
     * @param list<string> $blocks
     * @return array<string, list<string>>
     */
    private function variablesIn(array $blocks, string $directory): array
    {
        $variables = [];
        $code = self::withoutComments(implode(";\n", $blocks));
        foreach ($this->requiredPartials($code, $directory) as $partial) {
            $real = realpath($partial);
            if ($real === false || isset($this->reading[$real])) {
                continue;
            }
            $this->reading[$real] = true;
            [, $partialBlocks] = $this->maskPhp((string) file_get_contents($real));
            $variables = array_merge($variables, $this->variablesIn($partialBlocks, dirname($real)));
            unset($this->reading[$real]);
        }
        foreach ($this->statements($code) as $statement) {
            if (preg_match('/^\s*\$([A-Za-z_]\w*)\s*\.?=(?![=>])(.*)$/s', $statement, $assignment) !== 1) {
                continue;
            }
            $kinds = $this->kindsOfPhp($assignment[2], $directory, $variables);
            if ($kinds !== []) {
                $variables[$assignment[1]] = array_values(array_unique(array_merge($variables[$assignment[1]] ?? [], $kinds)));
            }
        }

        return $variables;
    }

    /**
     * PHP code split at each `;` that closes a top-level statement.
     *
     * @return list<string>
     */
    private function statements(string $code): array
    {
        $statements = [];
        $current = '';
        $depth = 0;
        foreach (token_get_all('<?php ' . $code) as $token) {
            if (is_array($token)) {
                if ($token[0] !== T_OPEN_TAG) {
                    $current .= $token[1];
                }
                continue;
            }
            if ($token === '(' || $token === '[' || $token === '{') {
                $depth++;
            } elseif ($token === ')' || $token === ']' || $token === '}') {
                $depth = max(0, $depth - 1);
            }
            if ($token === ';' && $depth === 0) {
                $statements[] = $current;
                $current = '';
                continue;
            }
            $current .= $token;
        }
        $statements[] = $current;

        return $statements;
    }

    /**
     * @return list<string>
     */
    private function kindsOfPartial(string $path): array
    {
        $real = realpath($path);
        if ($real === false) {
            return [];
        }
        if (isset($this->partialKinds[$real])) {
            return $this->partialKinds[$real];
        }
        if (isset($this->reading[$real])) {
            return [];
        }
        $this->reading[$real] = true;

        [$masked, $blocks] = $this->maskPhp((string) file_get_contents($real));
        $kinds = [];
        $plain = (string) preg_replace('/\x01\d+\x02/', ' ', $masked);
        if (preg_match('/<[a-zA-Z][^>]*' . self::TITLE_ATTRIBUTE . '/i', $plain) === 1) {
            $kinds[] = self::TITLE;
        }
        if (preg_match('/<[a-zA-Z][^>]*' . self::HELP_ATTRIBUTE . '/i', $plain) === 1) {
            $kinds[] = self::HELP;
        }
        $variables = $this->variablesIn($blocks, dirname($real));
        foreach ($blocks as $block) {
            $kinds = array_merge($kinds, $this->kindsOfPhp($block, dirname($real), $variables));
        }

        unset($this->reading[$real]);

        return $this->partialKinds[$real] = array_values(array_unique($kinds));
    }

    /**
     * Reads the string literals of each PHP statement as one piece of markup.
     *
     * The code between two literals of one statement stands as a hole, read for what it
     * writes. A `;`, `{` or `}` outside a string ends the piece.
     *
     * @param array<string, list<string>> $variables
     * @return list<string>
     */
    private function scanPhpStrings(string $code, string $label, int $firstLine, string $directory, array $variables): array
    {
        $tokens = token_get_all(str_starts_with(ltrim($code), '<?php') ? $code : '<?php ' . $code);
        $run = new MarkupRun();
        $runs = [];
        $line = $firstLine;
        $inString = false;

        foreach ($tokens as $token) {
            $id = is_array($token) ? $token[0] : null;
            $text = is_array($token) ? $token[1] : $token;
            if ($id === T_OPEN_TAG || $id === T_COMMENT || $id === T_DOC_COMMENT) {
                $line += substr_count($text, "\n");
                continue;
            }
            if ($text === '"' || $id === T_START_HEREDOC || $id === T_END_HEREDOC) {
                $inString = $text === '"' ? !$inString : $id === T_START_HEREDOC;
                $line += substr_count($text, "\n");
                continue;
            }
            if ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) {
                $literal = match (true) {
                    $id === T_ENCAPSED_AND_WHITESPACE => stripcslashes($text),
                    $text[0] === "'" => str_replace(["\\'", '\\\\'], ["'", '\\'], substr($text, 1, -1)),
                    default => stripcslashes(substr($text, 1, -1)),
                };
                $run->literal($literal, $line);
                $line += substr_count($text, "\n");
                continue;
            }
            if (!$inString && ($text === ';' || $text === '{' || $text === '}')) {
                $runs[] = $run->finish();
                continue;
            }
            $run->code($text);
            $line += substr_count($text, "\n");
        }
        $runs[] = $run->finish();

        $violations = [];
        foreach (array_filter($runs) as [$runMasked, $runHoles]) {
            $violations = array_merge($violations, $this->scan(
                $runMasked,
                $label,
                function (string $hole) use ($directory, $variables): array {
                    return $this->kindsOfPhp($hole, $directory, $variables);
                },
                $runHoles,
            ));
        }

        return $violations;
    }

    /**
     * The markup pieces of one script: the literals of each expression joined, the code
     * between them and each template's `${…}` standing as holes.
     *
     * @return list<array{0: string, 1: list<string>}>
     */
    private function jsRuns(string $source): array
    {
        $length = strlen($source);
        $run = new MarkupRun();
        $runs = [];
        $previous = '';
        $index = 0;

        while ($index < $length) {
            $char = $source[$index];
            $next = $index + 1 < $length ? $source[$index + 1] : '';

            if ($char === '/' && ($next === '/' || $next === '*')) {
                $end = $next === '/' ? strpos($source, "\n", $index) : strpos($source, '*/', $index + 2);
                $stop = $end === false ? $length : ($next === '/' ? $end : $end + 2);
                $run->code(str_repeat("\n", substr_count($source, "\n", $index, $stop - $index)));
                $index = $stop;
                continue;
            }
            if ($char === '/' && ($previous === '' || str_contains('(,=:[!&|?{};+-*%<>~^', $previous))) {
                $run->code(' ');
                $index = $this->jsSkipRegex($source, $index);
                $previous = '/';
                continue;
            }
            if ($char === '"' || $char === "'" || $char === '`') {
                $line = substr_count($source, "\n", 0, $index) + 1;
                [$text, $templateHoles, $index] = $this->jsReadLiteral($source, $index, $char);
                $run->literal($text, $line, $templateHoles);
                $previous = $char;
                continue;
            }
            if ($char === ';' || $char === '{' || $char === '}') {
                $runs[] = $run->finish();
            } else {
                $run->code($char);
            }
            if (trim($char) !== '') {
                $previous = $char;
            }
            $index++;
        }
        $runs[] = $run->finish();

        return array_values(array_filter($runs));
    }

    /**
     * Reads one literal from its opening quote.
     *
     * A template's `${…}` comes back as a `\x03N\x04` marker with its code in the list,
     * nested braces, strings and templates inside it respected.
     *
     * @return array{0: string, 1: list<string>, 2: int} the text, the hole code, the index after it
     */
    private function jsReadLiteral(string $source, int $index, string $quote): array
    {
        $length = strlen($source);
        $position = $index + 1;
        $text = '';
        $holes = [];
        while ($position < $length) {
            $char = $source[$position];
            if ($char === '\\' && $position + 1 < $length) {
                $text .= stripcslashes($char . $source[$position + 1]);
                $position += 2;
                continue;
            }
            if ($char === $quote) {
                return [$text, $holes, $position + 1];
            }
            if ($char === "\n" && $quote !== '`') {
                return [$text, $holes, $position];
            }
            if ($quote === '`' && $char === '$' && ($source[$position + 1] ?? '') === '{') {
                $end = $this->jsHoleEnd($source, $position + 2);
                $holes[] = substr($source, $position + 2, $end - $position - 2);
                $text .= "\x03" . (count($holes) - 1) . "\x04" . str_repeat("\n", substr_count($source, "\n", $position, $end - $position));
                $position = $end + 1;
                continue;
            }
            $text .= $char;
            $position++;
        }

        return [$text, $holes, $length];
    }

    /**
     * The index of the `}` that closes a template hole opened just before `$position`.
     */
    private function jsHoleEnd(string $source, int $position): int
    {
        $length = strlen($source);
        $depth = 1;
        while ($position < $length) {
            $char = $source[$position];
            if ($char === '"' || $char === "'" || $char === '`') {
                [, , $position] = $this->jsReadLiteral($source, $position, $char);
                continue;
            }
            if ($char === '{') {
                $depth++;
            } elseif ($char === '}') {
                $depth--;
                if ($depth === 0) {
                    return $position;
                }
            }
            $position++;
        }

        return $length;
    }

    /**
     * Returns the index after a regular expression literal, its class brackets respected.
     */
    private function jsSkipRegex(string $source, int $index): int
    {
        $length = strlen($source);
        $position = $index + 1;
        $inClass = false;
        while ($position < $length) {
            $char = $source[$position];
            if ($char === '\\') {
                $position += 2;
                continue;
            }
            if ($char === '[') {
                $inClass = true;
            } elseif ($char === ']') {
                $inClass = false;
            } elseif ($char === '/' && !$inClass) {
                return $position + 1;
            } elseif ($char === "\n") {
                return $position;
            }
            $position++;
        }

        return $length;
    }

    /**
     * An element a script gives both a `title` and a tooltip by property or `setAttribute`.
     *
     * The element is known by the name it is written through, and the two writes count only
     * within SAME_ELEMENT_WINDOW lines of each other, so one short name reused across a
     * module's functions does not pair two unrelated elements.
     *
     * @return list<string>
     */
    private function jsPropertyPairs(string $source, string $label): array
    {
        $writes = [self::TITLE => [], self::HELP => []];
        $patterns = [
            self::TITLE => '/([A-Za-z_$][\w$]*)\s*(?:\.title\s*=(?!=)|\.setAttribute\(\s*["\']title["\'])/',
            self::HELP => '/([A-Za-z_$][\w$]*)\s*(?:\.dataset\.tooltip\s*=(?!=)|\.setAttribute\(\s*["\']data-tooltip["\'])/',
        ];
        foreach ($patterns as $kind => $pattern) {
            if (preg_match_all($pattern, $source, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === 0) {
                continue;
            }
            foreach ($matches as $match) {
                $writes[$kind][] = [$match[1][0], substr_count($source, "\n", 0, $match[0][1]) + 1];
            }
        }

        $violations = [];
        foreach ($writes[self::TITLE] as [$name, $titleLine]) {
            foreach ($writes[self::HELP] as [$other, $helpLine]) {
                if ($name === $other && abs($titleLine - $helpLine) <= self::SAME_ELEMENT_WINDOW) {
                    $violations[] = sprintf(
                        '%s:%d `%s` gets a title here and a tooltip at line %d',
                        $label,
                        $titleLine,
                        $name,
                        $helpLine,
                    );
                }
            }
        }

        return $violations;
    }

    /**
     * PHP code with its comments dropped, so prose about an attribute is not the attribute.
     */
    private static function withoutComments(string $code): string
    {
        $prefixed = !str_starts_with(ltrim($code), '<?php');
        $out = '';
        foreach (token_get_all($prefixed ? '<?php ' . $code : $code) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true)) {
                continue;
            }
            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }

    /**
     * The file with each PHP block replaced by a numbered marker that keeps its line breaks.
     *
     * @return array{0: string, 1: list<string>, 2: list<int>} the masked text, each block's
     *         code and the line each block starts on
     */
    private function maskPhp(string $source): array
    {
        $masked = '';
        $blocks = [];
        $lines = [];
        $current = null;
        $breaks = 0;
        $line = 1;
        foreach (token_get_all($source) as $token) {
            $id = is_array($token) ? $token[0] : null;
            $text = is_array($token) ? $token[1] : $token;
            if ($id === T_INLINE_HTML) {
                $masked .= $text;
                $line += substr_count($text, "\n");
                continue;
            }
            if ($id === T_OPEN_TAG || $id === T_OPEN_TAG_WITH_ECHO) {
                $current = '';
                $lines[] = $line;
                $breaks = substr_count($text, "\n");
                continue;
            }
            if ($id === T_CLOSE_TAG) {
                $blocks[] = (string) $current;
                $breaks += substr_count((string) $current . $text, "\n");
                $masked .= "\x01" . (count($blocks) - 1) . "\x02" . str_repeat("\n", $breaks);
                $line += $breaks;
                $current = null;
                continue;
            }
            $current .= $text;
        }
        if ($current !== null) {
            $blocks[] = $current;
            $masked .= "\x01" . (count($blocks) - 1) . "\x02";
        }

        return [$masked, $blocks, $lines];
    }
}
