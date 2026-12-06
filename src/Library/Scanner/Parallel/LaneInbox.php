<?php

declare(strict_types=1);

namespace App\Library\Scanner\Parallel;

use App\Core\Files\PhpErrorMessage;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * What a scan tells a running provider lane, as one NDJSON file the parent appends to and the
 * child reads from where it stopped. See docs/LIBRARY_SCAN_CONTRACT.md "Metadata providers".
 *
 * A `titles` event names title paths the scan found after the lane started, `sources` says a
 * media manager or media server answered, and `done` says every source has answered. The child
 * reads whole lines only, so a line the parent is still writing waits for the next read.
 */
final class LaneInbox
{
    public const string TITLES = 'titles';

    public const string SOURCES = 'sources';

    public const string DONE = 'done';

    private int $offset;

    private string $buffer = '';

    /**
     * @param int $from The byte the child reads from, which a lane that starts again takes from
     *        {@see position()} of the lane that ended.
     */
    public function __construct(private readonly string $file, int $from = 0)
    {
        $this->offset = max(0, $from);
    }

    /**
     * The byte where the first line not yet read starts. A line the child holds only part of is
     * not read, so a lane that ends and starts again reads it whole.
     */
    public function position(): int
    {
        return $this->offset - strlen($this->buffer);
    }

    /** Whether the file holds bytes past `$position`, so something was posted that a lane has not read. */
    public static function holdsPast(string $file, int $position): bool
    {
        clearstatcache(true, $file);
        $size = @filesize($file);

        return $size !== false && $size > $position;
    }

    /**
     * Appends one event for the child.
     *
     * @param list<string> $titlePaths
     * @return Result<null>
     */
    public function post(string $type, array $titlePaths = []): Result
    {
        $event = ['type' => $type];
        if ($titlePaths !== []) {
            $event['paths'] = $titlePaths;
        }
        // A path may hold any byte a Linux file name holds, and the lane looks each one up.
        $line = Json::encodeStored($event);
        if ($line === null) {
            return Result::invalidJsonFailure('Could not encode a provider lane event.')->withCategory(LogCategory::forClass(self::class));
        }
        if (@file_put_contents($this->file, $line . "\n", FILE_APPEND | LOCK_EX) === false) {
            return Result::fileSystemFailure('Could not write to the provider lane inbox ' . LogText::path($this->file) . ': ' . PhpErrorMessage::last('the system gave no reason'))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success();
    }

    /**
     * The events appended since the last read, oldest first. A line that is not a JSON object is
     * skipped.
     *
     * @return list<array{type: string, paths: list<string>}>
     */
    public function read(): array
    {
        clearstatcache(true, $this->file);
        $size = @filesize($this->file);
        if ($size === false || $size <= $this->offset) {
            return [];
        }
        $chunk = @file_get_contents($this->file, false, null, $this->offset, max(1, $size - $this->offset));
        if ($chunk === false) {
            return [];
        }
        $this->offset += strlen($chunk);
        $this->buffer .= $chunk;
        $end = strrpos($this->buffer, "\n");
        if ($end === false) {
            return [];
        }
        $lines = substr($this->buffer, 0, $end);
        $this->buffer = substr($this->buffer, $end + 1);

        $events = [];
        foreach (explode("\n", $lines) as $line) {
            /** @var mixed $event */
            $event = Json::decodeStored($line, $jsonError);
            if (!is_array($event)) {
                continue;
            }
            $events[] = [
                'type' => Cast::toString($event['type'] ?? ''),
                'paths' => Cast::toNonEmptyStringList($event['paths'] ?? []),
            ];
        }

        return $events;
    }
}
