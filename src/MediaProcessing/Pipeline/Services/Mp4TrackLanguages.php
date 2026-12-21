<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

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
 * table's code. A language the table does not hold has no code to set, and is lost.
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
        foreach ($languages === [] ? [] : FfmpegStreamMap::outputs($command, $streams->getValue()) as $output => $index) {
            if ($index !== null && isset($languages[$index])) {
                array_push($arguments, '-metadata:s:' . $output, 'language=' . $languages[$index]);
            }
        }

        return Result::successWithObject(FfmpegStreamMap::withOutputOptions($command, $arguments));
    }
}
