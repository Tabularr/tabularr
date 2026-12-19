<?php

declare(strict_types=1);

namespace Site\Content;

/**
 * The text a `*UI Name*` may name: every whole string the app's code shows, and every name
 * in `AppNames`.
 *
 * It reads the string literals and markup of `src/` and the string literals of
 * `web/assets/js/app/`, because a label, a title or an option is written in a view, a
 * presenter, an enum or a script. The desktop window's own scripts are in `desktop/src/`. A name matches a whole string, so renaming a button
 * leaves its old name matching nothing.
 */
final class UiNames
{
    /** Longer text is a sentence rather than a name. */
    private const int MAX_LENGTH = 60;

    /** @var array<string, array<string, true>> The vocabulary of each repository read, by its path. */
    private static array $sources = [];

    /**
     * @param array<string, true> $names
     * @param list<string>        $filledNames The names the app fills in with a value, such as `Update to {}`.
     */
    private function __construct(
        private readonly array $names,
        private readonly array $filledNames = [],
    ) {}

    /**
     * @param list<string> $names
     */
    public static function of(array $names): self
    {
        $set = [];
        foreach ($names as $name) {
            $set[self::normalize($name)] = true;
        }

        return new self($set);
    }

    /**
     * Reads the repository's sources once per process and adds the names file.
     */
    public static function fromRepository(string $repository, AppNames $appNames): self
    {
        self::$sources[$repository] ??= self::readSources($repository);

        return new self(self::of($appNames->labels())->names + self::$sources[$repository], $appNames->filledNames());
    }

    /** Whether the app shows the name, as a whole string or as a name it fills in with a value. */
    public function has(string $name): bool
    {
        $name = self::normalize($name);
        if (isset($this->names[$name])) {
            return true;
        }
        foreach ($this->filledNames as $filled) {
            if (self::fills($filled, $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the name is a name the app fills in, with a value in each of its slots, as
     * `Update to 0.2.0` fills `Update to {}`.
     *
     * A value holds a digit, as a version, a count, or a task's number does, so `Add Provider`
     * does not fill `Add {}`. A slot at either end may also stay empty, so a page may name a
     * button by its fixed words, as Update to, while a slot between words needs its value.
     */
    public static function fills(string $filled, string $name): bool
    {
        if (!str_contains($filled, UiControls::SLOT)) {
            return false;
        }
        $name  = self::normalize($name);
        $fixed = self::normalize(trim($filled, UiControls::SLOT . ' '));
        if (!str_contains($fixed, UiControls::SLOT) && $name === $fixed) {
            return true;
        }
        $parts = array_map(static fn(string $part): string => preg_quote($part, '/'), explode(UiControls::SLOT, $filled));
        if (preg_match('/^' . implode('(\S.*?)', $parts) . '$/u', $name, $values) !== 1) {
            return false;
        }

        return array_filter(array_slice($values, 1), static fn(string $value): bool => preg_match('/\d/', $value) !== 1) === [];
    }

    /**
     * Folds whitespace and entities, and drops a trailing ellipsis, which a menu item that
     * opens a dialog carries and a page leaves out.
     */
    public static function normalize(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return (string) preg_replace('/\s*(?:…|\.\.\.)$/u', '', $text);
    }

    /**
     * @return array<string, true>
     */
    private static function readSources(string $repository): array
    {
        $names = [];
        foreach (self::files($repository . '/src', 'php') as $file) {
            $source = (string) file_get_contents($file);
            self::addOtherAppPaths($names, $source);
            foreach (token_get_all($source) as $token) {
                if (!is_array($token)) {
                    continue;
                }
                $text = match ($token[0]) {
                    T_CONSTANT_ENCAPSED_STRING => stripcslashes(substr($token[1], 1, -1)),
                    T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML => $token[1],
                    default => null,
                };
                if ($text !== null) {
                    self::addText($names, $text);
                }
            }
        }

        foreach ([...self::files($repository . '/web/assets/js/app', 'js'), ...self::files($repository . '/desktop/src', 'js')] as $file) {
            $source = (string) file_get_contents($file);
            if (preg_match_all('/\'((?:\\\\.|[^\'\\\\\n])*)\'|"((?:\\\\.|[^"\\\\\n])*)"|`((?:\\\\.|[^`\\\\])*)`/', $source, $literals, PREG_SET_ORDER) > 0) {
                foreach ($literals as $literal) {
                    // A script writes a character such as the ellipsis as `…`, which stripcslashes() leaves.
                    $text = (string) preg_replace_callback(
                        '/\\\\u([0-9a-fA-F]{4})/',
                        static fn(array $code): string => mb_chr((int) hexdec($code[1])) ?: '',
                        (string) end($literal),
                    );
                    self::addText($names, stripcslashes($text));
                }
            }
        }

        return $names;
    }

    /**
     * Adds each path a file writes through `SettingsPath::of()`, such as Plex's Settings → Metadata
     * Agents, as the arrows join it, because its steps are separate strings in the source.
     *
     * @param array<string, true> $names
     */
    private static function addOtherAppPaths(array &$names, string $source): void
    {
        if (preg_match_all("~SettingsPath::of\\(((?:\\s*'[^'\\\\]*'\\s*,?)+)\\)~", $source, $calls) === 0) {
            return;
        }
        foreach ($calls[1] as $arguments) {
            preg_match_all("~'([^']*)'~", $arguments, $steps);
            self::addText($names, implode(' → ', $steps[1]));
        }
    }

    /**
     * Adds a string whole, and each run of text between its tags.
     *
     * Inline HTML that follows `?>` can open inside a tag, as in `disabled' ?>>Label</button>`,
     * so its first run also counts without the tag's tail.
     *
     * @param array<string, true> $names
     */
    private static function addText(array &$names, string $text): void
    {
        $runs = preg_split('/<[^>]*>|\$\{[^}]*\}/', $text) ?: [];
        if ($runs !== [] && preg_match('/^[^<]*>(.*)$/s', $runs[0], $tail) === 1) {
            $runs[] = $tail[1];
        }
        // A name the app writes between asterisks for `NameMark::fromStars()` reads as its words.
        $starred = preg_match('/\*\p{Lu}[^*\n]*\*/u', $text) === 1 ? [str_replace('*', '', strip_tags($text))] : [];
        foreach ([strip_tags($text), ...$starred, ...$runs] as $run) {
            $name = self::normalize($run);
            if ($name !== '' && mb_strlen($name) <= self::MAX_LENGTH && preg_match('/\p{L}/u', $name) === 1) {
                $names[$name] = true;
            }
        }
    }

    /**
     * @return list<string>
     */
    private static function files(string $dir, string $extension): array
    {
        if (!is_dir($dir)) {
            return [];
        }

        $files = [];
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile() && $item->getExtension() === $extension) {
                $files[] = $item->getPathname();
            }
        }

        return $files;
    }
}
