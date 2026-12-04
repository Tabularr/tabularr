<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Http;

use App\Web\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * `Range: bytes=…` parsing, one header form at a time, against a file of known length.
 *
 * ## Why this needs the whole grammar rather than three examples
 *
 * A byte range is the only request in this app where a wrong but well-formed answer is
 * invisible. Everything else either renders or 500s. A 206 that names the wrong window hands the
 * player bytes from the wrong offset, and what the user sees is a video that stutters, seeks to
 * the wrong place, or refuses to scrub, none of which points at a header. The failure is also
 * client-specific. Browsers, Chromecast and the Plex clients each open with a different shape,
 * `bytes=0-`, `bytes=0-1` or a suffix range, so a form this parser gets wrong can be broken for
 * months for one client while the others work.
 *
 * The parser is also where the arithmetic lives, and its arithmetic is entirely
 * off-by-one-shaped: `end` is inclusive, `Content-Length` is `end - start + 1`, an
 * unsatisfiable start is `>= fileSize` (not `>`), and a suffix range counts back from the
 * end. Each of those is one character away from a value that still looks like a byte
 * range.
 *
 * Malformed input has one rule and it is deliberate: ignore the header and serve 200,
 * not 416. 416 says "I understood you and there is no such range", which is a different
 * claim from "I did not understand you". And a client that gets 416 for a header it
 * considers valid has nowhere to go, while a client that gets the whole file can play.
 */
final class ResponseByteRangeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** 100 bytes: offsets 0-99, so every boundary below is a round number to read. */
    private const int FILE_SIZE = 100;

    private string $tempFile;

    protected function setUp(): void
    {
        $this->tempFile = $this->createTemporaryDirectory('range') . '/range.bin';
        file_put_contents($this->tempFile, str_repeat('x', self::FILE_SIZE));
    }

    /**
     * A satisfiable range answers 206 with the window it actually serves.
     *
     * `Content-Range` and `Content-Length` are asserted together on purpose: they are
     * computed from the same two numbers, and a test that reads only one of them cannot
     * tell an off-by-one in `end` from an off-by-one in the length.
     */
    #[DataProvider('satisfiableRangeProvider')]
    public function testASatisfiableRangeAnswersWithTheWindowItServes(
        string $header,
        string $contentRange,
        string $contentLength,
    ): void {
        $response = Response::serveFile($this->tempFile, 'video/mp4', 0, $header);

        self::assertSame(206, $response->getStatusCode());
        self::assertSame($contentRange, $response->getHeaders()['Content-Range'] ?? null);
        self::assertSame($contentLength, $response->getHeaders()['Content-Length'] ?? null);
        self::assertSame('bytes', $response->getHeaders()['Accept-Ranges'] ?? null);
    }

    /** @return array<string, array{0: string, 1: string, 2: string}> */
    public static function satisfiableRangeProvider(): array
    {
        return [
            // The open-ended opener every browser sends first.
            'open-ended from zero'      => ['bytes=0-', 'bytes 0-99/100', '100'],
            'open-ended from an offset' => ['bytes=50-', 'bytes 50-99/100', '50'],
            // The one-byte probe Chromecast and some players use to learn the length.
            'a single byte'             => ['bytes=0-0', 'bytes 0-0/100', '1'],
            'a closed window'           => ['bytes=10-19', 'bytes 10-19/100', '10'],
            // `end` is inclusive: 0-99 is the whole file, not 0-100.
            'the whole file, closed'    => ['bytes=0-99', 'bytes 0-99/100', '100'],
            'the last byte'            => ['bytes=99-99', 'bytes 99-99/100', '1'],
            // An `end` past the file is clamped rather than refused. RFC 7233 says the
            // server answers with what it has.
            'an end past the file is clamped' => ['bytes=90-500', 'bytes 90-99/100', '10'],
            // Suffix ranges count back from the end.
            'a suffix range'            => ['bytes=-10', 'bytes 90-99/100', '10'],
            'a suffix of one'           => ['bytes=-1', 'bytes 99-99/100', '1'],
            // A suffix longer than the file is the whole file, not a negative start.
            'a suffix past the file'    => ['bytes=-500', 'bytes 0-99/100', '100'],
            // A server trims a header value, so padding around it is no part of the range.
            'padded header'             => ['  bytes=0-9  ', 'bytes 0-9/100', '10'],
            // Leading zeros, as Go's parser reads them.
            'leading zeros'             => ['bytes=007-009', 'bytes 7-9/100', '3'],
            'a suffix with leading zeros' => ['bytes=-0010', 'bytes 90-99/100', '10'],
        ];
    }

    /**
     * A range the file cannot satisfy answers 416 and says how long the file is.
     *
     * `Content-Range: bytes * /N` is the only way the client learns the real length from a
     * 416, and `Content-Length: 0` is what stops it waiting for a body.
     */
    #[DataProvider('unsatisfiableRangeProvider')]
    public function testAnUnsatisfiableRangeAnswers416WithTheFilesLength(string $header): void
    {
        $response = Response::serveFile($this->tempFile, 'video/mp4', 0, $header);

        self::assertSame(416, $response->getStatusCode());
        self::assertSame('bytes */100', $response->getHeaders()['Content-Range'] ?? null);
        self::assertSame('0', $response->getHeaders()['Content-Length'] ?? null);
    }

    /** @return array<string, array{0: string}> */
    public static function unsatisfiableRangeProvider(): array
    {
        return [
            // The boundary: offset 100 is one past the last byte of a 100-byte file, so
            // `start >= fileSize` is unsatisfiable while `start > fileSize` would serve it.
            'the first offset past the end' => ['bytes=100-'],
            'well past the end'             => ['bytes=999-1200'],
            'start after end'               => ['bytes=50-10'],
        ];
    }

    /**
     * A header this parser does not understand is ignored, and the whole file is served.
     *
     * Not 416. See the class docblock. The absence of `Content-Range` is asserted as well
     * as the 200, because a 200 that still carried one would be a contradiction a client
     * is entitled to act on.
     */
    #[DataProvider('malformedRangeProvider')]
    public function testAMalformedRangeIsIgnoredAndTheWholeFileIsServed(string $header): void
    {
        $response = Response::serveFile($this->tempFile, 'video/mp4', 0, $header);

        self::assertSame(200, $response->getStatusCode());
        self::assertArrayNotHasKey('Content-Range', $response->getHeaders());
        self::assertSame('100', $response->getHeaders()['Content-Length'] ?? null);
    }

    /** @return array<string, array{0: string}> */
    public static function malformedRangeProvider(): array
    {
        return [
            'not a byte unit'        => ['items=0-9'],
            // A unit that ENDS in the one we accept. The grammar is anchored at the
            // start of the header, and only a unit spelled this way can tell an anchored
            // match from a substring search: `items=` has no `bytes=` in it to find.
            'a unit ending in bytes' => ['kilobytes=0-9'],
            'no unit at all'         => ['0-9'],
            'nothing after the unit' => ['bytes='],
            'letters'                => ['bytes=abc-def'],
            'a bare dash'            => ['bytes=-'],
            'a negative start'       => ['bytes=-5-10'],
            'trailing junk'          => ['bytes=0-9extra'],
            // Multi-range is deliberately unsupported: answering it means a multipart
            // body, and no client this app serves needs one. It is refused as malformed.
            // the whole file. Rather than answered with only the first range, which would
            // be a 206 that silently drops what was asked for.
            'multiple ranges'        => ['bytes=0-9,20-29'],
            'an empty header'        => [''],
            'whitespace only'        => ['   '],
            // The web server reads only the shape Response::ONE_RANGE names, and drops any
            // other Range header, so PHP ignores the same ones. Measured on Debian 13 on
            // 2026-11-11: Go answered each of these 416, or an empty 206 for `-0`.
            'an uppercase unit'      => ['BYTES=0-9'],
            'a space in the spec'    => ['bytes= 0-9'],
            'a zero-length suffix'   => ['bytes=-0'],
            'a start Go cannot parse' => ['bytes=99999999999999999999-'],
            'an end Go cannot parse' => ['bytes=0-99999999999999999999'],
        ];
    }

    /**
     * No `Range` header at all is a plain 200 that still advertises range support.
     *
     * `Accept-Ranges` on the first response is what tells the player it may seek later; a
     * response that omits it has told the client the file is not seekable.
     */
    public function testAResponseWithNoRangeStillAdvertisesThatRangesAreAccepted(): void
    {
        $response = Response::serveFile($this->tempFile, 'audio/flac');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('bytes', $response->getHeaders()['Accept-Ranges'] ?? null);
        self::assertSame('100', $response->getHeaders()['Content-Length'] ?? null);
        self::assertArrayNotHasKey('Content-Range', $response->getHeaders());
    }

    /**
     * A truncated preview withholds range support, and a `Range` on one is not honored.
     *
     * Its `Content-Length` describes the excerpt, not the resource, so a client that then
     * asked for `bytes=N-` would be answered from a different notion of the file's length
     * Which is the one way a byte range can be wrong *and* self-consistent.
     */
    public function testATruncatedPreviewNeitherAdvertisesNorHonorsRanges(): void
    {
        $response = Response::serveFile($this->tempFile, 'text/plain', 20, 'bytes=50-59');

        self::assertSame(200, $response->getStatusCode());
        self::assertArrayNotHasKey('Accept-Ranges', $response->getHeaders());
        self::assertArrayNotHasKey('Content-Range', $response->getHeaders());
        self::assertSame('20', $response->getHeaders()['Content-Length'] ?? null);
    }

    /**
     * A missing file has no length to range over, so the header is ignored entirely.
     *
     * `filesize()` on a path that is not there is suppressed to 0, and every range branch
     * is gated on a positive size. Which is what keeps a deleted file from answering 206
     * with `bytes 0--1/0`.
     */
    public function testAMissingFileIgnoresTheRangeRatherThanInventingOne(): void
    {
        $response = Response::serveFile($this->tempFile . '.gone', 'video/mp4', 0, 'bytes=0-9');

        self::assertSame(200, $response->getStatusCode());
        self::assertArrayNotHasKey('Content-Range', $response->getHeaders());
        self::assertSame('0', $response->getHeaders()['Content-Length'] ?? null);
    }

    /**
     * The bytes actually streamed are the window the headers promised.
     *
     * The headers and the body are computed from the same two numbers but written by
     * different code. The header block, and the `fseek`/read loop in the stream callback
     * So agreeing on the numbers is not the same as agreeing on the bytes.
     */
    #[DataProvider('streamedWindowProvider')]
    public function testTheBytesStreamedAreTheWindowTheHeadersPromised(
        string $header,
        int $expectedLength,
    ): void {
        file_put_contents($this->tempFile, implode('', array_map(
            static fn(int $i): string => chr($i % 256),
            range(0, max(0, self::FILE_SIZE - 1)),
        )));

        $response = Response::serveFile($this->tempFile, 'video/mp4', 0, $header);
        $body = $this->capture($response);

        self::assertSame($expectedLength, strlen($body));

        $contentRange = (string) ($response->getHeaders()['Content-Range'] ?? '');
        if (preg_match('/^bytes (\d+)-(\d+)\//', $contentRange, $m) === 1) {
            // The file was filled with chr($i % 256), so the byte at offset N identifies
            // the offset. Which is what turns "the right number of bytes" into "the right
            // bytes". max() only narrows the type; the pattern already forbids a negative.
            $start = max(0, (int) $m[1]) % 256;
            self::assertSame(chr($start), $body[0], 'The first byte sent is the first byte promised.');
        }
    }

    /** @return array<string, array{0: string, 1: int}> */
    public static function streamedWindowProvider(): array
    {
        return [
            'a closed window'   => ['bytes=10-19', 10],
            'open-ended'        => ['bytes=90-', 10],
            'a suffix range'    => ['bytes=-10', 10],
            'a single byte'     => ['bytes=0-0', 1],
            // 416 sends no body at all.
            'unsatisfiable'     => ['bytes=999-', 0],
        ];
    }

    /**
     * Runs a streaming response and returns everything it wrote.
     *
     * Two buffer levels, not one: the stream callback calls `ob_flush()` after every
     * chunk, which pushes the bytes OUT of the innermost buffer. A single `ob_start()`
     * is emptied by the very code under test and hands back "".
     */
    private function capture(Response $response): string
    {
        ob_start();
        ob_start();
        $response->send();
        ob_end_flush();

        return (string) ob_get_clean();
    }
}
