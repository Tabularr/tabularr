<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Files\OutputTempPathProvider;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Conversion\Mp4VideoEnd;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\Streaming\Mp4VideoFrames;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * An {@see Mp4VideoEnd} that counts the frames of the test's own files and reads of mkvmerge what the
 * test says. A source that is no real MP4 is not checked, so most tests need none of its arguments.
 */
final class Mp4VideoEndFactory extends TestCase
{
    /** @param array<string, array<array-key, mixed>> $identified mkvmerge's identification by path */
    public static function reading(array $identified = [], ?CommandRunner $runner = null, ?OutputTempPathProvider $temps = null, ?SpyLogger $logger = null): Mp4VideoEnd
    {
        $mkvMerge = self::createStub(MkvMergeProvider::class);
        $mkvMerge->method('readFresh')->willReturnCallback(static fn(string $path): Result => isset($identified[$path])
            ? Result::successWithArray($identified[$path])
            : Result::commandFailure('Not read in this test'));
        $logger ??= new SpyLogger();

        return new Mp4VideoEnd(
            new Mp4VideoFrames(),
            $mkvMerge,
            $runner ?? self::createStub(CommandRunner::class),
            ToolPaths::offPath(),
            $temps ?? self::createStub(OutputTempPathProvider::class),
            new ResultHandler($logger),
            $logger,
        );
    }

    /**
     * mkvmerge's identification of an MKV with these video tracks and the other types after them.
     *
     * @param list<array{?int, int}> $videos the frames, or null for no count, and the first time in nanoseconds of each video
     * @param array<string, mixed> $properties further properties of every video
     * @param list<string> $others
     * @return array<string, mixed>
     */
    public static function mkv(array $videos, array $properties = [], array $others = ['audio', 'subtitles']): array
    {
        $tracks = [];
        foreach ($videos as [$frames, $start]) {
            $tracks[] = ['id' => count($tracks), 'type' => 'video', 'properties' => [...$frames === null ? [] : ['tag_number_of_frames' => (string) $frames], 'minimum_timestamp' => $start, ...$properties]];
        }
        foreach ($others as $type) {
            $tracks[] = ['id' => count($tracks), 'type' => $type, 'properties' => []];
        }

        return ['container' => ['type' => 'Matroska'], 'tracks' => $tracks];
    }
}
