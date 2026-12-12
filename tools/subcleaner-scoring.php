<?php

declare(strict_types=1);

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\StringUtils;
use App\Core\Utils\SubtitleLanguageFromName;
use App\MediaProcessing\Subtitles\Cleaning\CueTextCorrector;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleAdDetector;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexCleaner;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexKind;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexProfile;
use App\MediaProcessing\Subtitles\Parsing\AssParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SrtParsingRule;
use App\MediaProcessing\Subtitles\Parsing\SubtitleFileReader;
use App\MediaProcessing\Subtitles\Parsing\SubtitleLineFactory;
use App\MediaProcessing\Subtitles\Parsing\SubtitleParser;
use App\MediaProcessing\Subtitles\Parsing\VttParsingRule;
use App\MediaProcessing\Subtitles\SubtitleCleanerFileData;
use App\MediaProcessing\Subtitles\SubtitleCleanerLineData;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLine;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;

/**
 * What the SubCleaner ad profile does to a line, and which pattern decided it.
 *
 * The verdict comes from the app's own {@see SubtitleRegexCleaner} and
 * {@see SubtitleAdDetector}, so it is the verdict a run would reach rather than a
 * re-implementation of one. The attribution beside it, naming the section and the key,
 * is this tool's own reading of the same patterns, and {@see judge()} checks the two
 * agree on the total before it reports either.
 *
 * `tools/subcleaner-score.php` is the command. `SubcleanerScoringTest` is the test.
 */
final class SubcleanerScoring
{
    /**
     * The kinds the scorer reports, in the order it applies them.
     *
     * @var list<SubtitleRegexKind>
     */
    private const array KINDS = [
        SubtitleRegexKind::Purge,
        SubtitleRegexKind::Warning,
        SubtitleRegexKind::AlwaysWarn,
        SubtitleRegexKind::Whitelist,
    ];

    /** A PURGE_REGEX hit is worth this, matching SubtitleRegexCleaner. */
    private const int PURGE_POINTS = 3;

    /** A WARNING_REGEX hit is worth this. */
    private const int WARNING_POINTS = 1;

    /**
     * The extensions `SubtitleParser` has a reader for.
     *
     * @var list<string>
     */
    private const array READABLE_EXTENSIONS = ['srt', 'ass', 'vtt'];

    private function __construct(
        private readonly SubtitleRegexProfile $profile,
    ) {}

    /**
     * Reads a profile through the app's own loader, so a hand-edited file is read the way
     * the app will read it. `META` is settings rather than patterns, and the loader leaves it out.
     */
    public static function fromProfile(string $profilePath): self
    {
        $profile = SubtitleRegexProfile::fromFile($profilePath);
        if ($profile->isFailure()) {
            throw new RuntimeException($profile->getMessage());
        }

        return new self($profile->getValue());
    }

    /**
     * How many patterns the profile holds, by kind, for the report header.
     *
     * @return array<string, int>
     */
    public function patternCounts(): array
    {
        $counts = [];
        foreach (self::KINDS as $kind) {
            $counts[$kind->value] = count($this->profile->patterns($kind));
        }

        return $counts;
    }

    /**
     * Judges a run of cues together, so the neighbor rule and the opening grace apply as
     * they do in a real subtitle. The text corrections the options enable run first, as they
     * do in the cleaner.
     *
     * @param list<array{text: string, start: float, end: float}> $cues
     * @return list<array{
     *     number: int,
     *     text: string,
     *     start: float,
     *     score: int,
     *     verdict: string,
     *     attribution: array<string, array<string, list<string>>>,
     *     disagreement: string|null,
     * }>
     */
    public function judge(array $cues, string $extension, SubtitleCleaningOptions $options): array
    {
        $file = new SubtitleFile('/scoring/input.' . $extension, new SubtitleCleanerFileData());

        $lines = [];
        foreach ($cues as $index => $cue) {
            $line = new SubtitleLine(new SubtitleCleanerLineData());
            $line->setText($cue['text']);
            $line->setStartTime($cue['start']);
            $line->setEndTime($cue['end']);
            $line->setIndex($index + 1);
            $line->setOriginalIndex($index + 1);
            $lines[] = $line;
        }

        $file->setLines($lines);
        $file->setOriginalLines($lines);

        // The cleaner corrects the text before it scores it, so the patterns read the same text here.
        (new CueTextCorrector(self::silentLogger()))->correctFile($file, $options->corrections);

        $scored = (new SubtitleRegexCleaner())->runRegexCleaner($file, $this->profile, $options);
        if ($scored->isFailure()) {
            throw new RuntimeException('The scorer refused the input: ' . $scored->getMessage());
        }

        (new SubtitleAdDetector())->detect($file, $options);

        $deleted = [];
        foreach ($file->getCleanerData()->getPurgeLines() as $line) {
            $deleted[spl_object_id($line)] = true;
        }
        $warned = [];
        foreach ($file->getCleanerData()->getWarnLines() as $line) {
            $warned[spl_object_id($line)] = true;
        }
        $alwaysWarned = [];
        foreach ($file->getCleanerData()->getAlwaysWarnLines() as $line) {
            $alwaysWarned[spl_object_id($line)] = true;
        }
        $whitelisted = [];
        foreach ($file->getCleanerData()->getWhitelistLines() as $line) {
            $whitelisted[spl_object_id($line)] = true;
        }

        $report = [];
        foreach ($lines as $index => $line) {
            $id = spl_object_id($line);
            $score = $line->getCleanerData()->getRegexMatches();
            $attribution = $this->attribute($line->getText(), $extension, $options->disabledRegexCategories);

            $grace = $index === 0 && ($line->getStartTime() ?? 0.0) < $options->openingGraceSeconds ? 1 : 0;
            $expected = $grace
                + self::PURGE_POINTS * count($attribution['PURGE_REGEX'])
                + self::WARNING_POINTS * count($attribution['WARNING_REGEX']);
            $expected = $expected === 0 ? -1 : $expected;

            $report[] = [
                'number'       => $index + 1,
                'text'         => $line->getText(),
                'start'        => $line->getStartTime() ?? 0.0,
                'score'        => $score,
                'verdict'      => match (true) {
                    isset($whitelisted[$id])  => 'allow',
                    isset($deleted[$id])      => 'DELETE',
                    isset($warned[$id])       => 'warn',
                    isset($alwaysWarned[$id]) => 'warn',
                    default                   => 'ok',
                },
                'attribution'  => $attribution,
                'disagreement' => $expected === $score
                    ? null
                    : 'the attribution below adds up to ' . $expected . ', the scorer says ' . $score,
            ];
        }

        return $report;
    }

    /**
     * Which pattern matched what, by section.
     *
     * The text preparation mirrors `SubtitleRegexCleaner::applyRegex()`, which is private.
     * {@see judge()} compares the total this produces against the real score rather than
     * trusting the copy.
     *
     * A key of a categorized section is named with its section, as
     * `PURGE_REGEX_NAMES.regex4`, because two categories may use the same key.
     *
     * @param list<string> $disabledSections the categories the options turn off
     * @return array<string, array<string, list<string>>> kind, then matched text, then
     *                                                    the keys that matched it
     */
    private function attribute(string $text, string $extension, array $disabledSections): array
    {
        $joined = str_replace("-\n", '-', $text);
        $prepared = implode(' ', explode("\n", $joined));
        if ($extension === 'ass') {
            $prepared = (string) preg_replace('/\{.+?}/m', '', $prepared);
        }

        $attribution = [];
        foreach (self::KINDS as $kind) {
            $attribution[$kind->value] = [];
        }
        foreach ($this->profile->categories as $category) {
            if (in_array($category->section, $disabledSections, true)) {
                continue;
            }
            $prefix = $category->section === $category->kind->value ? '' : $category->section . '.';
            foreach ($category->patterns as $key => $pattern) {
                preg_match_all($pattern, $prepared, $matches);
                foreach ($matches[0] as $match) {
                    if ($match === '') {
                        continue;
                    }
                    $normalized = mb_strtolower($match);
                    $attribution[$category->kind->value][$normalized][] = $prefix . $key;
                }
            }
        }

        return $attribution;
    }

    /**
     * The cues of a real subtitle, read with the app's reader and parser.
     *
     * @return list<array{text: string, start: float, end: float}>
     */
    public static function readSubtitle(string $path): array
    {
        $logger = self::silentLogger();
        $normalizer = new SubtitleTextNormalizer($logger);
        $reader = new SubtitleFileReader($logger, $normalizer);
        $lineFactory = new SubtitleLineFactory();
        $strings = new StringUtils($logger);
        $srt = new SrtParsingRule($logger, $lineFactory, $strings);
        $resultHandler = new ResultHandler($logger);
        $parser = new SubtitleParser(
            $resultHandler,
            $reader,
            $srt,
            new AssParsingRule($lineFactory, $strings),
            new VttParsingRule($srt, $resultHandler),
        );

        $file = new SubtitleFile($path, new SubtitleCleanerFileData());

        $read = $reader->readFile($file);
        if ($read->isFailure()) {
            throw new RuntimeException('Could not read ' . $path . ': ' . $read->getMessage());
        }

        $parsed = $parser->parseFile($file);
        if ($parsed->isFailure()) {
            throw new RuntimeException('Could not parse ' . $path . ': ' . $parsed->getMessage());
        }

        $cues = [];
        foreach ($file->getLines() as $line) {
            $cues[] = [
                'text'  => $line->getText(),
                'start' => $line->getStartTime() ?? 0.0,
                'end'   => $line->getEndTime() ?? 0.0,
            ];
        }

        return $cues;
    }

    /**
     * The cues of a report worth printing. That is every cue whose verdict is not `ok`, and
     * with `$edges` the first and last `$edges` cues of the file whatever their verdict,
     * which is where an ad the patterns miss usually sits.
     *
     * @template T of array{verdict: string}
     * @param list<T> $report
     * @return list<T>
     */
    public static function shown(array $report, bool $all, int $edges): array
    {
        $count = count($report);
        $shown = [];
        foreach ($report as $index => $line) {
            $atEdge = $index < $edges || $index >= $count - $edges;
            if ($all || $atEdge || $line['verdict'] !== 'ok') {
                $shown[] = $line;
            }
        }

        return $shown;
    }

    /**
     * The subtitles under a folder and its subfolders that the cleaner reads, sorted by path.
     *
     * A file the parser has no reader for is skipped, as is a `._` file, which is macOS
     * metadata that carries the name of the subtitle beside it.
     *
     * @return array{subtitles: list<string>, skipped: list<string>}
     */
    public static function subtitlesIn(string $folder): array
    {
        if (!is_dir($folder)) {
            throw new RuntimeException('No folder at ' . $folder);
        }

        $subtitles = [];
        $skipped = [];
        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $entry) {
            if (!$entry instanceof SplFileInfo || !$entry->isFile()) {
                continue;
            }
            $readable = in_array(strtolower($entry->getExtension()), self::READABLE_EXTENSIONS, true)
                && !str_starts_with($entry->getFilename(), '._');
            if ($readable) {
                $subtitles[] = $entry->getPathname();
            } else {
                $skipped[] = $entry->getPathname();
            }
        }
        sort($subtitles);
        sort($skipped);

        return ['subtitles' => $subtitles, 'skipped' => $skipped];
    }

    /** The language the gate would read from a file name, or null when the name is silent. */
    public static function languageOf(string $baseName): ?string
    {
        return (new SubtitleLanguageFromName(new LanguageUtils(), new LanguageMatcher(new LanguageUtils())))->resolve($baseName);
    }

    /** The display name for a language code. */
    public static function languageName(string $iso2): string
    {
        return (new SubtitleLanguageFromName(new LanguageUtils(), new LanguageMatcher(new LanguageUtils())))->displayName($iso2);
    }

    /**
     * A logger that says nothing. The tool reports for itself, and the reader and parser
     * log at debug and verbose about files the user handed over deliberately.
     */
    private static function silentLogger(): LoggerInterface
    {
        return new class implements LoggerInterface {
            #[\Override]
            public function echo(string|array $message): void {}

            #[\Override]
            public function debug(string|array $message, ?string $category = null, ?string $origin = null): void {}

            #[\Override]
            public function verbose(string|array $message, ?string $category = null, ?string $origin = null): void {}

            #[\Override]
            public function info(string|array $message, ?string $category = null, ?string $origin = null): void {}

            #[\Override]
            public function notice(string|array $message, ?string $category = null, ?string $origin = null): void {}

            #[\Override]
            public function warning(string|array $message, ?string $category = null, ?string $origin = null): void {}

            #[\Override]
            public function error(string|array $message, ?string $category = null, ?string $origin = null): void {}

            #[\Override]
            public function log(
                LogLevel     $level,
                string|array $message,
                ?string      $category = null,
                ?string      $origin = null,
                ?string      $subtype = null,
                ?\App\Core\Logging\EventChain $chain = null,
            ): void {}

            #[\Override]
            public function logThrowable(Throwable $e, bool $logToMain = true): void {}

            #[\Override]
            public function detail(string $message, ?string $category = null): void {}
        };
    }
}
