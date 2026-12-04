<?php

declare(strict_types=1);

namespace App\Library\Exclusions;

use App\Config\Cli\RunOptions;
use App\Config\Model\Library;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;

/**
 * Immutable snapshot of the include and exclude rules for one file-discovery run.
 *
 * The six config filter lists are constant for a whole search, and turning a pattern
 * string into its final regex form is pure, so {@see fromRunOptions()} does both once. The
 * per-file hot path, {@see accepts()}, then runs only the compiled checks.
 *
 * Two rule sets meet here and they are not the same kind of thing:
 *
 *  - the six `include_*` and `exclude_*` lists are per-run task options, typed by whoever
 *    launched this run and gone when it ends;
 *  - the {@see ScanExclusionPolicy}'s Tier A is standing library policy from
 *    Settings → Scanning, and applies to every discovery this install performs.
 *
 * Tier A is checked first, with the hidden-files skip, because both answer whether this is
 * a file the app deals with at all, which comes before any per-run narrowing.
 */
final class FileFilter
{
    /**
     * The letters PHP accepts after a regex's closing delimiter.
     *
     * This is what tells `/tv/i`, a regex matching "tv" case-insensitively, from
     * `/media/tv`, a Unix directory. The two are the same shape and only the trailing run
     * distinguishes them: `t` is not a modifier, so the second is a literal, and `i` is, so
     * the first is handed to PCRE. It is kept in step with PHP's own list.
     */
    private const string REGEX_MODIFIERS = 'imsxADSUXJun';

    /** The flags of the four filter lists, for the message a user reads. */
    public const string OPTION_INCLUDE_PATH = 'include-paths';
    public const string OPTION_EXCLUDE_PATH = 'exclude-paths';
    public const string OPTION_INCLUDE_FILENAME = 'include-filenames';
    public const string OPTION_EXCLUDE_FILENAME = 'exclude-filenames';

    /** The dot names below a library root that the hidden-files toggle hides. */
    private readonly HiddenPathRule $hiddenPaths;

    /**
     * @param array<array-key, true> $includeExtensions Extensions to require (empty = allow all).
     * @param array<array-key, true> $excludeExtensions Extensions to reject.
     * @param list<string> $includeNames Compiled regex patterns; basename must match one (empty = allow all).
     * @param list<string> $excludeNames Compiled regex patterns; basename matching any is rejected.
     * @param list<string> $includePaths Compiled regex patterns; full path must match one (empty = allow all).
     * @param list<string> $excludePaths Compiled regex patterns; full path matching any is rejected.
     * @param bool $skipHidden Reject what {@see HiddenPathRule} hides.
     * @param ScanExclusionPolicy $exclusions Standing Tier-A library policy (see the class docblock).
     * @param iterable<Library> $libraries The roots the hidden-files rule judges a path below.
     */
    private function __construct(
        private readonly array               $includeExtensions,
        private readonly array               $excludeExtensions,
        private readonly array               $includeNames,
        private readonly array               $excludeNames,
        private readonly array               $includePaths,
        private readonly array               $excludePaths,
        private readonly bool                $skipHidden,
        private readonly ScanExclusionPolicy $exclusions,
        iterable                             $libraries,
    ) {
        $this->hiddenPaths = new HiddenPathRule($libraries);
    }

    /**
     * Build the filter for a search by reading the run's six filter lists once and
     * pre-compiling every pattern.
     *
     * @param iterable<Library> $libraries the libraries and work folders, whose roots the
     *        hidden-files rule judges a path below
     */
    public static function fromRunOptions(
        RunOptions           $runOptions,
        ?ScanExclusionPolicy $exclusions = null,
        ?LoggerInterface     $logger = null,
        iterable             $libraries = [],
    ): self {
        return new self(
            self::buildExtSet($runOptions->getIncludeExtensions()),
            self::buildExtSet($runOptions->getExcludeExtensions()),
            self::compilePatterns($runOptions->getIncludeFilenames(), self::OPTION_INCLUDE_FILENAME, $logger),
            self::compilePatterns($runOptions->getExcludeFilenames(), self::OPTION_EXCLUDE_FILENAME, $logger),
            self::compilePatterns($runOptions->getIncludePaths(), self::OPTION_INCLUDE_PATH, $logger),
            self::compilePatterns($runOptions->getExcludePaths(), self::OPTION_EXCLUDE_PATH, $logger),
            $runOptions->isSkipHidden(),
            $exclusions ?? ScanExclusionPolicy::none(),
            $libraries,
        );
    }

    /**
     * PCRE's complaint about a pattern that is written as a delimited regex and will not
     * compile as one, or `null` when there is nothing wrong with it, which includes
     * every pattern that is simply a literal.
     *
     * It is the one authority on whether a filter pattern is usable.
     * {@see compilePatterns()} asks it so a bad pattern degrades to a literal instead of
     * matching nothing, and {@see \App\Tasks\Execution\Support\TaskOptionApplier} asks it
     * so the launch is refused with the reason first. Two answers to this question would
     * mean a run rejected for a pattern the filter would have accepted, or worse.
     */
    public static function regexError(string $pattern): ?string
    {
        if (!self::looksLikeRegex($pattern)) {
            return null;
        }

        // The reason lives only in the warning text: on a pattern PCRE refuses to compile,
        // preg_last_error_msg() says "Internal error". It is handled here rather than read
        // back from error_get_last(), which a task worker's own error handler can consume
        // before this sees it.
        $reason = '';
        set_error_handler(static function (int $level, string $message) use (&$reason): bool {
            $reason = $message;
            return true;
        });
        // No try/finally: preg_match() reports a bad pattern by returning false, it does
        // not throw, and the handler above cannot either.
        $valid = @preg_match($pattern, '') !== false;
        restore_error_handler();

        if ($valid) {
            return null;
        }

        // "preg_match(): Unknown modifier 't'" becomes "Unknown modifier 't'". The
        // function name is noise to whoever typed the pattern, and the diagnosis is the
        // answer.
        $reason = trim((string) preg_replace('/^\w+\(\):\s*/', '', $reason));

        return $reason !== '' ? $reason : 'the pattern could not be compiled';
    }

    /**
     * The spelling to suggest to someone whose pattern will not compile, which is the same
     * pattern read as plain text.
     *
     * Dropping the closing delimiter is what a trailing-slash path needs, turning
     * `/media/tv/` back into `/media/tv`. For anything else the opening delimiter is what
     * makes it regex-shaped, and dropping that leaves a substring that still matches the
     * paths the user was aiming at.
     */
    public static function literalSpellingOf(string $pattern): string
    {
        if ($pattern !== '' && str_ends_with($pattern, $pattern[0])) {
            return substr($pattern, 0, -1);
        }

        return substr($pattern, 1);
    }

    /**
     * Decides whether a discovered file passes every configured rule, cheapest check
     * first, with extension set membership before regex evaluation.
     */
    public function accepts(string $fullPath): bool
    {
        if ($this->skipHidden && $this->hiddenPaths->hidesFile($fullPath)) {
            return false;
        }

        // Standing policy before per-run narrowing: a Tier-A file is not a file this app
        // deals with. isIgnored() returns on an array-empty test when nothing is
        // configured, which is the state of every install that never opened the setting.
        if ($this->exclusions->isIgnored($fullPath)) {
            return false;
        }

        $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
        if ($this->includeExtensions !== [] && !isset($this->includeExtensions[$ext])) {
            return false;
        }
        if (isset($this->excludeExtensions[$ext])) {
            return false;
        }

        $filename = pathinfo($fullPath, PATHINFO_BASENAME);
        if ($this->includeNames !== [] && !self::matchesAny($this->includeNames, $filename)) {
            return false;
        }
        if (self::matchesAny($this->excludeNames, $filename)) {
            return false;
        }

        if ($this->includePaths !== [] && !self::matchesAny($this->includePaths, $fullPath)) {
            return false;
        }
        if (self::matchesAny($this->excludePaths, $fullPath)) {
            return false;
        }

        return true;
    }

    /** Whether the hidden-files toggle hides this file, which is asked of a file no other rule judges. */
    public function hidesFile(string $path): bool
    {
        return $this->skipHidden && $this->hiddenPaths->hidesFile($path);
    }

    /**
     * Whether the hidden-files toggle hides this directory and everything below it, which
     * lets the walk refuse the descent rather than drop each file.
     */
    public function hidesDirectory(string $directory): bool
    {
        return $this->skipHidden && $this->hiddenPaths->hidesDirectory($directory);
    }

    /** Whether this directory is a trash, temp, or transcode folder a person chose, which the walk never reads. */
    public function isAppFolder(string $directory): bool
    {
        return $this->exclusions->isAppFolder($directory);
    }

    /**
     * Builds a hash set of the configured extensions for O(1) membership tests.
     *
     * The values are used as configured, against the lowercased file extension. Extension
     * case-folding is the caller's config concern.
     *
     * @param array<array-key, string> $exts
     * @return array<array-key, true>
     */
    private static function buildExtSet(array $exts): array
    {
        $set = [];
        foreach ($exts as $ext) {
            $set[$ext] = true;
        }
        return $set;
    }

    /**
     * Turns raw pattern strings into ready-to-run regex strings once. A pattern that looks
     * like a delimited regex, such as `/…/`, `#…#` or `/…/i`, is kept as it is, and
     * anything else is treated as a literal and escaped. Empty patterns are dropped so the
     * hot path never has to test for them.
     *
     * A pattern PCRE will not compile becomes a literal rather than something that matches
     * nothing. `/media/tv/` is regex-shaped, PCRE reads `tv/` as modifiers and refuses it,
     * and {@see matchesAny()}, which suppresses the warning because the pattern is user
     * input, then answers `false` for every file there is. As an exclude rule that excludes
     * nothing, and as an include rule it filters out the entire run. Read literally it
     * means what its author meant, and the warning below says so once per run rather than
     * once per file.
     *
     * @param array<array-key, string> $patterns
     * @param string $option The `--…` spelling this list came from, for the warning.
     * @return list<string>
     */
    private static function compilePatterns(array $patterns, string $option, ?LoggerInterface $logger): array
    {
        $compiled = [];
        foreach ($patterns as $pattern) {
            if ($pattern === '') {
                continue;
            }

            $error = self::regexError($pattern);
            if ($error !== null) {
                $logger?->warning(
                    $option . " pattern '" . $pattern . "' is not a valid regex (" . $error
                    . '); matching it literally instead. Write '
                    . self::literalSpellingOf($pattern) . ' to say so explicitly.',
                    LogCategory::forClass(self::class),
                );
            }

            if ($error !== null || !self::looksLikeRegex($pattern)) {
                $pattern = '/' . preg_quote($pattern, '/') . '/';
            }

            $compiled[] = $pattern;
        }
        return $compiled;
    }

    /**
     * Whether this pattern is written as a delimited regex. This is a question of shape
     * only, and whether PCRE will accept it is {@see regexError()}'s.
     *
     * Three rules, each of which keeps an ordinary string out:
     *
     *  - The first character must be a legal PCRE delimiter. Without this, `sames` is a
     *    regex delimited by `s`, which PCRE refuses outright with "Delimiter must not be
     *    alphanumeric", so an exclude list holding an ordinary word that starts and ends
     *    with the same letter matches nothing at all.
     *  - That delimiter must occur again later, which is what closes it.
     *  - Whatever follows the last one must be modifier letters ({@see REGEX_MODIFIERS}).
     *    `/tv/i` passes and `/media/tv` does not, which matters because that spelling is
     *    what a user is told to write when the trailing slash was the problem.
     *
     * The residual ambiguity is a single-letter path segment that is also a modifier
     * letter: `/media/x` is read as the regex `/media/` with the `x` flag rather than as
     * the literal text. It is inherent to a field that accepts either spelling, it errs
     * toward matching more rather than nothing, and `media/x`, with no leading delimiter,
     * is the literal reading for anyone who needs it.
     */
    private static function looksLikeRegex(string $pattern): bool
    {
        if (strlen($pattern) <= 2) {
            return false;
        }

        $delimiter = $pattern[0];
        if (ctype_alnum($delimiter) || ctype_space($delimiter) || $delimiter === '\\') {
            return false;
        }

        $lastPosition = strrpos($pattern, $delimiter);
        if ($lastPosition === false || $lastPosition === 0) {
            return false;
        }

        $trailing = substr($pattern, $lastPosition + 1);

        return $trailing === '' || strspn($trailing, self::REGEX_MODIFIERS) === strlen($trailing);
    }

    /**
     * @param list<string> $compiledPatterns
     */
    private static function matchesAny(array $compiledPatterns, string $subject): bool
    {
        foreach ($compiledPatterns as $pattern) {
            // Suppress warnings from a user-supplied pattern but evaluate normally.
            if (@preg_match($pattern, $subject)) {
                return true;
            }
        }
        return false;
    }
}
