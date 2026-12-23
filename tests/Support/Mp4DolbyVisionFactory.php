<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\LostDolbyVisionRecords;
use App\MediaProcessing\Pipeline\Services\MovCopyFinisher;
use App\MediaProcessing\Pipeline\Services\Mp4ChapterStreams;
use App\MediaProcessing\Pipeline\Services\Mp4DolbyVision;
use App\MediaProcessing\Pipeline\Services\Mp4StreamCopy;
use App\MediaProcessing\Pipeline\Services\Mp4TrackLanguages;
use App\MediaProcessing\Pipeline\Services\Mp4TrackTitles;
use PHPUnit\Framework\TestCase;

/** Supplies the keeper of the Dolby Vision record for a source whose streams a test names. */
final class Mp4DolbyVisionFactory extends TestCase
{
    /** The streams of a file whose video is Dolby Vision profile 8.1, as FFprobe reports them. */
    public const array DOLBY_VISION_STREAMS = [
        ['index' => 0, 'codec_type' => 'video', 'side_data_list' => [['side_data_type' => 'DOVI configuration record', 'dv_profile' => 8]]],
        ['index' => 1, 'codec_type' => 'audio'],
    ];

    /**
     * @param list<array<string, mixed>> $streams
     * @param array<string, string> $tags the tags of the file itself
     */
    public static function reading(array $streams = [], array $tags = [], LostDolbyVisionRecords $lost = new LostDolbyVisionRecords()): Mp4DolbyVision
    {
        $probe = self::createStub(FfprobeClient::class);
        $probe->method('container')->willReturn(Result::successWithArray(['streams' => $streams, 'title' => '', 'tags' => $tags]));

        return new Mp4DolbyVision($probe, self::createStub(ResultHandler::class), $lost);
    }

    /** A stream copy that keeps the record of a Dolby Vision source and leaves the rest of each command as it is. */
    public static function streamCopy(): Mp4StreamCopy
    {
        $unchanged = static fn(CommandLine $command): Result => Result::successWithObject($command);
        $chapters = self::createStub(Mp4ChapterStreams::class);
        $chapters->method('prepare')->willReturnCallback($unchanged);
        $titles = self::createStub(Mp4TrackTitles::class);
        $titles->method('prepare')->willReturnCallback($unchanged);
        $languages = self::createStub(Mp4TrackLanguages::class);
        $languages->method('prepare')->willReturnCallback($unchanged);

        return new Mp4StreamCopy(
            $chapters,
            $titles,
            $languages,
            self::reading(self::DOLBY_VISION_STREAMS),
            self::finisher(),
        );
    }

    /** A finisher that finds nothing to put into a copy. */
    public static function finisher(): MovCopyFinisher
    {
        $finisher = self::createStub(MovCopyFinisher::class);
        $finisher->method('finish')->willReturn(Result::success());

        return $finisher;
    }
}
