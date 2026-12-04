<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Web\Http\Response;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `Response::send()` and the file-streaming callback. The half of this class that has
 * only ever been reached by production requests.
 *
 * `ResponseByteRangeTest` walks the `Range:` grammar and asserts the headers a range
 * produces; nothing until now had actually *sent* a response. That left the delivery
 * end unheld: whether the status line is written at all, whether a streamed body
 * replaces the string body or is appended to it, whether a preview stops at its limit,
 * and whether a stream longer than one 64 KB chunk survives the loop intact. Each of
 * those is a blank page or a corrupt download rather than an error anyone would see in
 * a log.
 *
 * Nothing here needs a seam and nothing here is process-isolated. The header block
 * `send()` opens with is unreachable under the CLI SAPI, so it is asserted separately in
 * {@see ResponseHeaderGuardTest}, which does need one and pays a fork per case for it.
 * Keeping the split is a measurement, not tidiness: isolating all of these too put
 * `src/Web/{Models,Http,Runtime}`'s mutation run at a 1.4–2.8% timeout ratio, and by the
 * audit doc's trap 1 that makes every score in it unreadable.
 */
final class ResponseSendTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempFile = '';

    /**
     * A streaming response writes the callback's output and its declared status and
     * headers, and nothing else.
     *
     * The `return` after the callback is deliberately NOT claimed here: every public
     * route to a streaming response (`withStream()`, `serveFile()`, and `withHeader()`
     * on either) constructs it with an empty string body, so falling through to
     * `echo $this->body` appends nothing and no test can tell. Recorded as an
     * equivalent mutant rather than chased.
     */
    public function testAStreamingResponseSendsTheStreamAndNothingElse(): void
    {
        $response = Response::withStream(
            static function (): void {
                echo 'STREAM';
            },
            ['Content-Type' => 'video/mp4'],
            206,
        );

        self::assertSame('STREAM', $this->capture($response->send(...)));
        self::assertSame(206, $response->getStatusCode());
        self::assertSame(['Content-Type' => 'video/mp4'], $response->getHeaders());
    }

    /**
     * `withHeader()` rebuilds the instance, so it has to carry the stream across.
     * without that, `serveFile()->withHeader(...)` silently replaces a video with an
     * empty body. The class docblock says so; nothing asserted it through `send()`.
     */
    public function testWithHeaderCarriesTheStreamAndAddsTheHeader(): void
    {
        $response = Response::withStream(static function (): void {
            echo 'STREAM';
        }, ['Content-Type' => 'text/plain'])->withHeader('X-Added', 'yes');

        self::assertSame('STREAM', $this->capture($response->send(...)));
        self::assertSame(['Content-Type' => 'text/plain', 'X-Added' => 'yes'], $response->getHeaders());
    }

    /**
     * A file longer than the 64 KB chunk size, streamed whole. Two things need the
     * extra length: the loop has to run more than once for its continuation
     * conditions to matter at all, and a truncation after the first chunk is the exact
     * shape of a video that plays for a second and stops.
     */
    public function testAWholeFileIsStreamedAcrossSeveralChunks(): void
    {
        $contents = $this->writeTempFile(200_000);

        $response = Response::serveFile($this->tempFile, 'video/mp4');

        self::assertSame('200000', $response->getHeaders()['Content-Length']);
        $this->assertStreamed($contents, $this->capture($response->send(...)));
    }

    /** The window a 206 promises is the window it writes, byte for byte. */
    public function testARangeStreamsExactlyTheBytesItsHeadersName(): void
    {
        $contents = $this->writeTempFile(200_000);

        $response = Response::serveFile($this->tempFile, 'video/mp4', 0, 'bytes=100000-149999');

        self::assertSame(206, $response->getStatusCode());
        self::assertSame('bytes 100000-149999/200000', $response->getHeaders()['Content-Range']);
        self::assertSame('50000', $response->getHeaders()['Content-Length']);
        $this->assertStreamed(substr($contents, 100_000, 50_000), $this->capture($response->send(...)));
    }

    /** An open-ended range runs to the last byte and stops there. */
    public function testAnOpenEndedRangeStreamsToTheEndOfTheFile(): void
    {
        $contents = $this->writeTempFile(70_000);

        $response = Response::serveFile($this->tempFile, 'video/mp4', 0, 'bytes=69000-');

        self::assertSame('bytes 69000-69999/70000', $response->getHeaders()['Content-Range']);
        $this->assertStreamed(substr($contents, 69_000), $this->capture($response->send(...)));
    }

    /**
     * A truncated preview writes exactly its limit. One byte over and the body
     * disagrees with the `Content-Length` the client is reading it against.
     */
    public function testATruncatedPreviewStreamsExactlyItsLimit(): void
    {
        $contents = $this->writeTempFile(200_000);

        $response = Response::serveFile($this->tempFile, 'text/plain', 65_536);

        self::assertSame('65536', $response->getHeaders()['Content-Length']);
        self::assertArrayNotHasKey('Accept-Ranges', $response->getHeaders());
        $this->assertStreamed(substr($contents, 0, 65_536), $this->capture($response->send(...)));
    }

    /** A preview limit above the file's own length caps at the file. */
    public function testAPreviewLimitLargerThanTheFileStreamsTheWholeFile(): void
    {
        $contents = $this->writeTempFile(1_000);

        $response = Response::serveFile($this->tempFile, 'text/plain', 65_536);

        self::assertSame('1000', $response->getHeaders()['Content-Length']);
        $this->assertStreamed($contents, $this->capture($response->send(...)));
    }

    /** A 416 promises zero bytes and must write zero. */
    public function testAnUnsatisfiableRangeStreamsNothing(): void
    {
        $this->writeTempFile(1_000);

        $response = Response::serveFile($this->tempFile, 'video/mp4', 0, 'bytes=5000-6000');

        self::assertSame(416, $response->getStatusCode());
        self::assertSame('0', $response->getHeaders()['Content-Length']);
        self::assertSame('', $this->capture($response->send(...)));
    }

    /** A file that vanished between the stat and the read writes nothing, not a warning. */
    public function testAMissingFileStreamsNothing(): void
    {
        $response = Response::serveFile(sys_get_temp_dir() . '/scripts-absent-' . uniqid('', true), 'video/mp4');

        self::assertSame('0', $response->getHeaders()['Content-Length']);
        self::assertSame('', $this->capture($response->send(...)));
    }

    /** Every served file names its content type; a browser guesses without one. */
    public function testAServedFileCarriesTheContentTypeItWasGiven(): void
    {
        $this->writeTempFile(10);

        $headers = Response::serveFile($this->tempFile, 'audio/flac')->getHeaders();

        self::assertSame('audio/flac', $headers['Content-Type']);
        self::assertSame('bytes', $headers['Accept-Ranges']);
    }

    // ---------------------------------------------------------------------
    // The named constructors: status defaults and payload encoding.
    // ---------------------------------------------------------------------

    public function testTheDefaultStatusIsTwoHundredForEveryPlainConstructor(): void
    {
        self::assertSame(200, (new Response('x'))->getStatusCode());
        self::assertSame(200, Response::html('x')->getStatusCode());
        self::assertSame(200, Response::json(['ok' => true])->getStatusCode());
        self::assertSame(200, Response::withStream(static function (): void {})->getStatusCode());
        // A redirect is the one that is NOT 200. 302, not 301: a permanently cached
        // redirect to a login page outlives the reason for it.
        self::assertSame(302, Response::redirect('/login')->getStatusCode());
        self::assertSame('/login', Response::redirect('/login')->getHeaders()['Location']);
    }

    /**
     * The two JSON flags are OR-ed into one bitmask, and the API contract depends on
     * both: a path is written `/media/x`, not `\/media\/x`, and a title keeps its
     * accented characters instead of becoming `é`. `&` instead of `|` yields 0.
     * valid JSON either way, and a diff no test that only decodes the body can see.
     */
    public function testJsonKeepsSlashesAndUnicodeUnescaped(): void
    {
        $body = Response::json(['path' => '/media/tv', 'title' => 'Amélie'])->getBody();

        self::assertStringContainsString('"path":"/media/tv"', $body);
        self::assertStringContainsString('"title":"Amélie"', $body);
        self::assertStringNotContainsString('\\/', $body);
        self::assertStringNotContainsString('\\u00e9', $body);
    }

    public function testJsonNamesItsContentType(): void
    {
        self::assertSame(
            'application/json; charset=UTF-8',
            Response::json(['ok' => true])->getHeaders()['Content-Type'],
        );
        self::assertSame(
            'text/html; charset=UTF-8',
            Response::html('<p>x</p>')->getHeaders()['Content-Type'],
        );
    }

    /**
     * A payload json_encode cannot represent must not send a half-written body with a
     * 200 on it. The client would parse the failure as data.
     */
    public function testAnUnencodablePayloadBecomesAFiveHundredWithAnErrorDocument(): void
    {
        $response = Response::json(['bad' => INF]);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('{"ok":false,"error":"Failed to encode JSON response"}', $response->getBody());
    }

    /**
     * Fill a temp file with a pattern that never repeats and return its contents.
     *
     * The bytes matter: in a run of identical bytes an off-by-one window is invisible,
     * and so is a chunk delivered twice. Each 32-byte block here is the md5 of its own
     * index, so any misplaced window differs from the right one immediately.
     */
    private function writeTempFile(int $length): string
    {
        $this->tempFile = $this->createTemporaryDirectory('send') . '/send.bin';

        $blocks = [];
        for ($i = 0, $blockCount = (int) ceil($length / 32) + 1; $i < $blockCount; $i++) {
            $blocks[] = md5((string) $i);
        }
        $contents = substr(implode('', $blocks), 0, $length);
        file_put_contents($this->tempFile, $contents);

        return $contents;
    }

    /**
     * Compare two potentially large bodies without exporting either into a failure
     * message. PHPUnit puts the whole haystack in the diff, and Infection's JSON
     * report then carries that diff for every mutant the assertion kills. A 200 KB
     * body is megabytes per mutant (audit doc, trap 22). Length, digest and the two
     * ends say everything a byte-for-byte compare would, in about 200 characters.
     */
    private function assertStreamed(string $expected, string $actual, string $message = ''): void
    {
        self::assertSame(strlen($expected), strlen($actual), $message . ' (length)');
        self::assertSame(md5($expected), md5($actual), $message . ' (digest)');
        self::assertSame(substr($expected, 0, 64), substr($actual, 0, 64), $message . ' (first bytes)');
        self::assertSame(substr($expected, -64), substr($actual, -64), $message . ' (last bytes)');
    }

    /**
     * Run a callable with output buffered and return everything it wrote.
     *
     * Two nested buffers, not one. The streaming callback calls `ob_flush()` after
     * every chunk. That is what makes a large video start playing before it has
     * finished reading. And `ob_flush()` sends the innermost buffer's contents *one
     * level up*. With a single buffer that level is the real output stream, so a
     * single `ob_start()` here captures nothing at all and every stream assertion
     * reads as zero bytes. The outer buffer is where the flushed chunks land.
     */
    private function capture(callable $send): string
    {
        ob_start();
        $outerLevel = ob_get_level();
        ob_start();

        try {
            $send();
        } finally {
            // Push whatever is still in the inner buffer up to the outer one.
            while (ob_get_level() > $outerLevel) {
                ob_end_flush();
            }
            $out = ob_get_clean();
        }

        return $out === false ? '' : $out;
    }

    /** A file name that is not UTF-8 is answered with U+FFFD, never with a 500. */
    public function testTextThatIsNotUtf8IsAnsweredCleaned(): void
    {
        $response = Response::json(['name' => "Film \xE9.mkv"]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame("{\"name\":\"Film \u{FFFD}.mkv\"}", $response->getBody());
    }
}
