<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Web\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class ResponseTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempFile;

    protected function setUp(): void
    {
        $this->tempFile = $this->createTemporaryDirectory('response') . '/response.bin';
        $bytes = implode('', array_map(static fn(int $i): string => chr($i), range(0, 99)));
        file_put_contents($this->tempFile, $bytes);
    }

    public function testServeFileSupportsSuffixByteRanges(): void
    {
        $response = Response::serveFile($this->tempFile, 'video/mp4', 0, 'bytes=-10');

        $this->assertSame(206, $response->getStatusCode());
        $this->assertSame('bytes 90-99/100', $response->getHeaders()['Content-Range'] ?? null);
        $this->assertSame('10', $response->getHeaders()['Content-Length'] ?? null);
    }

    public function testServeFileReturns416ForUnsatisfiableRanges(): void
    {
        $response = Response::serveFile($this->tempFile, 'video/mp4', 0, 'bytes=999-1200');

        $this->assertSame(416, $response->getStatusCode());
        $this->assertSame('bytes */100', $response->getHeaders()['Content-Range'] ?? null);
        $this->assertSame('0', $response->getHeaders()['Content-Length'] ?? null);
    }

    public function testServeFileIgnoresMalformedRangesAndServesWholeFile(): void
    {
        $response = Response::serveFile($this->tempFile, 'video/mp4', 0, 'bytes=abc-def');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertArrayNotHasKey('Content-Range', $response->getHeaders());
        $this->assertSame('100', $response->getHeaders()['Content-Length'] ?? null);
    }

    /**
     * Range support is not a per-caller boolean filled with "is this video?".
     * Audio streamed as a plain 200 with no `Accept-Ranges` and the browser had
     * no way to ask for a byte offset. Content type must not enter into it.
     *
     * @return array<string, array{0: string}>
     */
    public static function fullFileContentTypes(): array
    {
        return [
            'mp3'    => ['audio/mpeg'],
            'flac'   => ['audio/flac'],
            'video'  => ['video/mp4'],
            'binary' => ['application/octet-stream'],
        ];
    }

    #[DataProvider('fullFileContentTypes')]
    public function testServeFileAdvertisesRangesForEveryWholeFileResponse(string $contentType): void
    {
        $response = Response::serveFile($this->tempFile, $contentType);

        $this->assertSame('bytes', $response->getHeaders()['Accept-Ranges'] ?? null);
        $this->assertSame('100', $response->getHeaders()['Content-Length'] ?? null);
    }

    #[DataProvider('fullFileContentTypes')]
    public function testServeFileHonorsAByteRangeForEveryWholeFileResponse(string $contentType): void
    {
        $response = Response::serveFile($this->tempFile, $contentType, 0, 'bytes=40-59');

        $this->assertSame(206, $response->getStatusCode());
        $this->assertSame('bytes 40-59/100', $response->getHeaders()['Content-Range'] ?? null);
        $this->assertSame('20', $response->getHeaders()['Content-Length'] ?? null);
    }

    /**
     * A truncated preview deliberately does not advertise ranges: its
     * Content-Length describes the excerpt, not the resource, so a client that
     * then asked for `bytes=N-` would be answering to a different file length.
     */
    public function testServeFileWithdrawsRangeSupportFromATruncatedPreview(): void
    {
        $response = Response::serveFile($this->tempFile, 'text/plain', 20, 'bytes=40-59');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertArrayNotHasKey('Accept-Ranges', $response->getHeaders());
        $this->assertArrayNotHasKey('Content-Range', $response->getHeaders());
        $this->assertSame('20', $response->getHeaders()['Content-Length'] ?? null);
    }

    public function testServeFileStreamsOnlyTheRequestedRange(): void
    {
        $body = $this->capture(Response::serveFile($this->tempFile, 'audio/flac', 0, 'bytes=10-14'));

        $this->assertSame(implode('', array_map(static fn(int $i): string => chr($i), range(10, 14))), $body);
    }

    public function testServeFileCapsAPreviewToItsLimit(): void
    {
        $body = $this->capture(Response::serveFile($this->tempFile, 'text/plain', 12));

        $this->assertSame(12, strlen($body));
    }

    /**
     * Runs a streaming response and returns everything it wrote.
     *
     * Two buffer levels, not one: the stream callback calls ob_flush() after
     * every chunk, which pushes the bytes OUT of the innermost buffer. A single
     * ob_start() would therefore be emptied by the very code under test and
     * hand back "".
     */
    private function capture(Response $response): string
    {
        ob_start();
        ob_start();
        $response->send();
        ob_end_flush();

        return (string) ob_get_clean();
    }

    /** The work a response runs once sent survives the headers the kernel adds on the way out. */
    public function testAddingAHeaderKeepsTheWorkForAfterTheResponseIsSent(): void
    {
        $ran = [];
        $response = Response::json(['ok' => true])
            ->afterSend(static function () use (&$ran): void {
                $ran[] = 'first';
            })
            ->afterSend(static function () use (&$ran): void {
                $ran[] = 'second';
            })
            ->withHeader('X-Trace', 'abc');

        foreach ($response->afterSendWork() as $work) {
            $work();
        }

        self::assertSame(['first', 'second'], $ran);
        self::assertSame([], Response::json(['ok' => true])->afterSendWork());
    }
}
