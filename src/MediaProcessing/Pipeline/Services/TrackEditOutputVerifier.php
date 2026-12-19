<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;

/** Verifies retained stream kinds and known defaults before a track edit is installed. */
class TrackEditOutputVerifier
{
    public function __construct(
        private readonly FfprobeClient $ffprobe,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The stream indexes of a file's cover pictures. MediaInfo lists no track for one, so a plan
     * never names it, and ffmpeg drops what nothing maps.
     *
     * @return Result<list<int>>
     */
    public function attachedPictures(string $path): Result
    {
        $probe = $this->ffprobe->streamData($path, true)->log($this->resultHandler, __METHOD__);
        if ($probe->isFailure()) {
            return $probe;
        }
        $indexes = [];
        foreach ($probe->getValue() as $stream) {
            if (FfmpegStreamMap::isCover($stream)) {
                $indexes[] = Cast::toInt($stream['index'] ?? -1, -1);
            }
        }
        /** @var Result<list<int>> $result */
        $result = Result::successWithArray(array_values(array_filter($indexes, static fn(int $index): bool => $index >= 0)));
        return $result;
    }

    /**
     * Cover art is no track of a plan, so it is left out of the comparison.
     *
     * @param list<array{kind:string,default:?bool}> $expected
     * @return Result<null>
     */
    public function verify(string $path, array $expected): Result
    {
        $probe = $this->ffprobe->streamData($path, true)->log($this->resultHandler, __METHOD__);
        if ($probe->isFailure()) {
            return $probe;
        }
        $streams = array_values(array_filter($probe->getValue(), static fn(array $stream): bool => in_array(
            $stream['codec_type'] ?? null,
            ['video', 'audio', 'subtitle'],
            true,
        ) && !FfmpegStreamMap::isCover($stream)));
        if (count($streams) !== count($expected)) {
            return Result::invalidMetadataFailure('Track edit output does not contain the planned stream inventory.');
        }
        foreach ($expected as $index => $stream) {
            $actual = $streams[$index];
            $kind = $stream['kind'] === 'text' ? 'subtitle' : $stream['kind'];
            if (($actual['codec_type'] ?? null) !== $kind) {
                return Result::invalidMetadataFailure('Track edit output stream order does not match the plan.');
            }
            if ($stream['default'] === null) {
                continue;
            }
            $disposition = $actual['disposition'] ?? null;
            $default = is_array($disposition) ? ($disposition['default'] ?? null) : null;
            if ($default !== ($stream['default'] ? 1 : 0)) {
                return Result::invalidMetadataFailure(sprintf(
                    NameMark::fromStars('Track edit output stream %d did not retain the requested *Default* flag; the original is preserved.'),
                    $index,
                ));
            }
        }
        return Result::success();
    }
}
