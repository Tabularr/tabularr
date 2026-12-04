<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\MediaProcessing\Pipeline\Services\Mp4TrackDefaults;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class Mp4TrackDefaultsTest extends TestCase
{
    // Replacing the subtitle noun changes refusal wording without changing the refusal outcome.
    /** @return iterable<string, array{string,list<array{kind:string,default:?bool}>,bool}> */
    public static function cases(): iterable
    {
        yield 'sole audio off' => ['mp4', [['kind' => 'audio', 'default' => false]], true];
        yield 'm4v' => ['m4v', [['kind' => 'audio', 'default' => false]], true];
        yield 'uppercase extension' => ['MP4', [['kind' => 'audio', 'default' => false]], true];
        yield 'all audio off' => ['mp4', [['kind' => 'audio', 'default' => false], ['kind' => 'audio', 'default' => false]], true];
        yield 'alternate default' => ['mp4', [['kind' => 'audio', 'default' => false], ['kind' => 'audio', 'default' => true]], false];
        yield 'another kind does not count' => ['mp4', [['kind' => 'video', 'default' => true], ['kind' => 'audio', 'default' => false]], true];
        yield 'video off' => ['mp4', [['kind' => 'video', 'default' => false]], true];
        yield 'subtitle off' => ['mp4', [['kind' => 'text', 'default' => false]], true];
        yield 'unknown remains unknown' => ['mp4', [['kind' => 'video', 'default' => null], ['kind' => 'audio', 'default' => true]], false];
        yield 'unknown alternate requires verification' => ['mp4', [['kind' => 'audio', 'default' => false], ['kind' => 'audio', 'default' => null]], false];
        yield 'no subtitles' => ['mp4', [['kind' => 'audio', 'default' => true]], false];
        yield 'mkv supports no default' => ['mkv', [['kind' => 'audio', 'default' => false]], false];
    }

    /** @param list<array{kind:string,default:?bool}> $streams */
    #[DataProvider('cases')]
    public function testUnrepresentableDefaultsAreRefused(string $container, array $streams, bool $refused): void
    {
        self::assertSame($refused, Mp4TrackDefaults::refusalReason($container, $streams) !== null);
    }
}
