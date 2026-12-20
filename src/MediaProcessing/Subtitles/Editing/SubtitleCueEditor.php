<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Editing;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\MediaProcessing\Subtitles\Cleaning\CleanCueIdentity;
use App\MediaProcessing\Subtitles\Cues\EditedCue;
use App\MediaProcessing\Subtitles\Cues\WebVttCueText;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\LegacyEncoding;
use App\MediaProcessing\Subtitles\SubtitleLayout;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;

/**
 * Reads the cues of a subtitle file for the Edit step of Edit Subtitles, and writes the cue list
 * a person left there back into the file's own format. The step and Edit Subtitle Files both read
 * the file through here, so a cue's key means the same cue to both.
 *
 * A cue's key is its {@see CleanCueIdentity}, the start and the text, with `#2`, `#3`, and so on
 * added to the second and later cues that share one, which the file's order makes certain for
 * the same bytes. The text a person edits has each line of the cue on a line of its own, so the
 * `\N` breaks of an ASS or SSA cue become new lines, and the writer turns them back.
 *
 * A written cue starts from a copy of the cue it came from, and a cue the person inserted from the
 * cue before it, which gives it the style, layer, and margins of an ASS or SSA cue or the settings
 * of a WebVTT cue. {@see CueFile} writes the file and leaves every line the person did not
 * change as it was. A cue the person left with no text is left out, because it would show nothing and
 * break the cue after it, while a cue that had none when they opened it stays.
 */
final readonly class SubtitleCueEditor
{
    public function __construct(
        private SubtitleTextNormalizer $normalizer,
    ) {}

    /** Allows the Edit step to edit a subtitle file with this extension. */
    public static function canEdit(string $extension): bool
    {
        return SubtitleFormat::fromExtension(strtolower($extension))->canEdit();
    }

    /**
     * The cues of the subtitle, in the file's order, as the Edit step shows them.
     *
     * @return Result<list<array{key: string, start: int, end: int, text: string}>>
     */
    public function cues(string $text, string $name): Result
    {
        $read = $this->cuesOf($text, $name);
        if ($read->isFailure()) {
            return $read;
        }
        $cues = [];
        foreach ($read->getValue() as $key => $cue) {
            $cues[] = ['key' => (string) $key, 'start' => $cue->startMs, 'end' => $cue->endMs, 'text' => $cue->text];
        }

        return Result::successWithArray($cues, 'Subtitle cues read.', LogLevel::Debug)->withCategory(LogChannel::SUBTITLE_PLAN);
    }

    /**
     * The bytes of the subtitle with the person's cues, in the original's encoding, byte order mark,
     * and line endings, and whether they differ from the cues the file holds.
     *
     * @param list<EditedCue> $edited
     * @return Result<array{bytes: string, changed: bool}>
     */
    public function write(string $text, string $name, array $edited): Result
    {
        $read = $this->cuesOf($text, $name);
        if ($read->isFailure()) {
            return $read;
        }
        $cues = $read->getValue();
        if (!self::changes($cues, $edited)) {
            return Result::successWithArray(['bytes' => $text, 'changed' => false], 'No cue changed.', LogLevel::Debug)->withCategory(LogChannel::SUBTITLE_PLAN);
        }
        if ($cues === []) {
            return Result::parsingFailure('The subtitle holds no cue: ' . LogText::name($name));
        }
        $kept = [];
        $showsText = false;
        foreach ($edited as $cue) {
            $source = $cue->from === '' ? null : ($cues[$cue->from] ?? null);
            if ($source === null && $cue->from !== '') {
                return self::changedSince($name);
            }
            $hasText = mb_trim($cue->text) !== '';
            if ($hasText || ($source !== null && mb_trim($source->text) === '')) {
                $kept[] = $cue;
                $showsText = $showsText || $hasText;
            }
        }
        if (!$showsText) {
            return Result::unexpectedValueFailure('Saving would leave ' . LogText::name($name) . ' with no cue.')->withCategory(LogChannel::SUBTITLE_PLAN);
        }
        $layout = SubtitleLayout::of($text);
        $format = self::formatOf($name);
        $file = CueFile::of($this->lines($text, $name), $format, $layout->lineEnding);
        if ($file === null) {
            return self::unscanned($name);
        }

        return Result::successWithArray(['bytes' => $layout->encoded($file->with($kept, $format)), 'changed' => true], 'Subtitle cues written.', LogLevel::Debug)
            ->withCategory(LogChannel::SUBTITLE_PLAN);
    }

    /**
     * The person's cues on the file's own clock, for a track shown on a clock that starts
     * `$shiftMs` later, as the player shows an MKV whose clock starts far from 0. `$shown` is the
     * track as the Edit step read it and `$onFile` the same track on the file's clock, whose cues
     * pair in their order. A cue keeps the key and the time of its cue on the file's clock where the
     * person left the time, so a format that keeps hundredths moves no such cue, and a time the
     * person gave, or the time of a cue they inserted, takes the shift back, as a time inside the
     * text of a WebVTT cue does. A cue that ends before the video starts was not shown, and it stays.
     *
     * @param list<EditedCue> $edited
     * @return Result<list<EditedCue>>
     */
    public function onFileClock(string $shown, string $onFile, string $name, array $edited, int $shiftMs): Result
    {
        $shownRead = $this->cuesOf($shown, $name);
        if ($shownRead->isFailure()) {
            return $shownRead;
        }
        $fileRead = $this->cuesOf($onFile, $name);
        if ($fileRead->isFailure()) {
            return $fileRead;
        }
        $shownCues = $shownRead->getValue();
        $fileCues = $fileRead->getValue();
        $unseen = count($shownCues) === count($fileCues)
            ? []
            : array_filter($fileCues, static fn(CueFileCue $cue): bool => $cue->endMs > 0 && $cue->endMs - $shiftMs < 5);
        $fileCues = array_diff_key($fileCues, $unseen);
        if (count($shownCues) !== count($fileCues)) {
            return self::changedSince($name);
        }
        $keys = array_combine(array_keys($shownCues), array_keys($fileCues));
        $onFileClock = [];
        foreach ($unseen as $key => $cue) {
            $onFileClock[] = new EditedCue($cue->startMs, $cue->endMs, $cue->text, (string) $key);
        }
        $move = static fn(string $text): string => self::formatOf($name) instanceof WebVttCueFormat
            ? WebVttCueText::withTimes($text, static fn(int $ms): int => $ms + $shiftMs)
            : $text;
        foreach ($edited as $cue) {
            if ($cue->from === '') {
                $onFileClock[] = new EditedCue($cue->startMs + $shiftMs, $cue->endMs + $shiftMs, $move($cue->text));
                continue;
            }
            $key = $keys[$cue->from] ?? null;
            if ($key === null) {
                return self::changedSince($name);
            }
            $shownCue = $shownCues[$cue->from];
            $fileCue = $fileCues[$key];
            $onFileClock[] = new EditedCue(
                $cue->startMs === $shownCue->startMs ? $fileCue->startMs : $cue->startMs + $shiftMs,
                $cue->endMs === $shownCue->endMs ? $fileCue->endMs : $cue->endMs + $shiftMs,
                $cue->text === $shownCue->text ? $fileCue->text : $move($cue->text),
                (string) $key,
            );
        }

        return Result::successWithArray($onFileClock, 'The edited cues are on the file\'s own clock.', LogLevel::Debug)->withCategory(LogChannel::SUBTITLE_PLAN);
    }

    /** @return Result<never> */
    private static function changedSince(string $name): Result
    {
        return Result::unexpectedValueFailure('The cues you edited no longer match ' . LogText::name($name) . ', which changed after you edited it.')
            ->withCategory(LogChannel::SUBTITLE_PLAN);
    }

    /** @return Result<never> */
    private static function unscanned(string $name): Result
    {
        return Result::parsingFailure('Could not scan ' . LogText::name($name) . ' for cues: ' . preg_last_error_msg() . '.');
    }

    /** How the format of a file of this name keeps its cues' own lines. */
    private static function formatOf(string $name): CueFileFormat
    {
        return match (SubtitleFormat::fromExtension(pathinfo($name, PATHINFO_EXTENSION))) {
            SubtitleFormat::WebVtt => new WebVttCueFormat(),
            SubtitleFormat::Ass, SubtitleFormat::Ssa => new EventCueFormat(),
            default => new SrtCueFormat(),
        };
    }

    /**
     * The cues of the subtitle by their keys, in the file's order.
     *
     * @return Result<array<string, CueFileCue>>
     */
    private function cuesOf(string $text, string $name): Result
    {
        if (!self::canEdit(pathinfo($name, PATHINFO_EXTENSION))) {
            return Result::invalidFileExtensionFailure('The subtitle must be an SRT, ASS, SSA, or WebVTT file.');
        }
        $decoded = $this->normalizer->normalizeWithReasons($text, $name);
        if (!$decoded->encodingIsSure) {
            return Result::parsingFailure(LegacyEncoding::UNSURE);
        }
        $format = self::formatOf($name);
        // The arrows are counted before an SRT file is read, because its reader takes a time that
        // grows with them.
        $cues = $format instanceof SrtCueFormat && substr_count($decoded->text, '-->') > SettingsRegistry::SUBTITLE_MAX_CUES
            ? null
            : CueFile::of($this->lines($text, $name), $format, "\n")?->cues() ?? self::unscanned($name);
        if ($cues instanceof Result) {
            return $cues;
        }

        return $cues === null || count($cues) > SettingsRegistry::SUBTITLE_MAX_CUES
            ? Result::parsingFailure('Too many cues in ' . LogText::name($name) . '.')
            : Result::successWithArray($cues);
    }

    /**
     * The file's text in UTF-8 with the line endings it has. A file in a legacy code page is read as
     * the normalizer reads it, whose code page the caller checked.
     */
    private function lines(string $text, string $name): string
    {
        $utf8 = SubtitleLayout::asUtf8($text);

        return mb_check_encoding($utf8, 'UTF-8') ? $utf8 : SubtitleTextNormalizer::legacyToUtf8($utf8, $name)->text;
    }

    /**
     * Whether the person's list differs from the cues the file holds. The order of the list says
     * nothing, because the step sorts the cues of a file that holds them out of order.
     *
     * @param array<string, CueFileCue> $cues
     * @param list<EditedCue> $edited
     */
    private static function changes(array $cues, array $edited): bool
    {
        if (count($edited) !== count($cues) || count(array_unique(array_column($edited, 'from'))) !== count($cues)) {
            return true;
        }
        foreach ($edited as $cue) {
            $source = $cues[$cue->from] ?? null;
            if ($source === null || $cue->startMs !== $source->startMs || $cue->endMs !== $source->endMs || $cue->text !== $source->text) {
                return true;
            }
        }

        return false;
    }
}
