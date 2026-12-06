<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Cleaning;

use App\Core\Logging\LogText;
use App\Core\Models\Result;
use Throwable;

/**
 * The regex profile as the cleaner scores with it: every pattern section in file order,
 * grouped by the {@see SubtitleRegexKind} its name gives.
 */
final readonly class SubtitleRegexProfile
{
    /** The shipped English profile, relative to the application directory. */
    public const string SHIPPED = 'src/MediaProcessing/Subtitles/Cleaning/SubtitleCleanerRegex.php';

    /** Sections that configure the profile rather than hold patterns. */
    private const array SETTING_SECTIONS = ['META'];

    /**
     * @param list<SubtitleRegexCategory> $categories
     * @param list<string> $unknownSections sections neither a kind nor a setting, which score nothing
     */
    public function __construct(
        public array $categories,
        public array $unknownSections = [],
    ) {}

    /**
     * Reads a profile file, a PHP file returning its sections as `SubtitleCleanerRegex.php`
     * does. A file that does not parse, has another shape or holds a pattern that does not compile
     * is a failure rather than a profile that cleans less.
     *
     * @return Result<self>
     */
    public static function fromFile(string $path): Result
    {
        if (!is_file($path)) {
            return Result::fileNotFoundFailure('No regex profile at ' . LogText::path($path) . '.');
        }

        try {
            $sections = require $path;
        } catch (Throwable $error) {
            return Result::parsingFailure('The regex profile ' . LogText::path($path) . ' does not parse: ' . $error->getMessage());
        }

        if (!is_array($sections)) {
            return Result::parsingFailure('The regex profile ' . LogText::path($path) . ' returns no sections.');
        }
        $checked = [];
        foreach ($sections as $section => $patterns) {
            if (!is_string($section) || !is_array($patterns)) {
                return Result::parsingFailure('The regex profile ' . LogText::path($path) . ' holds an entry that is not a named section.');
            }
            foreach ($patterns as $key => $pattern) {
                if (!is_string($key) || !is_string($pattern)) {
                    return Result::parsingFailure('The regex profile section ' . $section . ' holds a value that is not a named string.');
                }
                if (SubtitleRegexKind::ofSection($section) !== null && @preg_match($pattern, '') === false) {
                    return Result::parsingFailure('The regex profile pattern ' . $section . '.' . $key . ' does not compile: ' . preg_last_error_msg() . '.');
                }
                $checked[$section][$key] = $pattern;
            }
            $checked[$section] ??= [];
        }

        return Result::successWithObject(self::fromSections($checked));
    }

    /**
     * The profile of sections already read.
     *
     * @param array<string, array<string, string>> $sections
     */
    public static function fromSections(array $sections): self
    {
        $categories = [];
        $unknown = [];
        foreach ($sections as $section => $patterns) {
            $section = (string) $section;
            $kind = SubtitleRegexKind::ofSection($section);
            if ($kind === null) {
                if (!in_array($section, self::SETTING_SECTIONS, true)) {
                    $unknown[] = $section;
                }
                continue;
            }
            $categories[] = new SubtitleRegexCategory($section, $kind, $patterns);
        }

        return new self($categories, $unknown);
    }

    public function isEmpty(): bool
    {
        return $this->categories === [];
    }

    /**
     * The patterns of one kind, in file order, from every category not turned off.
     *
     * The cleaner counts each distinct match once per kind, so merging the categories scores
     * a line as the single section they were split from did.
     *
     * @param list<string> $disabledSections section names whose patterns are skipped
     * @return list<string>
     */
    public function patterns(SubtitleRegexKind $kind, array $disabledSections = []): array
    {
        $patterns = [];
        foreach ($this->categories as $category) {
            if ($category->kind !== $kind || in_array($category->section, $disabledSections, true)) {
                continue;
            }
            foreach ($category->patterns as $pattern) {
                $patterns[] = $pattern;
            }
        }

        return $patterns;
    }
}
