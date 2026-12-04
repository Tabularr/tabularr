<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Utils\JsonArrayStream;
use PHPUnit\Framework\TestCase;

final class JsonArrayStreamTest extends TestCase
{
    /**
     * A payload that deliberately stacks the traps that desynchronize naive scanners.
     * braces/brackets/quotes inside string values, escaped quotes, trailing backslashes,
     * unicode escapes, deep nesting, scalars and nulls at top level, empty containers.
     *
     * @return list<mixed>
     */
    private function trapPayload(): array
    {
        return [
            ['title' => 'Contains "quoted" text and a } brace and a ] bracket', 'path' => '/m/a'],
            ['nested' => ['deep' => [['x' => ['y' => [1, 2, ['z' => '{[",]}']]]]]], 'n' => -1.5e10],
            ['escapes' => "back\\slash ends here\\", 'tab' => "a\tb", 'uni' => "sn\u{00f6}"],
            ['emptyObj' => new \stdClass(), 'emptyArr' => [], 'bool' => true, 'null' => null],
            42,
            'a bare string with , and ] inside',
            null,
            false,
            ['id' => 7, 'ratings' => ['imdb' => ['value' => 7.4]]],
        ];
    }

    /** @return resource */
    private function streamOf(string $json)
    {
        $handle = fopen('php://memory', 'r+b');
        self::assertIsResource($handle);
        fwrite($handle, $json);
        rewind($handle);

        return $handle;
    }

    /**
     * @return list<mixed>
     */
    private function drain(JsonArrayStream $stream, string $json): array
    {
        $handle = $this->streamOf($json);
        try {
            return iterator_to_array($stream->elements($handle), false);
        } finally {
            fclose($handle);
        }
    }

    /**
     * The invariant everything else rests on: streaming must yield exactly what a
     * whole-body json_decode would have produced.
     */
    public function testYieldsExactlyWhatWholeBodyDecodeWouldHave(): void
    {
        $json = json_encode($this->trapPayload(), JSON_THROW_ON_ERROR);

        $stream = new JsonArrayStream();
        $streamed = $this->drain($stream, $json);

        $this->assertSame(json_decode($json, true), $streamed);
        $this->assertNull($stream->getError());
    }

    /**
     * The property that makes stream decoding safe at all: where the chunk boundaries fall
     * must not change the result. At a 1-byte read size every construct in the trap payload
     * (every string, escape, brace and bracket) is split across a refill, which is the
     * only way to catch a scanner that reads the byte at the boundary instead of rescanning
     * from it (such a scanner closes strings and decrements depth on arbitrary characters,
     * and is perfectly green at production chunk sizes).
     */
    public function testChunkBoundariesCannotChangeTheResult(): void
    {
        $json = json_encode($this->trapPayload(), JSON_THROW_ON_ERROR);
        $expected = json_decode($json, true);

        foreach ([1, 2, 3, 5, 7, 13, 64, 1024, 1048576] as $chunkBytes) {
            $stream = new JsonArrayStream($chunkBytes);
            $this->assertSame(
                $expected,
                $this->drain($stream, $json),
                sprintf('Decoding differed at a %d-byte read size.', $chunkBytes),
            );
            $this->assertNull($stream->getError(), sprintf('Error reported at a %d-byte read size.', $chunkBytes));
        }
    }

    /**
     * The read size the constructor is given is the read size that reaches `fread()`.
     * Nothing asserted that, and every boundary test in this file rests on it: reading the
     * whole body in one chunk decodes any payload correctly, so a stream that ignored its
     * chunk size would pass all of them while testing nothing about chunk boundaries.
     */
    public function testTheConfiguredChunkSizeIsTheSizeActuallyRead(): void
    {
        $json = json_encode($this->trapPayload(), JSON_THROW_ON_ERROR);
        $expected = json_decode($json, true);

        RecordingReadStream::install($json);
        try {
            $handle = fopen(RecordingReadStream::SCHEME . '://payload', 'rb');
            self::assertIsResource($handle);
            // Without this the stream layer buffers 8 KiB of its own and the wrapper never
            // sees the size fread() was called with.
            stream_set_chunk_size($handle, 1);

            $stream = new JsonArrayStream(8);
            self::assertSame($expected, iterator_to_array($stream->elements($handle), false));
            fclose($handle);

            self::assertNotSame([], RecordingReadStream::$requestedReads);
            self::assertSame([8], array_values(array_unique(RecordingReadStream::$requestedReads)));
        } finally {
            RecordingReadStream::uninstall();
        }
    }

    /**
     * A nonsense read size is floored to one byte rather than passed to `fread()`, which
     * rejects a length of zero outright. The value reaches here from
     * `SettingsRegistry::JSON_STREAM_CHUNK_BYTES` or a caller's own option.
     */
    public function testANonPositiveChunkSizeStillReadsTheStream(): void
    {
        $json = json_encode($this->trapPayload(), JSON_THROW_ON_ERROR);
        $expected = json_decode($json, true);

        foreach ([0, -1] as $chunkBytes) {
            $stream = new JsonArrayStream($chunkBytes);
            self::assertSame($expected, $this->drain($stream, $json), sprintf('chunk size %d', $chunkBytes));
            self::assertNull($stream->getError());
        }
    }

    public function testHandlesWhitespaceEverywhereAndAnEmptyArray(): void
    {
        $stream = new JsonArrayStream(3);
        $this->assertSame(
            [['a' => 1], ['b' => 2]],
            $this->drain($stream, "  \n\t[ \r\n {\"a\":1} ,\n\t{\"b\":2}\n ]  trailing junk is ignored"),
        );
        $this->assertNull($stream->getError());

        $this->assertSame([], $this->drain($stream, '[]'));
        $this->assertNull($stream->getError());

        $this->assertSame([], $this->drain($stream, "  [\n]  "));
        $this->assertNull($stream->getError());
    }

    public function testAnEmptyStreamIsAnErrorNotAnEmptyArray(): void
    {
        $stream = new JsonArrayStream();
        $this->assertSame([], $this->drain($stream, ''));
        $this->assertStringContainsString('not an array', (string) $stream->getError());
    }

    public function testATopLevelObjectIsAnErrorNotZeroItems(): void
    {
        // Servarr answers some failures with a JSON *object* ({"message": "..."}). A
        // whole-body decode passes an is_array() check on that and quietly yields nothing;
        // here it must be a reported error so the fetch counts as failed, not empty.
        $stream = new JsonArrayStream();
        $this->assertSame([], $this->drain($stream, '{"message": "error"}'));
        $this->assertStringContainsString('not an array', (string) $stream->getError());
    }

    public function testATruncatedBodyStopsMidIterationAndReportsTheError(): void
    {
        $stream = new JsonArrayStream(4);
        $yielded = $this->drain($stream, '[{"a":1},{"b":2},{"trunc');

        $this->assertSame([['a' => 1], ['b' => 2]], $yielded, 'Elements before the truncation still stream.');
        $this->assertStringContainsString('Unterminated', (string) $stream->getError());
    }

    public function testAMalformedElementStopsWithAnError(): void
    {
        $stream = new JsonArrayStream();
        $this->assertSame([['ok' => 1]], $this->drain($stream, '[{"ok":1},{broken}]'));
        $this->assertStringContainsString('Malformed JSON element', (string) $stream->getError());
    }

    public function testAnUnterminatedStringStopsWithAnError(): void
    {
        $stream = new JsonArrayStream(2);
        $this->assertSame([['a' => 1]], $this->drain($stream, '[{"a":1},"never closed'));
        $this->assertStringContainsString('Unterminated JSON string', (string) $stream->getError());
    }

    public function testAnArrayMissingItsClosingBracketStopsWithAnError(): void
    {
        $stream = new JsonArrayStream(2);
        $this->assertSame([['a' => 1], ['b' => 2]], $this->drain($stream, '[{"a":1},{"b":2}'));
        $this->assertStringContainsString('Unterminated JSON array', (string) $stream->getError());
    }

    /**
     * Separators are read leniently. "whitespace or comma". So two elements butted
     * straight together are two elements. That is the one input where an element's span
     * begins at offset ZERO of the compacted window, which is exactly what the scanner's
     * "did the scan run off the end" test (`< 0`, not `<= 0`) has to tell apart from a
     * failure. Read inclusively, the second element is reported as an unterminated one.
     */
    public function testElementsWithNoSeparatorBetweenThemAreStillTwoElements(): void
    {
        $stream = new JsonArrayStream(4);
        self::assertSame([['a' => 1], ['b' => 2]], $this->drain($stream, '[{"a":1}{"b":2}]'));
        self::assertNull($stream->getError());

        // Same shape for a string element and for a scalar one.
        $stream = new JsonArrayStream(4);
        self::assertSame(['ab', 'cd'], $this->drain($stream, '["ab""cd"]'));
        self::assertNull($stream->getError());
    }

    /**
     * A body that ends on a backslash inside a container: the escape says "one more byte
     * follows" and the stream says otherwise. Without the look-ahead the scan resumes two
     * bytes past the end of the window, off the end of the string it is scanning.
     */
    public function testABodyTruncatedOnAnEscapeInsideAContainerIsUnterminated(): void
    {
        $stream = new JsonArrayStream(3);
        self::assertSame([['a' => 1]], $this->drain($stream, '[{"a":1},{"b":"c\\'));
        self::assertStringContainsString('Unterminated JSON container', (string) $stream->getError());
    }

    /**
     * String elements at the edges: an empty one (whose closing quote is the very next
     * byte, so a span that starts one byte too far swallows the following element), and
     * one that is the LAST element (where a position left one byte too far consumes the
     * closing bracket and the array reads as unterminated).
     */
    public function testEmptyAndFinalStringElementsAreSpannedExactly(): void
    {
        $stream = new JsonArrayStream(2);
        self::assertSame(['', 'b', 'c'], $this->drain($stream, '["","b","c"]'));
        self::assertNull($stream->getError());

        $stream = new JsonArrayStream(2);
        self::assertSame(['only'], $this->drain($stream, '["only"]'));
        self::assertNull($stream->getError());
    }

    /**
     * A byte that can start no value at all is named as such, rather than being handed to
     * `json_decode` as if it were a value. The two error branches for a bad element say
     * different things and only one of them was asserted.
     */
    public function testAByteThatCanStartNoValueIsReportedAsUnexpected(): void
    {
        $stream = new JsonArrayStream(3);
        self::assertSame([1], $this->drain($stream, '[1}]'));
        self::assertStringContainsString('Unexpected character', (string) $stream->getError());
    }

    public function testANewIterationResetsThePreviousError(): void
    {
        $stream = new JsonArrayStream();
        $this->drain($stream, 'not json');
        $this->assertNotNull($stream->getError());

        $this->assertSame([1, 2], $this->drain($stream, '[1,2]'));
        $this->assertNull($stream->getError(), 'A clean parse clears the previous run\'s error.');
    }

    public function testLargeCatalogRoundTripsIdentically(): void
    {
        // Shaped like real Servarr records at a size where an off-by-one in the span
        // scanner cannot hide (mixed key orders, optional fields, per-item variance).
        $items = [];
        for ($i = 0; $i < 500; $i++) {
            $items[] = [
                'id' => $i,
                'title' => 'Title #' . $i . ($i % 7 === 0 ? ' with "quotes" & specials: {}[]' : ''),
                'path' => '/mnt/media/Movies/Title ' . $i . ' (2019)',
                'genres' => $i % 3 === 0 ? [] : ['Action', 'Drama'],
                'ratings' => ['imdb' => ['value' => $i / 10, 'votes' => $i * 3]],
                'monitored' => $i % 2 === 0,
                'overview' => $i % 5 === 0 ? null : str_repeat('Lorem ipsum. ', $i % 11),
            ];
        }
        $json = json_encode($items, JSON_THROW_ON_ERROR);

        $stream = new JsonArrayStream();
        $this->assertSame($items, $this->drain($stream, $json));
        $this->assertNull($stream->getError());
    }

    /**
     * The reason the class exists: resident bytes must track the largest single element, not
     * the size of the array. A 12 MB catalog of ~4 KB records is decoded with a working set
     * far below the body. The old whole-body path could not be under it by construction.
     */
    public function testResidentMemoryTracksOneElementNotTheWholeArray(): void
    {
        $record = ['id' => 0, 'path' => '', 'blob' => str_repeat('x', 4000)];
        $handle = fopen('php://temp/maxmemory:1024', 'r+b');
        self::assertIsResource($handle);
        fwrite($handle, '[');
        for ($i = 0; $i < 3000; $i++) {
            $record['id'] = $i;
            $record['path'] = '/media/Movies/Title ' . $i;
            fwrite($handle, ($i > 0 ? ',' : '') . json_encode($record, JSON_THROW_ON_ERROR));
        }
        fwrite($handle, ']');
        $bodyBytes = ftell($handle);
        rewind($handle);
        self::assertGreaterThan(12_000_000, $bodyBytes);

        $baseline = memory_get_usage();
        $highWater = 0;
        $count = 0;
        $stream = new JsonArrayStream();
        foreach ($stream->elements($handle) as $element) {
            self::assertIsArray($element);
            $count++;
            $highWater = max($highWater, memory_get_usage() - $baseline);
        }
        fclose($handle);

        self::assertSame(3000, $count);
        self::assertNull($stream->getError());
        self::assertLessThan(
            $bodyBytes / 4,
            $highWater,
            'The decoder held a sizeable fraction of the body — the sliding window is not being compacted.',
        );
    }
}

/**
 * A read-through stream that records the length every `fread()` asked for.
 *
 * A `php://memory` handle cannot report that: the size a caller reads with is invisible
 * once the bytes are back. Open one of these with `stream_set_chunk_size($handle, 1)`. The
 * stream layer otherwise fills an 8 KiB buffer of its own and the wrapper only ever sees
 * 8192, whatever the caller asked for.
 */
final class RecordingReadStream
{
    public const string SCHEME = 'jsonarraystream-recording';

    /** @var list<int> Lengths passed to fread(), in order. */
    public static array $requestedReads = [];

    private static string $payload = '';

    private int $position = 0;

    /** @var resource|null Required of a stream wrapper by PHP; unused here. */
    public $context;

    public static function install(string $payload): void
    {
        self::$payload = $payload;
        self::$requestedReads = [];
        stream_wrapper_register(self::SCHEME, self::class);
    }

    public static function uninstall(): void
    {
        stream_wrapper_unregister(self::SCHEME);
        self::$payload = '';
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->position = 0;

        return true;
    }

    public function stream_read(int $count): string
    {
        self::$requestedReads[] = $count;
        $chunk = substr(self::$payload, $this->position, $count);
        $this->position += strlen($chunk);

        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$payload);
    }

    /** @return array<int|string, int> */
    public function stream_stat(): array
    {
        return [];
    }
}
