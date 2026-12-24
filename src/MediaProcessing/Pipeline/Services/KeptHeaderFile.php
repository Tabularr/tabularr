<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Platform\HostPlatform;
use App\Core\Utils\Json;
use App\MediaProcessing\Pipeline\Models\KeptMatroskaHeader;
use App\MediaProcessing\Pipeline\Models\OwedMkvTail;
use App\Streaming\MatroskaLayout;
use HashContext;

/**
 * One file under the data root that holds the bytes an edit of an MKV can change, for as long as the
 * edit takes, so that they outlive the process that edits and a computer that loses its power.
 *
 * Its first line names the video, its date, its layout, and the picture and sound it is known by, the
 * bytes follow, and their checksum ends it. The checksum is written last and everything is on the disk
 * before the edit starts, so a file without it belongs to an edit that never began. The process that
 * edits holds a lock on the file, which the system gives back when that process ends in any way, so a
 * file that can be locked belongs to an edit that is over.
 *
 * After a failed edit whose video was put back, but for the bytes a full disk refused to cut off its end, the
 * file is started over by {@see owe()} and holds those alone.
 */
final class KeptHeaderFile
{
    private const string START = "tabularr-mkv-edit-1 ";

    /** How a file starts that holds no header any more, only the bytes a full disk did not cut off. */
    private const string TAIL_START = "tabularr-mkv-tail-1 ";

    private const string HASH = 'xxh128';

    private const int HASH_BYTES = 32;

    /** The longest first line that is read. A video of 100,000 clusters with no list of them names 5 MB of places. */
    private const int FIRST_LINE_MOST_BYTES = 64 * 1024 * 1024;

    private int $written = 0;

    private bool $failed = false;

    private bool $finished = false;

    private bool $owes = false;

    private HashContext $hash;

    /** @param resource|null $handle */
    private function __construct(private readonly string $path, private $handle)
    {
        $this->hash = hash_init(self::HASH);
    }

    /**
     * Opens the file at `$path`, making it when `$creates`, and locks it. Null when it cannot be opened or
     * another process holds it, for which `$creates` waits.
     */
    public static function open(string $path, bool $creates): ?self
    {
        // Another process can delete the file between the open and the lock, and the lock would then hold a
        // file with no name, so the name is looked at again.
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $handle = @fopen($path, $creates ? 'c+b' : 'r+b');
            if ($handle === false) {
                return null;
            }
            if (!@flock($handle, $creates ? LOCK_EX : LOCK_EX | LOCK_NB)) {
                fclose($handle);

                return null;
            }
            clearstatcache(true, $path);
            $named = @stat($path);
            if ($named !== false && $named['ino'] === (fstat($handle)['ino'] ?? null)) {
                return new self($path, $handle);
            }
            fclose($handle);
        }

        return null;
    }

    /**
     * Starts the file over for an edit of `$video`. The bytes follow with {@see add()}.
     *
     * @param array<int, string> $content What stands at {@see MatroskaLayout::contentPlaces()}, by the place.
     * @param list<int> $writes The IDs of the parts the edit writes.
     */
    public function begin(string $video, MatroskaLayout $layout, int $modifiedAt, array $content, array $writes): bool
    {
        $facts = Json::encodeStored(['video' => $video, 'writes' => $writes, 'modified_at' => $modifiedAt, 'content' => array_map(base64_encode(...), $content), 'layout' => $layout->toStored()]);
        $this->failed = $facts === null || $this->handle === null || !@ftruncate($this->handle, 0);

        return $this->add(self::START . $facts . "\n") !== null;
    }

    /** Starts the file over with the bytes `$tail` alone, waits until the disk holds it, and says whether it does. */
    public function owe(OwedMkvTail $tail): bool
    {
        $facts = Json::encodeStored(['video' => $tail->video, 'cut_at' => $tail->cutAt, 'modified_at' => $tail->modifiedAt, 'tail' => base64_encode($tail->tail), 'content' => array_map(base64_encode(...), $tail->content)]);
        $this->written = 0;
        $this->hash = hash_init(self::HASH);
        $this->failed = $facts === null || $this->handle === null || !@ftruncate($this->handle, 0);

        return $this->owes = $this->add(self::TAIL_START . $facts . "\n") !== null && $this->finish();
    }

    /** Whether {@see owe()} wrote the file, which is then left for {@see StoppedMkvEditsDuty}. */
    public function owes(): bool
    {
        return $this->owes;
    }

    /** Adds the bytes and says where in the file they stand, or null when the disk took none of these or any before. */
    public function add(string $bytes): ?int
    {
        $at = $this->written;
        if ($this->failed || $this->handle === null || fseek($this->handle, $at) !== 0 || @fwrite($this->handle, $bytes) !== strlen($bytes)) {
            $this->failed = true;

            return null;
        }
        hash_update($this->hash, $bytes);
        $this->written += strlen($bytes);

        return $at;
    }

    /** Ends the file with its checksum and waits until the disk holds it. */
    public function finish(): bool
    {
        if ($this->failed || $this->handle === null || $this->add(hash_final(hash_copy($this->hash))) === null) {
            return false;
        }
        // A new file's name is kept with its folder, which Windows writes by itself.
        $synced = @fflush($this->handle) && @fsync($this->handle);
        $folder = $synced && HostPlatform::current() !== HostPlatform::Windows ? @fopen(dirname($this->path), 'rb') : false;
        if ($folder !== false) {
            @fsync($folder);
            fclose($folder);
        }

        return $this->finished = $synced;
    }

    /** Whether {@see finish()} put all of it on the disk. */
    public function isFinished(): bool
    {
        return $this->finished;
    }

    public function read(int $at, int $length): ?string
    {
        if ($this->handle === null || $length < 1 || fseek($this->handle, $at) !== 0) {
            return null;
        }
        $bytes = @stream_get_contents($this->handle, $length);

        return $bytes !== false && strlen($bytes) === $length ? $bytes : null;
    }

    /**
     * The video and what it held before an edit, or null for a file whose edit never began.
     *
     * @return array{string, KeptMatroskaHeader}|null
     */
    public function kept(): ?array
    {
        [$facts, $filedAt] = $this->facts(self::START);
        $layout = MatroskaLayout::fromStored(is_array($facts['layout'] ?? null) ? $facts['layout'] : []);
        $content = self::contentOf($facts);
        $video = $facts['video'] ?? null;
        $modifiedAt = $facts['modified_at'] ?? null;
        $writes = array_values(array_filter(is_array($facts['writes'] ?? null) ? $facts['writes'] : [], is_int(...)));

        return is_string($video) && $video !== '' && is_int($modifiedAt) && $layout !== null && $content !== []
            ? [$video, KeptMatroskaHeader::ofFile($this, $layout, $modifiedAt, $content, $writes, $filedAt)]
            : null;
    }

    /** The bytes to cut off a video, or null for a file that {@see owe()} did not write. */
    public function owed(): ?OwedMkvTail
    {
        [$facts] = $this->facts(self::TAIL_START);
        $content = self::contentOf($facts);
        $video = $facts['video'] ?? null;
        $cutAt = $facts['cut_at'] ?? null;
        $modifiedAt = $facts['modified_at'] ?? null;
        $tail = is_string($facts['tail'] ?? null) ? (string) base64_decode($facts['tail'], true) : '';

        return is_string($video) && $video !== '' && is_int($cutAt) && $cutAt >= 0 && is_int($modifiedAt) && $tail !== '' && $content !== []
            ? new OwedMkvTail($video, $cutAt, $modifiedAt, $tail, $content)
            : null;
    }

    /**
     * What the first line of a file that starts with `$start` says, and where the line ends, or nothing for another
     * file and for one that was not written whole.
     *
     * @return array{array<array-key, mixed>, int}
     */
    private function facts(string $start): array
    {
        $size = $this->handle === null ? 0 : fstat($this->handle)['size'] ?? 0;
        if ($this->handle === null || $size <= self::HASH_BYTES || $this->read(0, strlen($start)) !== $start || !rewind($this->handle)) {
            return [[], 0];
        }
        $hash = hash_init(self::HASH);
        if (hash_update_stream($hash, $this->handle, $size - self::HASH_BYTES) !== $size - self::HASH_BYTES
            || hash_final($hash) !== $this->read($size - self::HASH_BYTES, self::HASH_BYTES) || !rewind($this->handle)) {
            return [[], 0];
        }
        $line = (string) stream_get_line($this->handle, self::FIRST_LINE_MOST_BYTES, "\n");

        return [Json::decodeStoredArrayOrEmpty(substr($line, strlen($start))), strlen($line) + 1];
    }

    /**
     * @param array<array-key, mixed> $facts
     * @return array<int, string>
     */
    private static function contentOf(array $facts): array
    {
        $content = [];
        foreach (is_array($facts['content'] ?? null) ? $facts['content'] : [] as $place => $bytes) {
            $content[(int) $place] = is_string($bytes) ? (string) base64_decode($bytes, true) : '';
        }

        return $content;
    }

    /** When the file was written, in seconds of the clock. */
    public function writtenAt(): int
    {
        return $this->handle === null ? 0 : fstat($this->handle)['mtime'] ?? 0;
    }

    /** Dates the file to now, before its bytes go back into the video, so a stop in the middle of that is known by its time. */
    public function touch(): void
    {
        @touch($this->path);
    }

    /** Deletes the file, once nothing needs its bytes. It is emptied first, so one that cannot be deleted says nothing. */
    public function delete(): void
    {
        if ($this->handle !== null) {
            @ftruncate($this->handle, 0);
        }
        $this->leave();
        @unlink($this->path);
    }

    /** Leaves the file for a later look, unlocked. */
    public function leave(): void
    {
        if ($this->handle !== null) {
            fclose($this->handle);
            $this->handle = null;
        }
    }
}
