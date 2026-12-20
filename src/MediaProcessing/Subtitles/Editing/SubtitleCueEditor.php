<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Editing;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Subtitles\Cleaning\CleanCueIdentity;
use App\MediaProcessing\Subtitles\Cues\EditedCue;
use App\MediaProcessing\Subtitles\Cues\WebVttCueText;
use App\MediaProcessing\Subtitles\Formatting\SubtitleFormatter;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\LegacyEncoding;
use App\MediaProcessing\Subtitles\Parsing\SubtitleParser;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitleLayout;
use App\MediaProcessing\Subtitles\SubtitleLine;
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
 * of a WebVTT cue. {@see CueFile} writes those three formats and leaves every line the person did not
 * change as it was. An SRT file is written again whole, because its cues are numbered, and a cue's
 * time and text change only where the person changed them. A cue the person left with no text is
 * left out, because it would show nothing and break the cue after it.
 */
final readonly class SubtitleCueEditor
{
    public function __construct(
        private SubtitleParser $parser,
        private SubtitleTextNormalizer $normalizer,
        private SubtitleFormatter $formatter,
        private TaskRunFileFactory $fileFactory,
        private ResultHandler $resultHandler,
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
            $hasText = trim($cue->text) !== '';
            if ($hasText || ($source !== null && trim($source->text) === '')) {
                $kept[] = $cue;
                $showsText = $showsText || $hasText;
            }
        }
        if (!$showsText) {
            return Result::unexpectedValueFailure('Saving would leave ' . LogText::name($name) . ' with no cue.')->withCategory(LogChannel::SUBTITLE_PLAN);
        }
        $format = self::formatOf($name);
        $layout = SubtitleLayout::of($text);
        $bytes = $format === null
            ? $this->writtenSrt($text, $name, $kept)
            : Result::successWithString($layout->encoded(CueFile::of($this->lines($text, $name), $format, $layout->lineEnding)->with($kept, $format)));
        if ($bytes->isFailure()) {
            return $bytes;
        }

        return Result::successWithArray(['bytes' => $bytes->getValue(), 'changed' => true], 'Subtitle cues written.', LogLevel::Debug)
            ->withCategory(LogChannel::SUBTITLE_PLAN);
    }

    /**
     * An SRT file written again with the kept cues, numbered from 1.
     *
     * @param list<EditedCue> $ordered
     * @return Result<string>
     */
    private function writtenSrt(string $text, string $name, array $ordered): Result
    {
        $read = $this->read($text, $name);
        if ($read->isFailure()) {
            return $read;
        }
        $file = $read->getValue();
        $keyed = self::keyed($file->getLines());
        usort($ordered, static fn(EditedCue $a, EditedCue $b): int => $a->startMs <=> $b->startMs);
        $first = reset($keyed);
        if ($first === false) {
            return Result::parsingFailure('The subtitle holds no cue: ' . LogText::name($name));
        }
        $lines = [];
        $previous = $first;
        foreach ($ordered as $cue) {
            $source = $cue->from === '' ? $previous : ($keyed[$cue->from] ?? null);
            if ($source === null) {
                return self::changedSince($name);
            }
            if (trim($cue->text) === '') {
                continue;
            }
            $lines[] = self::written($source, $cue, $cue->from === '');
            $previous = $source;
        }
        foreach ($lines as $index => $line) {
            $line->setIndex($index + 1);
        }
        $file->setLines($lines);
        $formatted = $this->formatter->formatToTarget($file)->log($this->resultHandler, __METHOD__);
        if ($formatted->isFailure()) {
            return $formatted;
        }

        return Result::successWithString(SubtitleLayout::of($text)->bytesFor($file->getContents()));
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

    /** How the format of a file of this name keeps its cues' own lines, or null for SRT, which is written again whole. */
    private static function formatOf(string $name): ?CueFileFormat
    {
        return match (SubtitleFormat::fromExtension(pathinfo($name, PATHINFO_EXTENSION))) {
            SubtitleFormat::WebVtt => new WebVttCueFormat(),
            SubtitleFormat::Ass, SubtitleFormat::Ssa => new EventCueFormat(),
            default => null,
        };
    }

    /**
     * The cues of the subtitle by their keys, in the file's order.
     *
     * @return Result<array<string, CueFileCue>>
     */
    private function cuesOf(string $text, string $name): Result
    {
        $format = self::formatOf($name);
        if ($format === null) {
            $read = $this->read($text, $name);
            if ($read->isFailure()) {
                return $read;
            }
            $cues = [];
            foreach (self::keyed($read->getValue()->getLines()) as $key => $line) {
                $cues[$key] = new CueFileCue(self::milliseconds($line->getStartTime()), self::milliseconds($line->getEndTime()), $line->getText(), [], 0, 0, 0);
            }

            return Result::successWithArray($cues);
        }
        $decoded = $this->normalizer->normalizeWithReasons($text, $name);
        if (!$decoded->encodingIsSure) {
            return Result::parsingFailure(LegacyEncoding::UNSURE);
        }
        $cues = CueFile::of($this->lines($text, $name), $format, "\n")->cues();

        return count($cues) > SettingsRegistry::SUBTITLE_MAX_CUES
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

    /** @return Result<SubtitleFile> */
    private function read(string $text, string $name): Result
    {
        if (!self::canEdit(pathinfo($name, PATHINFO_EXTENSION))) {
            return Result::invalidFileExtensionFailure('The subtitle must be an SRT, ASS, SSA, or WebVTT file.');
        }
        $normalization = $this->normalizer->normalizeWithReasons($text, $name);
        if (!$normalization->encodingIsSure) {
            return Result::parsingFailure(LegacyEncoding::UNSURE);
        }
        $file = $this->fileFactory->createSubtitleFile($name);
        $file->setContents($normalization->text);
        $parsed = $this->parser->parseFile($file)->log($this->resultHandler, __METHOD__);
        if ($parsed->isFailure()) {
            return $parsed;
        }

        return Result::successWithObject($file);
    }

    /**
     * The cues by their keys, which add `#2` and on to a second cue with the same identity.
     *
     * @param array<SubtitleLine> $lines
     * @return array<string, SubtitleLine>
     */
    private static function keyed(array $lines): array
    {
        $keyed = [];
        $seen = [];
        foreach ($lines as $line) {
            $identity = CleanCueIdentity::forLine($line);
            $seen[$identity] = ($seen[$identity] ?? 0) + 1;
            $keyed[$seen[$identity] === 1 ? $identity : $identity . '#' . $seen[$identity]] = $line;
        }

        return $keyed;
    }

    /**
     * Whether the person's list differs from the cues the file holds.
     *
     * @param array<string, CueFileCue> $cues
     * @param list<EditedCue> $edited
     */
    private static function changes(array $cues, array $edited): bool
    {
        if (count($edited) !== count($cues)) {
            return true;
        }
        $index = 0;
        foreach ($cues as $key => $source) {
            $cue = $edited[$index++];
            if ($cue->from !== (string) $key || $cue->startMs !== $source->startMs || $cue->endMs !== $source->endMs || $cue->text !== $source->text) {
                return true;
            }
        }

        return false;
    }

    /** A copy of the source cue with the person's times and text, where they differ from the source's. */
    private static function written(SubtitleLine $source, EditedCue $cue, bool $inserted): SubtitleLine
    {
        $line = clone $source;
        if ($inserted || $cue->startMs !== self::milliseconds($source->getStartTime())) {
            $line->setStartTime($cue->startMs / 1000);
        }
        if ($inserted || $cue->endMs !== self::milliseconds($source->getEndTime())) {
            $line->setEndTime($cue->endMs / 1000);
        }
        if ($inserted || $cue->text !== $source->getText()) {
            $line->setText($cue->text);
        }

        return $line;
    }

    private static function milliseconds(?float $seconds): int
    {
        return (int) round(($seconds ?? 0.0) * 1000);
    }
}
