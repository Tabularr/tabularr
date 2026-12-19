<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Editing;

use App\Core\Logging\LogChannel;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Subtitles\Cleaning\CleanCueIdentity;
use App\MediaProcessing\Subtitles\Cues\EditedCue;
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
 * added to the second and later cues that share one, which the parser's order makes certain for
 * the same bytes. The text a person edits has each line of the cue on a line of its own, so an
 * ASS cue's `\N` breaks become new lines, and the ASS writer turns them back.
 *
 * A written cue starts from a copy of the cue it came from, which keeps an ASS cue's style, layer,
 * and margins, and a cue the person inserted starts from the cue before it. A cue's time and text
 * change only where the person changed them, so a cue nobody touched is written as the format
 * writes it. A cue with no text is left out, because it would show nothing and break the cue
 * after it in an SRT file.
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
        return SubtitleFormat::fromExtension(strtolower($extension))->canClean();
    }

    /**
     * The cues of the subtitle, in the file's order, as the Edit step shows them.
     *
     * @return Result<list<array{key: string, start: int, end: int, text: string}>>
     */
    public function cues(string $text, string $name): Result
    {
        $read = $this->read($text, $name);
        if ($read->isFailure()) {
            return $read;
        }
        $file = $read->getValue();
        $cues = [];
        foreach (self::keyed($file->getLines()) as $key => $line) {
            $cues[] = [
                'key'   => $key,
                'start' => self::milliseconds($line->getStartTime()),
                'end'   => self::milliseconds($line->getEndTime()),
                'text'  => self::editable($file, $line),
            ];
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
        $read = $this->read($text, $name);
        if ($read->isFailure()) {
            return $read;
        }
        $file = $read->getValue();
        $keyed = self::keyed($file->getLines());
        if (!self::changes($file, $keyed, $edited)) {
            return Result::successWithArray(['bytes' => $text, 'changed' => false], 'No cue changed.', LogLevel::Debug)->withCategory(LogChannel::SUBTITLE_PLAN);
        }

        $ordered = $edited;
        usort($ordered, static fn(EditedCue $a, EditedCue $b): int => $a->startMs <=> $b->startMs);
        $first = reset($keyed);
        if ($first === false) {
            return Result::parsingFailure('The subtitle holds no cue: ' . LogText::name($name));
        }
        $lines = [];
        $previous = $first;
        foreach ($ordered as $cue) {
            if (trim($cue->text) === '') {
                continue;
            }
            $source = $cue->from === '' ? $previous : ($keyed[$cue->from] ?? null);
            if ($source === null) {
                return Result::unexpectedValueFailure('The cues you edited no longer match ' . LogText::name($name) . ', which changed after you edited it.')
                    ->withCategory(LogChannel::SUBTITLE_PLAN);
            }
            $lines[] = self::written($file, $source, $cue, $cue->from === '');
            $previous = $source;
        }
        if ($lines === []) {
            return Result::unexpectedValueFailure('Saving would leave ' . LogText::name($name) . ' with no cue.')->withCategory(LogChannel::SUBTITLE_PLAN);
        }
        foreach ($lines as $index => $line) {
            $line->setIndex($index + 1);
        }
        $file->setLines($lines);
        $formatted = $this->formatter->formatToTarget($file)->log($this->resultHandler, __METHOD__);
        if ($formatted->isFailure()) {
            return $formatted;
        }

        return Result::successWithArray(['bytes' => SubtitleLayout::of($text)->bytesFor($file->getContents()), 'changed' => true], 'Subtitle cues written.', LogLevel::Debug)
            ->withCategory(LogChannel::SUBTITLE_PLAN);
    }

    /**
     * The person's cues on the file's own clock, for a track shown on a clock that starts
     * `$shiftMs` later, as the player shows an MKV whose clock starts far from 0. `$shown` is the
     * track as the Edit step read it and `$onFile` the same track on the file's clock, whose cues
     * pair in their order. A cue keeps the key and the time of its cue on the file's clock where the
     * person left the time, so a format that keeps hundredths moves no such cue, and a time the
     * person gave, or the time of a cue they inserted, takes the shift back.
     *
     * @param list<EditedCue> $edited
     * @return Result<list<EditedCue>>
     */
    public function onFileClock(string $shown, string $onFile, string $name, array $edited, int $shiftMs): Result
    {
        $shownRead = $this->read($shown, $name);
        if ($shownRead->isFailure()) {
            return $shownRead;
        }
        $fileRead = $this->read($onFile, $name);
        if ($fileRead->isFailure()) {
            return $fileRead;
        }
        $shownLines = self::keyed($shownRead->getValue()->getLines());
        $fileLines = self::keyed($fileRead->getValue()->getLines());
        if (count($shownLines) !== count($fileLines)) {
            return Result::unexpectedValueFailure('The cues you edited no longer match ' . LogText::name($name) . ', which changed after you edited it.')
                ->withCategory(LogChannel::SUBTITLE_PLAN);
        }
        /** @var array<string, array{string, SubtitleLine, SubtitleLine}> $pairs */
        $pairs = array_combine(array_keys($shownLines), array_map(null, array_keys($fileLines), array_values($shownLines), array_values($fileLines)));
        $onFileClock = [];
        foreach ($edited as $cue) {
            if ($cue->from === '') {
                $onFileClock[] = new EditedCue($cue->startMs + $shiftMs, $cue->endMs + $shiftMs, $cue->text);
                continue;
            }
            $pair = $pairs[$cue->from] ?? null;
            if ($pair === null) {
                return Result::unexpectedValueFailure('The cues you edited no longer match ' . LogText::name($name) . ', which changed after you edited it.')
                    ->withCategory(LogChannel::SUBTITLE_PLAN);
            }
            [$key, $shownLine, $fileLine] = $pair;
            $onFileClock[] = new EditedCue(
                $cue->startMs === self::milliseconds($shownLine->getStartTime()) ? self::milliseconds($fileLine->getStartTime()) : $cue->startMs + $shiftMs,
                $cue->endMs === self::milliseconds($shownLine->getEndTime()) ? self::milliseconds($fileLine->getEndTime()) : $cue->endMs + $shiftMs,
                $cue->text,
                $key,
            );
        }

        return Result::successWithArray($onFileClock, 'The edited cues are on the file\'s own clock.', LogLevel::Debug)->withCategory(LogChannel::SUBTITLE_PLAN);
    }

    /** @return Result<SubtitleFile> */
    private function read(string $text, string $name): Result
    {
        if (!self::canEdit(pathinfo($name, PATHINFO_EXTENSION))) {
            return Result::invalidFileExtensionFailure('The subtitle must be an SRT or ASS file.');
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
     * @param array<string, SubtitleLine> $keyed
     * @param list<EditedCue> $edited
     */
    private static function changes(SubtitleFile $file, array $keyed, array $edited): bool
    {
        if (count($edited) !== count($keyed)) {
            return true;
        }
        $index = 0;
        foreach ($keyed as $key => $line) {
            $cue = $edited[$index++];
            if ($cue->from !== (string) $key
                || $cue->startMs !== self::milliseconds($line->getStartTime())
                || $cue->endMs !== self::milliseconds($line->getEndTime())
                || $cue->text !== self::editable($file, $line)) {
                return true;
            }
        }

        return false;
    }

    /** A copy of the source cue with the person's times and text, where they differ from the source's. */
    private static function written(SubtitleFile $file, SubtitleLine $source, EditedCue $cue, bool $inserted): SubtitleLine
    {
        $line = clone $source;
        if ($inserted || $cue->startMs !== self::milliseconds($source->getStartTime())) {
            $line->setStartTime($cue->startMs / 1000);
        }
        if ($inserted || $cue->endMs !== self::milliseconds($source->getEndTime())) {
            $line->setEndTime($cue->endMs / 1000);
        }
        if ($inserted || $cue->text !== self::editable($file, $source)) {
            $line->setText($cue->text);
        }

        return $line;
    }

    /** The cue's text with each of its lines on a line of its own, as a person edits it. */
    private static function editable(SubtitleFile $file, SubtitleLine $line): string
    {
        return $file->getExtension() === 'ass' ? str_replace(['\N', '\n'], "\n", $line->getText()) : $line->getText();
    }

    private static function milliseconds(?float $seconds): int
    {
        return (int) round(($seconds ?? 0.0) * 1000);
    }
}
