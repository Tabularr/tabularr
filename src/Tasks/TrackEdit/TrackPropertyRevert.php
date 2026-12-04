<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * What an in-place track edit changed, stored on the run's `job_files` row so File History can
 * write it back. Each track lists only the properties the edit changed, with the value before
 * and after it. The file's size and modification time after the edit tell a later Restore
 * whether the file is still the one the edit left.
 */
final readonly class TrackPropertyRevert
{
    /** The item data key the edit leaves the record under for the run history. */
    public const string ITEM_KEY = '__track_revert';

    /** The key of the segment's own title, which no track UID can take, because a UID is a number. */
    public const string SEGMENT = 'segment';

    /** @param list<array{uid: string, changes: array<string, array{before: bool|string|null, after: bool|string|null}>}> $tracks */
    public function __construct(
        public int   $fileSize,
        public int   $fileMtime,
        public array $tracks,
    ) {}

    /**
     * The difference between two snapshots of one file, or null when the edit changed nothing
     * a snapshot holds.
     *
     * @param array<array-key, array<string, bool|string|null>> $before
     * @param array<array-key, array<string, bool|string|null>> $after
     */
    public static function between(array $before, array $after, int $fileSize, int $fileMtime): ?self
    {
        $tracks = [];
        foreach ($before as $uid => $properties) {
            $changes = [];
            foreach ($properties as $field => $value) {
                $now = $after[$uid][$field] ?? null;
                if ($now !== $value) {
                    $changes[$field] = ['before' => $value, 'after' => $now];
                }
            }
            if ($changes !== []) {
                $tracks[] = ['uid' => (string) $uid, 'changes' => $changes];
            }
        }

        return $tracks === [] ? null : new self($fileSize, $fileMtime, $tracks);
    }

    /** @return array{file_size: int, file_mtime: int, tracks: list<array{uid: string, changes: array<string, array{before: bool|string|null, after: bool|string|null}>}>} */
    public function toArray(): array
    {
        return ['file_size' => $this->fileSize, 'file_mtime' => $this->fileMtime, 'tracks' => $this->tracks];
    }

    /** The stored record, or null with `$problem` set when the column holds no usable record. */
    public static function fromJson(string $json, ?string &$problem = null): ?self
    {
        $problem = null;
        $jsonError = null;
        $decoded = Json::decodeValue($json, $jsonError);
        if ($jsonError !== null) {
            $problem = $jsonError;
            return null;
        }
        if (!is_array($decoded) || !is_array($decoded['tracks'] ?? null)) {
            $problem = 'Expected an object with tracks.';
            return null;
        }

        $tracks = [];
        foreach ($decoded['tracks'] as $track) {
            $uid = is_array($track) ? Cast::toString($track['uid'] ?? '') : '';
            $changes = is_array($track) ? ($track['changes'] ?? null) : null;
            if ($uid === '' || !is_array($changes)) {
                $problem = 'A track has no uid or no changes.';
                return null;
            }
            $parsed = [];
            foreach ($changes as $field => $change) {
                if (!is_array($change)) {
                    $problem = 'A change is not an object.';
                    return null;
                }
                $parsed[(string) $field] = ['before' => self::value($change['before'] ?? null), 'after' => self::value($change['after'] ?? null)];
            }
            $tracks[] = ['uid' => $uid, 'changes' => $parsed];
        }

        return new self(Cast::toInt($decoded['file_size'] ?? 0), Cast::toInt($decoded['file_mtime'] ?? 0), $tracks);
    }

    /**
     * The keys the record names its tracks by, each mapped to true, so a read of the file keys a
     * track the record names by its position the same way, though mkvpropedit gave it a UID when
     * it edited the file, as {@see TrackPropertyRecorder::read()} says.
     *
     * @return array<string, true>
     */
    public function keys(): array
    {
        return array_fill_keys(array_map(static fn(array $track): string => $track['uid'], $this->tracks), true);
    }

    private static function value(mixed $value): bool|string|null
    {
        return is_bool($value) || is_string($value) ? $value : null;
    }
}
