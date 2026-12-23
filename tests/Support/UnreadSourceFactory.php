<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Metadata\Providers\MkvMergeProvider;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\UnreadSource;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** An {@see UnreadSource} that reads what a test says each file holds, and nothing otherwise. */
final class UnreadSourceFactory extends TestCase
{
    /**
     * @param array<string, array<array-key, mixed>> $identified mkvmerge's identification by path
     * @param Result<array{streams: list<array<string, mixed>>, title: string}>|null $probed what ffprobe reads
     * @param Result<never>|null $unread what mkvmerge answers for a path `$identified` does not hold
     */
    public static function reading(array $identified = [], ?Result $probed = null, ?Result $unread = null): UnreadSource
    {
        $mkvMerge = self::createStub(MkvMergeProvider::class);
        $mkvMerge->method('readFresh')->willReturnCallback(static fn(string $path): Result => isset($identified[$path])
            ? Result::successWithArray($identified[$path])
            : $unread ?? Result::commandFailure('Not read in this test'));
        $ffprobe = self::createStub(FfprobeClient::class);
        $ffprobe->method('container')->willReturn($probed ?? Result::commandFailure('Not probed in this test'));

        return new UnreadSource($mkvMerge, $ffprobe, new ResultHandler(new SpyLogger()));
    }
}
