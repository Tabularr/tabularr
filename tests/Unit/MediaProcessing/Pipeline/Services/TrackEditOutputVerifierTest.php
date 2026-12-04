<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Pipeline\Services\TrackEditOutputVerifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TrackEditOutputVerifierTest extends TestCase
{
    /** @return iterable<string, array{list<array{kind:string,default:?bool}>,list<array<string,mixed>>,bool}> */
    public static function cases(): iterable
    {
        $expected = [['kind' => 'video', 'default' => null], ['kind' => 'audio', 'default' => false], ['kind' => 'audio', 'default' => true], ['kind' => 'text', 'default' => true]];
        $streams = [
            ['codec_type' => 'video'],
            ['codec_type' => 'audio', 'disposition' => ['default' => 0]],
            ['codec_type' => 'audio', 'disposition' => ['default' => 1]],
            ['codec_type' => 'subtitle', 'disposition' => ['default' => 1]],
        ];
        yield 'matching output' => [$expected, $streams, true];
        yield 'chapter data stream' => [$expected, [...$streams, ['codec_type' => 'data']], true];
        yield 'chapter before tracks' => [$expected, [['codec_type' => 'data'], ...$streams], true];
        yield 'wrong kind with unknown flag' => [[['kind' => 'video', 'default' => null]], [['codec_type' => 'audio']], false];
        $mismatch = $streams;
        $mismatch[1]['disposition']['default'] = 1;
        yield 'mp4 reenabled default' => [$expected, $mismatch, false];
        $mismatch = $streams;
        unset($mismatch[2]['disposition']);
        yield 'missing disposition is not off' => [$expected, $mismatch, false];
        $mismatch[2]['disposition'] = ['default' => 0];
        yield 'lost default on' => [$expected, $mismatch, false];
        yield 'missing stream' => [$expected, array_slice($streams, 0, 3), false];
        yield 'wrong stream order' => [$expected, [$streams[1], $streams[0], $streams[2], $streams[3]], false];
        yield 'empty probe' => [$expected, [], false];
    }

    /**
     * @param list<array{kind:string,default:?bool}> $expected
     * @param list<array<string,mixed>> $streams
     */
    #[DataProvider('cases')]
    public function testOutputMustMatchThePlan(array $expected, array $streams, bool $success): void
    {
        $probe = self::createMock(FfprobeClient::class);
        $probe->expects(self::once())->method('streamData')->with('/temp/movie.mp4', true)->willReturn(Result::successWithArray($streams));
        $verifier = new TrackEditOutputVerifier($probe, new ResultHandler(self::createStub(LoggerInterface::class)));
        self::assertSame($success, $verifier->verify('/temp/movie.mp4', $expected)->isSuccess());
    }

    public function testProbeFailureIsReturned(): void
    {
        $probe = self::createStub(FfprobeClient::class);
        $failure = Result::commandFailure('ffprobe unavailable');
        $probe->method('streamData')->willReturn($failure);
        $verifier = new TrackEditOutputVerifier($probe, new ResultHandler(self::createStub(LoggerInterface::class)));
        self::assertSame($failure, $verifier->verify('/temp/movie.mp4', [['kind' => 'audio', 'default' => false]]));
    }
}
