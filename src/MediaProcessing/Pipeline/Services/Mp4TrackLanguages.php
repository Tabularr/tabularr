<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Formats\VideoContainers;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;

/**
 * Keeps the track languages of a copy from another container into an MP4, and of every copy into
 * a MOV.
 *
 * An MP4 holds three letters, and FFmpeg writes any other form as no language. A Matroska file can
 * hold two letters or a whole tag, so each such language is set again. A MOV holds a language
 * only by the code of QuickTime's own table, as {@see MovTrackLimits::languageCode()} gives it, and
 * FFmpeg writes any other code as no language, so a copy into a MOV sets each language FFmpeg
 * reads by another code, such as the `deu` that another program can write into a MOV, by the
 * table's code. A language the table does not hold, such as the `fil` another program can write,
 * has no code to set, so a copy into a MOV that keeps such a track refuses with
 * {@see MovLanguageRefusal}, naming the language, unless the command sets that track's language
 * itself, and the file is skipped rather than written with the language lost.
 */
class Mp4TrackLanguages
{
    public function __construct(
        private readonly LanguageUtils $languages,
        private readonly FfprobeClient $ffprobe,
    ) {}

    /**
     * The command with the language of each copied track set that FFmpeg would lose. A language
     * the command sets itself still wins, because FFmpeg takes the last value of a tag.
     *
     * @return Result<CommandLine>
     */
    public function prepare(CommandLine $command, string $sourcePath, string $outputContainer): Result
    {
        $mov = VideoContainers::has(VideoContainers::QUICKTIME_LANGUAGES, $outputContainer);
        if (!$mov && (!in_array(strtolower($outputContainer), ['mp4', 'm4v'], true) || Mp4TrackTitles::concerns($sourcePath))) {
            return Result::successWithObject($command);
        }
        $streams = $this->ffprobe->streamData($sourcePath, true);
        if ($streams->isFailure()) {
            return Result::commandFailure('The tracks could not be read')->withCause($streams);
        }
        $outputs = FfmpegStreamMap::outputs($command, $streams->getValue());
        if ($mov) {
            $lost = $this->lostLanguage($command, $streams->getValue(), $outputs);
            if ($lost !== null) {
                return self::refusal($lost);
            }
        }
        $languages = [];
        foreach ($streams->getValue() as $stream) {
            $index = Cast::toIntOrNull($stream['index'] ?? null);
            $language = Cast::toString(is_array($stream['tags'] ?? null) ? $stream['tags']['language'] ?? '' : '');
            if ($index === null || $language === '' || strtolower($language) === 'und') {
                continue;
            }
            if ($mov) {
                $code = MovTrackLimits::languageCode($language, $outputContainer, $this->languages);
                if ($code !== null && $code !== strtolower($language)) {
                    $languages[$index] = $code;
                }
                continue;
            }
            if (preg_match('/^[a-z]{3}$/', $language) !== 1) {
                $languages[$index] = $this->languages->mp4Code($language);
            }
        }

        $arguments = [];
        foreach ($languages === [] ? [] : $outputs as $output => $index) {
            if ($index !== null && isset($languages[$index])) {
                array_push($arguments, '-metadata:s:' . $output, 'language=' . $languages[$index]);
            }
        }

        return Result::successWithObject(FfmpegStreamMap::withOutputOptions($command, $arguments));
    }

    /**
     * The refusal {@see prepare()} gives a copy into a MOV, asked before anything is written, which a
     * dry run asks so it says that the real run would skip the file and why. The command is built
     * from the source's tracks as FFprobe reports them, and each chapter text track is left out of it,
     * as the copy leaves it out, so the source is read once. A copy into another container is not
     * read and loses no language, and a command that cannot be built fails as the real run fails.
     *
     * @param \Closure(list<array<string, mixed>>): Result<CommandLine> $command the copy's command, built from the source's tracks
     * @return Result<null>
     */
    public function checkBeforeTheCopy(string $sourcePath, string $outputContainer, \Closure $command): Result
    {
        if (!VideoContainers::has(VideoContainers::QUICKTIME_LANGUAGES, $outputContainer)) {
            return Result::success();
        }
        $streams = $this->ffprobe->streamData($sourcePath, true);
        if ($streams->isFailure()) {
            return Result::commandFailure('The tracks could not be read')->withCause($streams);
        }
        $built = $command($streams->getValue());
        if ($built->isFailure()) {
            return $built;
        }
        $built = $built->getValue();
        $argv = $built->argv();
        $chapters = [];
        foreach ($streams->getValue() as $stream) {
            $index = Cast::toIntOrNull($stream['index'] ?? null);
            if ($index !== null && Mp4ChapterStreams::isChapterText($stream)) {
                array_push($chapters, '-map', '-0:' . $index . '?');
            }
        }
        // The chapter text maps come after the command's own, before its output, as Mp4ChapterStreams puts them.
        $copy = $built->withoutArguments()->withAll([...array_slice($argv, 1, -1), ...$chapters, $argv[count($argv) - 1]]);
        $lost = $this->lostLanguage($copy, $streams->getValue(), FfmpegStreamMap::outputs($copy, $streams->getValue()));

        return $lost === null ? Result::success() : self::refusal($lost);
    }

    /**
     * The refusal {@see prepare()} gives a copy into a MOV, for a writer that knows the language of
     * each track it writes without reading the source again, such as the subtitle track rewrite from
     * the tracks it planned. A track with no language, or with `und`, loses nothing, and a copy into
     * another container is refused nothing.
     *
     * @param list<string> $languages The language of each track the copy writes.
     * @return Result<null>
     */
    public function checkTheLanguages(string $outputContainer, array $languages): Result
    {
        if (!VideoContainers::has(VideoContainers::QUICKTIME_LANGUAGES, $outputContainer)) {
            return Result::success();
        }
        foreach ($languages as $language) {
            $lost = $this->unheld($language);
            if ($lost !== null) {
                return self::refusal($lost);
            }
        }

        return Result::success();
    }

    /**
     * The refusal of a copy into a MOV that would lose `$lost`, a language named as
     * {@see MovTrackLimits::unheld()} names it, at Info, because the file is skipped on purpose.
     *
     * @return Result<never>
     */
    private static function refusal(string $lost): Result
    {
        return Result::invalidArgumentFailure(MovLanguageRefusal::sentence($lost), LogLevel::Info, MovLanguageRefusal::NotHeld);
    }

    /** The language as "the language Zulu" or "the language code \"fil\"" when QuickTime's table does not hold it, or null. */
    private function unheld(string $language): ?string
    {
        return MovTrackLimits::unheld('mov', [['kind' => 'audio', 'language' => $language]], $this->languages);
    }

    /**
     * The language, as "the language Zulu" or "the language code \"fil\"", of the first track the
     * copy keeps that QuickTime's table does not hold and whose language the command does not set
     * itself, or null when the copy loses none.
     *
     * @param list<array<string, mixed>> $streams
     * @param list<?int> $outputs
     */
    private function lostLanguage(CommandLine $command, array $streams, array $outputs): ?string
    {
        $set = [];
        $argv = $command->argv();
        foreach ($argv as $position => $argument) {
            if (preg_match('/^-metadata:s:(\d+)$/', $argument, $match) === 1 && str_starts_with($argv[$position + 1] ?? '', 'language=')) {
                $set[(int) $match[1]] = true;
            }
        }
        $byIndex = [];
        foreach ($streams as $stream) {
            $index = Cast::toIntOrNull($stream['index'] ?? null);
            if ($index !== null) {
                $byIndex[$index] = Cast::toString(is_array($stream['tags'] ?? null) ? $stream['tags']['language'] ?? '' : '');
            }
        }
        foreach ($outputs as $output => $index) {
            if ($index === null || isset($set[$output])) {
                continue;
            }
            $lost = $this->unheld($byIndex[$index] ?? '');
            if ($lost !== null) {
                return $lost;
            }
        }

        return null;
    }
}
