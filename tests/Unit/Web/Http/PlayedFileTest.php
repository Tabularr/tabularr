<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Core\Platform\HostPlatform;
use App\Web\Http\PlayedFile;
use App\Web\Http\Request;
use App\Web\Http\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

#[CoversClass(PlayedFile::class)]
final class PlayedFileTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int SIZE = 9000000;

    private string $dir;
    private string $video;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('played-file');
        $this->video = $this->dir . '/movie.mp4';
        file_put_contents($this->video, str_repeat('0123456789', self::SIZE / 10));
    }

    /**
     * A video element asks for the file from a byte to its end, and goes on from where an answer
     * stopped, so the parts put together are the file.
     */
    public function testAPlayerOnWindowsGetsTheFileInPartsThatHoldItOpenForNoPlaying(): void
    {
        $got = '';
        $ranges = [];
        while (strlen($got) < self::SIZE) {
            $response = $this->serve(HostPlatform::Windows, 'bytes=' . strlen($got) . '-');
            self::assertSame(206, $response->getStatusCode());
            self::assertNull($response->fileHandoff(), 'The web server would hold the file while the player reads.');
            $moved = $this->dir . '/moved.mp4';
            self::assertTrue(rename($this->video, $moved), 'Nothing holds the file once the answer is made.');
            rename($moved, $this->video);
            $ranges[] = $response->getHeaders()['Content-Range'];
            self::assertSame((string) strlen($response->getBody()), $response->getHeaders()['Content-Length']);
            $got .= $response->getBody();
        }

        self::assertSame(['bytes 0-4194303/9000000', 'bytes 4194304-8388607/9000000', 'bytes 8388608-8999999/9000000'], $ranges);
        self::assertSame(hash_file('xxh128', $this->video), hash('xxh128', $got));
    }

    public function testAShortRangeIsAnsweredWhole(): void
    {
        $response = $this->serve(HostPlatform::Windows, 'bytes=10-19');

        self::assertSame(['bytes 10-19/9000000', '0123456789'], [$response->getHeaders()['Content-Range'], $response->getBody()]);
    }

    public function testARangePastTheEndIsRefusedAsBefore(): void
    {
        self::assertSame(416, $this->serve(HostPlatform::Windows, 'bytes=9000000-')->getStatusCode());
    }

    /** A browser that resumes a download takes the answer for the rest of the file. */
    #[DataProvider('wholeRanges')]
    public function testEveryOtherAnswerHoldsTheWholeRange(HostPlatform $host, ?string $range, string $play, string $length): void
    {
        $response = $this->serve($host, $range, $play);

        self::assertSame($length, $response->getHeaders()['Content-Length']);
        self::assertSame('', $response->getBody(), 'The file is streamed and not read into memory.');
    }

    /** @return iterable<string, array{HostPlatform, ?string, string, string}> */
    public static function wholeRanges(): iterable
    {
        yield 'a download on Windows' => [HostPlatform::Windows, 'bytes=1000000-', '', '8000000'];
        yield 'a player that names no range' => [HostPlatform::Windows, null, '1', '9000000'];
        yield 'a player on Linux' => [HostPlatform::Linux, 'bytes=0-', '1', '9000000'];
        yield 'a player on a Mac' => [HostPlatform::MacOs, 'bytes=0-', '1', '9000000'];
    }

    private function serve(HostPlatform $host, ?string $range, string $play = '1'): Response
    {
        return new PlayedFile($host)->serve(new Request('GET', '/', $play === '' ? [] : ['play' => $play], $range === null ? [] : ['range' => $range]), $this->video, 'video/mp4');
    }
}
