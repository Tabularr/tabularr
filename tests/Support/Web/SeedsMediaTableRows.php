<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Core\Database\Migration\Steps\V95TitleDetails;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SharedStrings;
use App\Core\Models\Result;
use App\MediaInfo\MediaInfoDerivation;

/**
 * Seeds titles, files and general tracks into a schema-built database held in `$db`, and
 * narrows a successful Result to its payload, for the media table repository tests.
 */
trait SeedsMediaTableRows
{
    /**
     * @template T
     * @param Result<T> $result
     * @return T
     */
    private function successValue(Result $result): mixed
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /**
     * The successful payload as an array. These queries answer wide untyped maps, so
     * narrowing once here keeps every assertion below about a value rather than about
     * `mixed`. And says out loud that a non-array answer is itself a failure.
     *
     * @param Result<mixed> $result
     * @return array<mixed>
     */
    private function successArray(Result $result): array
    {
        $value = $this->successValue($result);
        self::assertIsArray($value);

        return $value;
    }

    /**
     * One nested map out of a payload, narrowed the same way.
     *
     * @param array<mixed> $payload
     * @return array<string, mixed>
     */
    private function nested(array $payload, string $key): array
    {
        $value = $payload[$key] ?? null;
        self::assertIsArray($value, $key . ' should be an array.');

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * Seeds a title, putting each of `$extra` on `media_titles` or `media_title_details`,
     * whichever holds it.
     *
     * @param array<string, mixed> $extra
     */
    private function seedTitle(int $id, string $title, string $path, array $extra = []): void
    {
        $details = array_intersect_key($extra, array_flip([...V95TitleDetails::MOVED_COLUMNS, ...array_keys(CurrentSchema::MERGED_TEXT_COLUMNS['media_title_details']), ...array_keys(CurrentSchema::MERGED_CHOICE_COLUMNS), ...array_keys(CurrentSchema::NEXT_EPISODE_COLUMNS['media_title_details']), 'metadata_sources_json']));
        $columns = ['id' => $id, 'title' => $title, 'title_path' => $path,
            'created_at' => '2026-08-31 00:00:00', 'updated_at' => '2026-08-31 00:00:00'] + array_diff_key($extra, $details);
        $this->insert('media_titles', $columns);
        if ($details !== []) {
            $this->insert('media_title_details', ['media_title_id' => $id] + $details);
        }
        $this->insert('media_items', [
            'id' => $id * 10,
            'media_title_id' => $id,
            'created_at' => '2026-08-31 00:00:00',
            'updated_at' => '2026-08-31 00:00:00',
        ]);
    }

    private function seedFile(int $id, int $titleId, string $path, ?string $deletedAt = null): void
    {
        $this->insert('media_files', [
            'id' => $id,
            'media_item_id' => $titleId * 10,
            'file_path' => $path,
            'filename' => basename($path),
            'file_extension' => strtolower(pathinfo($path, PATHINFO_EXTENSION)),
            'file_size' => 1024,
            'file_mtime' => 1,
            'created_at' => '2026-08-31 00:00:00',
            'deleted_at' => $deletedAt,
        ]);
    }

    private function seedGeneral(int $fileId, string $format = '', float $duration = 0.0, string $misc = ''): void
    {
        $this->insert('mediainfo_general_tracks', [
            'media_file_id' => $fileId,
            'source_mtime' => 1,
            'source_size' => 1024,
            'format' => $format !== '' ? $format : null,
            'duration' => $duration > 0.0 ? $duration : null,
            'misc_json' => $misc !== '' ? $misc : null,
            // Worked out by the current rules, so no rule leaves the file out as one that waits.
            'derivation_version' => MediaInfoDerivation::VERSION,
        ]);
    }

    /**
     * Inserts one row. A text value for a column stored as a shared string, such as
     * `summary`, is stored in `shared_strings` and the row gets its id.
     *
     * @param array<string, mixed> $columns
     */
    private function insert(string $table, array $columns): void
    {
        foreach ($columns as $name => $value) {
            $kind = SharedStrings::referenceKind($table, $name . '_id');
            if ($kind !== null && is_string($value)) {
                unset($columns[$name]);
                $columns[$name . '_id'] = $this->sharedStringId($kind, $value);
            }
        }
        $names = array_keys($columns);
        $placeholders = array_map(static fn(string $c): string => ':' . $c, $names);
        $stmt = $this->db->prepare(
            'INSERT INTO ' . $table . ' (' . implode(', ', array_map(static fn(string $c): string => '"' . $c . '"', $names)) . ') VALUES (' . implode(', ', $placeholders) . ')',
        );
        self::assertNotFalse($stmt, 'Fixture prepare for ' . $table . ' failed: ' . $this->db->lastErrorMsg());
        foreach ($columns as $name => $value) {
            $stmt->bindValue(':' . $name, $value, match (true) {
                $value === null => SQLITE3_NULL,
                is_int($value) => SQLITE3_INTEGER,
                is_float($value) => SQLITE3_FLOAT,
                default => SQLITE3_TEXT,
            });
        }
        self::assertNotFalse($stmt->execute(), 'Fixture insert into ' . $table . ' failed: ' . $this->db->lastErrorMsg());
    }

    /** The id of a new `shared_strings` row holding `$value`. */
    private function sharedStringId(int $kind, string $value): int
    {
        $stmt = $this->db->prepare('INSERT INTO shared_strings (kind, hash, value) VALUES (:kind, :hash, :value)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':kind', $kind, SQLITE3_INTEGER);
        $stmt->bindValue(':hash', SharedStrings::hash($value), SQLITE3_INTEGER);
        $stmt->bindValue(':value', $value, SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute(), 'Fixture shared string failed: ' . $this->db->lastErrorMsg());

        return (int) $this->db->lastInsertRowID();
    }
}
