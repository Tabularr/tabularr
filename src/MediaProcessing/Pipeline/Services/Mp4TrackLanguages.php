<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;

/**
 * Keeps the track languages of a copy from another container into an MP4.
 *
 * An MP4 holds three letters, and FFmpeg writes any other form as no language. A Matroska file can
 * hold two letters or a whole tag, so each such language is set again.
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
        if (!in_array(strtolower($outputContainer), ['mp4', 'm4v'], true) || Mp4TrackTitles::concerns($sourcePath)) {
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
            if ($index === null || $language === '' || preg_match('/^[a-z]{3}$/', $language) === 1) {
                continue;
            }
            $languages[$index] = $this->languages->mp4Code($language);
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
