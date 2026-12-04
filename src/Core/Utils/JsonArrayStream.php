<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Config\SettingsRegistry;

/**
 * Decodes a JSON array from a stream one top-level element at a time.
 *
 * Neither the response body nor the decoded array is ever whole in memory. Resident bytes
 * are bounded by one element plus one read chunk, whatever the array's size. A 37,000-movie
 * Radarr response measured 165.9 MB of body plus 223.9 MB of decoded map through
 * json_decode(); this class leaves only the caller's own map.
 *
 * Malformed input is a value, not an exception. The generator stops and {@see getError()}
 * says why. Check it after consuming the generator, because a truncated body looks like a
 * clean short iteration until then. A body whose top level is not an array is an error.
 *
 * One instance per parse. The stream is read, never closed.
 */
final class JsonArrayStream
{
    private ?string $error = null;

    /** The sliding window: bytes read from the stream that have not been consumed yet. */
    private string $buffer = '';
    private int $pos = 0;
    private bool $eof = false;
    /** @var resource|null */
    private $handle = null;

    private readonly int $chunkBytes;

    /**
     * @param int|null $chunkBytes Read size. Tests drive this down to a few bytes to force a
     *                             chunk boundary inside every JSON construct; production uses
     *                             the registry value.
     */
    public function __construct(?int $chunkBytes = null)
    {
        $this->chunkBytes = max(1, $chunkBytes ?? SettingsRegistry::JSON_STREAM_CHUNK_BYTES);
    }

    /**
     * Yields each decoded top-level element of the JSON array read from `$handle`.
     *
     * The window slides over the stream, scanning with `strcspn()` jumps that stop only on
     * `" { } [ ] \` and pulling another chunk whenever the scan reaches the end of what has
     * been read. String contents are opaque to the depth tracking, so braces, brackets and
     * escaped quotes inside values cannot desynchronize the scan, and the tests assert that
     * at every offset because a chunk boundary can fall anywhere. Element boundaries are
     * located leniently, with whitespace or a comma as the separator, and every span goes
     * through `json_decode()`, so a yielded element is always valid JSON.
     *
     * Iteration resets the error and the window state, and stops early on malformed input.
     * {@see getError()} says why once the generator is exhausted.
     *
     * @param resource $handle An open, readable stream positioned at the start of the JSON.
     * @return \Generator<int, mixed>
     */
    public function elements($handle): \Generator
    {
        $this->error = null;
        $this->buffer = '';
        $this->pos = 0;
        $this->eof = false;
        $this->handle = $handle;

        if ($this->skipRun(" \t\r\n") !== '[') {
            $this->error = 'Top-level JSON value is not an array.';
            return;
        }
        $this->pos++;

        while (true) {
            // Between elements: skip whitespace and the comma separator, then release the
            // bytes already consumed so the window never grows with the array.
            $next = $this->skipRun(" \t\r\n,");
            if ($next === null) {
                $this->error = 'Unterminated JSON array.';
                return;
            }
            if ($next === ']') {
                return;
            }

            $start = $this->pos;
            $span = $this->readValueSpan($next);
            if ($span === null) {
                return; // readValueSpan recorded the error
            }
            $element = Json::decodeValue($span, $jsonError);
            if ($element === null && $jsonError !== null) {
                // A literal `null` element decodes to null with JSON_ERROR_NONE, so this
                // fires only on real malformation.
                $this->error = sprintf('Malformed JSON element at offset %d: %s', $start, $jsonError);
                return;
            }
            unset($span);
            $this->compact();
            yield $element;
        }
    }

    /**
     * Why the last {@see elements()} run stopped early. Null means the array parsed to its
     * closing bracket. It is meaningful only once the generator has been fully consumed.
     */
    public function getError(): ?string
    {
        return $this->error;
    }

    /**
     * Skips a run of `$characters`, leaves {@see $pos} on the first byte that is not one of
     * them, and returns that byte, reading more of the stream as needed. Null means the
     * stream ended first.
     */
    private function skipRun(string $characters): ?string
    {
        while (true) {
            if (!$this->has($this->pos)) {
                return null;
            }
            $this->pos += strspn($this->buffer, $characters, $this->pos);
            if ($this->pos < strlen($this->buffer)) {
                return $this->buffer[$this->pos];
            }
        }
    }

    /**
     * Guarantees offset `$i` is inside the buffer, pulling chunks until it is. False means
     * the stream ended before that offset existed.
     */
    private function has(int $i): bool
    {
        $handle = $this->handle;
        if ($handle === null) {
            // Only reachable if a caller kept a generator's inner helpers alive past the
            // iteration that set the handle; there is nothing to read from, so it is EOF.
            return false;
        }

        while ($i >= strlen($this->buffer)) {
            if ($this->eof) {
                return false;
            }
            $chunk = fread($handle, $this->chunkBytes);
            if ($chunk === false || $chunk === '') {
                $this->eof = true;
                return false;
            }
            $this->buffer .= $chunk;
        }
        return true;
    }

    /**
     * Advances from `$i` to the next byte that is one of `$stopCharacters`, pulling more of
     * the stream whenever the scan reaches the end of the window. Returns -1 if the stream
     * ends first.
     *
     * The loop refills and then rescans. A `strcspn()` that runs off the end of the window
     * has not stopped on a delimiter, it has run out of bytes, so reading the byte at that
     * offset after a refill would treat whatever landed on the chunk boundary as a
     * delimiter, closing a string or decrementing container depth at an arbitrary position.
     */
    private function scanTo(string $stopCharacters, int $i): int
    {
        while (true) {
            $i += strcspn($this->buffer, $stopCharacters, $i);
            if ($i < strlen($this->buffer)) {
                return $i;
            }
            if (!$this->has($i)) {
                return -1;
            }
        }
    }

    /** Drops the consumed prefix, which is what keeps the window bounded. */
    private function compact(): void
    {
        if ($this->pos === 0) {
            return;
        }
        $this->buffer = substr($this->buffer, $this->pos);
        $this->pos = 0;
    }

    /**
     * Returns the raw span of the object, array, string or scalar literal starting at
     * {@see $pos} and advances `$pos` just past it, tracking container depth with string
     * contents treated as opaque. An unterminated value returns null and sets
     * {@see $error}. The window is not compacted here, because an element's span has to
     * stay contiguous while it is being located.
     *
     * @param string $first The byte at {@see $pos}, already read by the caller.
     */
    private function readValueSpan(string $first): ?string
    {
        $start = $this->pos;

        if ($first === '{' || $first === '[') {
            $depth = 0;
            $inString = false;
            $i = $start;
            while (true) {
                if ($inString) {
                    $i = $this->scanTo("\"\\", $i);
                    if ($i < 0) {
                        $this->error = 'Unterminated JSON container.';
                        return null;
                    }
                    if ($this->buffer[$i] === '\\') {
                        if (!$this->has($i + 1)) {
                            $this->error = 'Unterminated JSON container.';
                            return null;
                        }
                        $i += 2; // skip the escape and whatever it escapes (incl. `\"`)
                        continue;
                    }
                    $inString = false;
                    $i++;
                    continue;
                }

                $i = $this->scanTo("\"{}[]", $i);
                if ($i < 0) {
                    $this->error = 'Unterminated JSON container.';
                    return null;
                }
                $ch = $this->buffer[$i];
                $i++;
                if ($ch === '"') {
                    $inString = true;
                    continue;
                }
                if ($ch === '{' || $ch === '[') {
                    $depth++;
                    continue;
                }
                // '}' or ']'
                $depth--;
                if ($depth === 0) {
                    $this->pos = $i;
                    return substr($this->buffer, $start, $i - $start);
                }
            }
        }

        if ($first === '"') {
            $i = $start + 1;
            while (true) {
                $i = $this->scanTo("\"\\", $i);
                if ($i < 0) {
                    $this->error = 'Unterminated JSON string.';
                    return null;
                }
                if ($this->buffer[$i] === '\\') {
                    if (!$this->has($i + 1)) {
                        $this->error = 'Unterminated JSON string.';
                        return null;
                    }
                    $i += 2;
                    continue;
                }
                $this->pos = $i + 1;
                return substr($this->buffer, $start, $i + 1 - $start);
            }
        }

        // A scalar literal, meaning a number, true, false or null, runs until a delimiter
        // or until the stream ends, which is what a bare trailing literal in a truncated
        // body does.
        $end = $this->scanTo(",]} \t\r\n", $start);
        $i = $end < 0 ? strlen($this->buffer) : $end;
        if ($i === $start) {
            $this->error = sprintf('Unexpected character at offset %d.', $start);
            return null;
        }
        $this->pos = $i;
        return substr($this->buffer, $start, $i - $start);
    }
}
