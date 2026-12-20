<?php

declare(strict_types=1);

namespace Tests\Support\Database;

use App\Core\Database\SqliteConnection;
use App\Core\Files\FileTypeService;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaItemKind;
use PHPUnit\Framework\Assert;

/**
 * Every count of a library that `CalculatedFieldCatalog` groups, worked out again in PHP by reading
 * the rows and comparing each with the others, which is slow and leaves nothing to a statement. A
 * test holds each form of a rollup to these numbers.
 */
final class CountedByHand
{
    /** @var array<int, array<string, mixed>> */
    private array $lines = [];

    /** @var array<int, array<int, int>> The entries of each line by position, in position order. */
    private array $links = [];

    /** @var array<int, array<string, mixed>> */
    private array $entries = [];

    /** @var array<int, array<string, mixed>> */
    private array $files = [];

    /** @var array<int, array<string, mixed>> */
    private array $general = [];

    /** @var array<int, string> */
    private array $titleKinds = [];

    /** @var array<int, list<int>> */
    private array $linesOfTitle = [];

    /** @var array<int, list<int>> */
    private array $entriesOfTitle = [];

    /** @var array<int, list<int>> */
    private array $filesOfLine = [];

    /** @var array<int, string> */
    private array $identities = [];

    public function __construct(private readonly SqliteConnection $db)
    {
        foreach ($this->rows('SELECT id, kind FROM media_titles') as $row) {
            $this->titleKinds[self::int($row['id'])] = RowCast::string($row['kind']);
        }
        foreach ($this->rows('SELECT * FROM media_items') as $row) {
            $this->lines[self::int($row['id'])] = $row;
            $this->linesOfTitle[self::int($row['media_title_id'])][] = self::int($row['id']);
        }
        foreach ($this->rows('SELECT * FROM media_entry_items ORDER BY position') as $row) {
            $this->links[self::int($row['media_item_id'])][self::int($row['position'])] = self::int($row['media_entry_id']);
        }
        foreach ($this->rows('SELECT * FROM media_entries') as $row) {
            $this->entries[self::int($row['id'])] = $row;
            $this->entriesOfTitle[self::int($row['media_title_id'])][] = self::int($row['id']);
        }
        foreach ($this->rows('SELECT * FROM media_files ORDER BY id') as $row) {
            $this->files[self::int($row['id'])] = $row;
            $this->filesOfLine[self::int($row['media_item_id'])][] = self::int($row['id']);
        }
        foreach ($this->rows('SELECT * FROM mediainfo_general_tracks') as $row) {
            $this->general[self::int($row['media_file_id'])] = $row;
        }
    }

    /** @return list<int> The files on the disk. */
    public function liveFiles(): array
    {
        return array_keys(array_filter($this->files, static fn(array $file): bool => $file['deleted_at'] === null));
    }

    /**
     * The value of every field of `CalculatedFieldCatalog` that a rollup fills, for one file.
     *
     * @return array<string, int|float|string|null>
     */
    public function valuesOf(int $fileId): array
    {
        $file = $this->files[$fileId];
        $line = $file['media_item_id'] === null ? null : self::int($file['media_item_id']);
        $title = $line === null ? null : self::int($this->lines[$line]['media_title_id']);
        $entry = $line === null ? null : $this->links[$line][1] ?? null;

        return $this->ofFile($file, $line) + $this->ofTitle($file, $title) + $this->ofPeople($line, $title)
            + $this->ofVolume($file, $entry === null ? null : self::int($this->entries[$entry]['media_volume_id'])) + $this->ofEntries($line);
    }

    /**
     * What two lines of one title share exactly when they hold the same identity: the part, the
     * episodes at their positions, and the extra, or the video for one nothing identified.
     */
    public function identityOf(int $lineId): string
    {
        return $this->identities[$lineId] ??= $this->readIdentity($lineId);
    }

    /** @return list<int> Every line. */
    public function lines(): array
    {
        return array_keys($this->lines);
    }

    /** @return list<int> The lines of the title of `$lineId` that hold its identity, in ID order. */
    public function linesOfItsIdentity(int $lineId): array
    {
        $same = array_values(array_filter(
            $this->linesOfTitle[self::int($this->lines[$lineId]['media_title_id'])],
            fn(int $other): bool => $this->identityOf($other) === $this->identityOf($lineId),
        ));
        sort($same);

        return $same;
    }

    /**
     * Every line whose files are all gone and that held an episode, a track, a part, a film, or an
     * extra that no file holds now, with the file that held it last, whether that file is the line's
     * own, and the entries without a file where other files hold the rest. A side file holds a thing
     * only where no video or audio file ever did.
     *
     * @return array<int, array{last: int, own: bool, missing: list<int>}>
     */
    public function removed(): array
    {
        $removed = [];
        foreach ($this->linesOfTitle as $lines) {
            $holders = [];
            foreach ($lines as $line) {
                foreach (isset($this->filesOfLine[$line]) ? $this->heldBy($line) : [] as $thing) {
                    $holders[$thing][$this->lines[$line]['kind'] === MediaItemKind::COMPANION ? 'side' : 'video'][] = $line;
                }
            }
            $holderOf = [];
            foreach ($holders as $thing => $kinds) {
                $of = $kinds['video'] ?? $kinds['side'];
                if ($this->liveOf($of) === []) {
                    $holderOf[$thing] = $this->lastGone(array_merge(...array_map(fn(int $line): array => $this->filesOfLine[$line], $of)));
                }
            }
            foreach ($lines as $line) {
                $files = $this->filesOfLine[$line] ?? [];
                if ($files === [] || $this->live($files) !== []) {
                    continue;
                }
                $held = $this->heldBy($line);
                $lost = array_intersect_key($holderOf, array_flip($held));
                if ($lost === []) {
                    continue;
                }
                $own = in_array($this->lastGone($files), $lost, true);
                $missing = array_values(array_filter($this->links[$line] ?? [], fn(int $entry): bool => isset($lost[$this->heldAt($line, $entry)])));
                sort($missing);
                $removed[$line] = [
                    'last' => $own ? $this->lastGone($files) : $this->lastGone(array_values($lost)),
                    'own' => $own,
                    'missing' => count($lost) < count($held) ? $missing : [],
                ];
            }
        }
        ksort($removed);

        return $removed;
    }

    /** @param list<int> $files */
    private function lastGone(array $files): int
    {
        usort($files, fn(int $a, int $b): int => [RowCast::string($this->files[$b]['deleted_at']), $b] <=> [RowCast::string($this->files[$a]['deleted_at']), $a]);

        return $files[0] ?? 0;
    }

    /**
     * @param array<string, mixed> $file
     * @return array<string, int|string|null>
     */
    private function ofFile(array $file, ?int $line): array
    {
        $live = $this->liveFiles();
        $folder = dirname(RowCast::string($file['file_path']));
        $inFolder = array_filter($live, fn(int $id): bool => dirname(RowCast::string($this->files[$id]['file_path'])) === $folder);
        $sameBytes = array_filter($live, fn(int $id): bool => $file['edge_hash'] !== null && $this->files[$id]['edge_hash'] === $file['edge_hash'] && $this->files[$id]['file_size'] === $file['file_size']);
        $versions = array_map(fn(int $id): string => serialize([$this->files[$id]['file_size'], $this->files[$id]['edge_hash']]), $line === null ? [] : $this->filesOfLine[$line]);
        $video = $line === null || $this->lines[$line]['video_item_id'] === null ? [] : $this->live($this->filesOfLine[self::int($this->lines[$line]['video_item_id'])] ?? []);
        $part = $line === null ? 1 : self::int($this->lines[$line]['part_number']);

        return [
            'calc_file.duplicate_group_size' => max(1, count($sameBytes)),
            'calc_file.item_file_count' => $line === null ? 0 : count($this->liveOf($this->linesOfItsIdentity($line))),
            'calc_file.entry_count' => $line === null || !isset($this->links[$line]) ? null : count($this->links[$line]),
            'calc_file.version_count' => max(1, count(array_unique($versions))),
            // No file here is named as a part, so only a line that says so is one.
            'calc_file.part_number' => $part > 1 ? $part : null,
            'calc_file.video_filename' => $video === [] ? null : RowCast::string($this->files[max($video)]['filename']),
            'calc_file.directory_file_count' => count($inFolder),
            'calc_file.directory_extension_count' => count(array_unique(array_map(fn(int $id): string => RowCast::string($this->files[$id]['file_extension']), $inFolder))),
        ];
    }

    /**
     * @param array<string, mixed> $file
     * @return array<string, int|float|null>
     */
    private function ofTitle(array $file, ?int $title): array
    {
        $lines = $title === null ? [] : $this->linesOfTitle[$title];
        $files = $this->liveOf($lines);
        $entries = $title === null ? [] : $this->entriesOfTitle[$title] ?? [];
        $filled = $this->filled($lines);
        $longest = $items = [];
        foreach ($lines as $line) {
            $held = $this->heldBy($line);
            $there = $this->live($this->filesOfLine[$line] ?? []);
            if ($there !== [] && $this->lines[$line]['kind'] !== MediaItemKind::COMPANION) {
                array_push($items, ...$held);
            }
            foreach ($this->lines[$line]['media_title_extra_id'] === null ? $there : [] as $id) {
                $duration = $this->general[$id]['duration'] ?? null;
                foreach ($duration === null ? [] : $held as $thing) {
                    $longest[$thing] = max($longest[$thing] ?? 0.0, RowCast::float($duration) / count($held));
                }
            }
        }
        $average = $this->averageSize($files);

        return [
            'calc_title.file_count' => count($files),
            'calc_title.item_count' => count(array_unique($items)),
            'calc_title.entry_count' => count($entries),
            'calc_title.volume_count' => count(array_unique(array_map(fn(int $entry): int => self::int($this->entries[$entry]['media_volume_id']), $entries))),
            'calc_title.entry_with_file_count' => count($filled),
            'calc_title.missing_entry_count' => count($entries) - count($filled),
            'calc_title.completion_percent' => $entries === [] ? null : count($filled) * 100 / count($entries),
            'calc_title.total_file_size' => $this->size($files),
            'calc_title.avg_file_size' => $average,
            'calc_title.total_duration' => $longest === [] ? null : round(array_sum($longest), 3),
            'calc_title.avg_duration' => $this->average($files, 'duration'),
            'calc_title.avg_bit_rate' => $this->average($files, 'overall_bit_rate'),
            'calc_title.file_size_deviation_pct' => $average === null ? null : (self::int($file['file_size']) - $average) * 100 / $average,
            'calc_title.distinct_extension_count' => count(array_unique(array_map(fn(int $id): string => RowCast::string($this->files[$id]['file_extension']), $files))),
            'calc_title.distinct_directory_count' => count(array_unique(array_map(fn(int $id): string => dirname(RowCast::string($this->files[$id]['file_path'])), $files))),
            'calc_title.people_count' => count($this->creditedBy('person_id', $title, [])),
        ];
    }

    /** @return array<string, int> */
    private function ofPeople(?int $line, ?int $title): array
    {
        $entries = $line === null ? [] : array_values($this->links[$line] ?? []);

        return ['calc_people.credit_count' => count($this->creditedBy('person_id', $title, $entries)), 'calc_people.role_count' => count($this->creditedBy('role_kind', $title, $entries))];
    }

    /**
     * @param array<string, mixed> $file
     * @return array<string, int|float|null>
     */
    private function ofVolume(array $file, ?int $volume): array
    {
        $lines = $entries = [];
        if ($volume !== null) {
            $entries = array_keys(array_filter($this->entries, static fn(array $entry): bool => self::int($entry['media_volume_id']) === $volume));
            foreach ($this->linesOfTitle[self::int($this->entries[$entries[0]]['media_title_id'])] as $line) {
                if (array_intersect($this->links[$line] ?? [], $entries) !== []) {
                    $lines[] = $line;
                }
            }
        }
        // A file of two episodes of the season counts once.
        $files = $this->liveOf($lines);
        $filled = array_intersect($this->filled($lines), $entries);
        $average = $this->averageSize($files);

        return [
            'calc_volume.file_count' => $files === [] ? null : count($files),
            'calc_volume.entry_count' => $volume === null ? null : count($entries),
            'calc_volume.missing_entry_count' => $volume === null ? null : count($entries) - count($filled),
            'calc_volume.completion_percent' => $entries === [] ? null : count($filled) * 100 / count($entries),
            'calc_volume.total_file_size' => $files === [] ? null : $this->size($files),
            'calc_volume.avg_file_size' => $average,
            'calc_volume.avg_duration' => $this->average($files, 'duration'),
            'calc_volume.avg_bit_rate' => $this->average($files, 'overall_bit_rate'),
            'calc_volume.file_size_deviation_pct' => $average === null ? null : (self::int($file['file_size']) - $average) * 100 / $average,
            'calc_volume.distinct_audio_language_count' => $volume === null ? null : $this->distinctOfTracks('mediainfo_audio_tracks', 'language_normalized', $files),
            'calc_volume.distinct_resolution_count' => $volume === null ? null : $this->distinctOfTracks('mediainfo_video_tracks', 'height', $files),
        ];
    }

    /**
     * The files and the sets of every episode or track that the line holds.
     *
     * @return array<string, int>
     */
    private function ofEntries(?int $of): array
    {
        $entries = $of === null ? [] : $this->links[$of] ?? [];
        $lines = $entries === [] ? [] : array_values(array_filter(
            $this->linesOfTitle[self::int($this->lines[$of]['media_title_id'])],
            fn(int $line): bool => array_intersect($this->links[$line] ?? [], $entries) !== [],
        ));
        $files = $this->liveOf($lines);
        $holding = array_filter($lines, fn(int $line): bool => $this->holdsItsEntries($line) && $this->live($this->filesOfLine[$line] ?? []) !== []);

        return [
            'calc_entry.file_count' => count($files),
            'calc_entry.media_file_count' => count(array_filter($files, $this->carriesMedia(...))),
            'calc_entry.item_count' => count(array_unique(array_map($this->identityOf(...), $holding))),
        ];
    }

    /** @return non-empty-list<string> Each episode or track of the line at its part, or what it holds where it has none. */
    private function heldBy(int $lineId): array
    {
        $held = array_map(fn(int $entry): string => $this->heldAt($lineId, $entry), array_values($this->links[$lineId] ?? []));

        return $held === [] ? [$this->identityOf($lineId)] : $held;
    }

    private function heldAt(int $lineId, int $entry): string
    {
        return 'part ' . self::int($this->lines[$lineId]['part_number']) . " of entry {$entry}";
    }

    private function readIdentity(int $lineId): string
    {
        $line = $this->lines[$lineId];
        $links = $this->links[$lineId] ?? [];
        $namesAVideo = $line['kind'] === MediaItemKind::MEDIA || $line['video_item_id'] !== null;
        if ($links === [] && $line['media_title_extra_id'] === null && $namesAVideo && $this->titleKinds[self::int($line['media_title_id'])] !== 'movie') {
            return 'a video nothing identified, ' . self::int($line['video_item_id'] ?? $lineId);
        }

        return json_encode([self::int($line['part_number']), $links, $line['extra_key']], JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT);
    }

    /**
     * The entries that a file on one of the lines holds, where a subtitle that names no video holds none.
     *
     * @param list<int> $lines
     * @return list<int>
     */
    private function filled(array $lines): array
    {
        $filled = [];
        foreach ($lines as $line) {
            if ($this->holdsItsEntries($line) && $this->live($this->filesOfLine[$line] ?? []) !== []) {
                array_push($filled, ...array_values($this->links[$line] ?? []));
            }
        }

        return array_values(array_unique($filled));
    }

    private function holdsItsEntries(int $line): bool
    {
        return $this->lines[$line]['kind'] !== MediaItemKind::COMPANION || $this->lines[$line]['video_item_id'] !== null;
    }

    /**
     * The people or the roles of the cast the title's page shows and of the entries.
     *
     * @param list<int> $entries
     * @return list<string>
     */
    private function creditedBy(string $column, ?int $title, array $entries): array
    {
        $credited = array_map(static fn(array $credit): string => RowCast::string($credit[$column]), $title === null ? [] : $this->shownCredits($title));
        foreach ($entries as $entry) {
            array_push($credited, ...array_map(static fn(array $credit): string => RowCast::string($credit[$column]), $this->rows('SELECT * FROM media_entry_people WHERE media_entry_id = ' . $entry)));
        }

        return array_values(array_unique($credited));
    }

    /**
     * The credits of the cast the title's page shows. A credit of a tag, an NFO file, or a media server
     * is shown while that server is in use. The providers' casts are shown only while the title has no
     * credit of a tag or a server in use, and then the cast of one provider connection alone: the source
     * put first for the title, then the first in Metadata Priority, then the lowest connection.
     *
     * @return list<array<string, mixed>>
     */
    private function shownCredits(int $title): array
    {
        $types = array_column($this->rows('SELECT id, type FROM connections WHERE enabled = 1 AND deleted_at IS NULL'), 'type', 'id');
        $credits = $this->rows('SELECT * FROM media_title_people WHERE media_title_id = ' . $title);
        $shown = array_values(array_filter($credits, static fn(array $credit): bool => RowCast::int($credit['provider_connection_id']) === 0
            && ($credit['server_connection_id'] === null || isset($types[RowCast::int($credit['server_connection_id'])]))));
        foreach ($shown as $credit) {
            if ($credit['provider_connection_id'] === null) {
                return $shown;
            }
        }
        $saved = $this->rows("SELECT setting_value FROM app_settings WHERE setting_key = 'metadata.source_precedence'")[0]['setting_value'] ?? '["thetvdb","themoviedb"]';
        $order = array_values((array) json_decode(RowCast::string($saved), true));
        $first = $this->rows('SELECT first_source FROM media_title_metadata_choices WHERE media_title_id = ' . $title)[0]['first_source'] ?? null;
        $main = null;
        foreach ($credits as $credit) {
            $provider = RowCast::int($credit['provider_connection_id']);
            if ($provider > 0 && isset($types[$provider])) {
                $place = [$types[$provider] === $first ? -1 : (int) array_search($types[$provider], $order, true), $provider];
                $main = $main === null || $place < $main ? $place : $main;
            }
        }

        return [...$shown, ...array_filter($credits, static fn(array $credit): bool => $main !== null && RowCast::int($credit['provider_connection_id']) === $main[1])];
    }

    /**
     * @param list<int> $lines
     * @return list<int>
     */
    private function liveOf(array $lines): array
    {
        return array_merge(...array_map(fn(int $line): array => $this->live($this->filesOfLine[$line] ?? []), $lines));
    }

    /**
     * @param list<int> $files
     * @return list<int>
     */
    private function live(array $files): array
    {
        return array_values(array_filter($files, fn(int $id): bool => $this->files[$id]['deleted_at'] === null));
    }

    /** @param list<int> $files */
    private function size(array $files): int
    {
        return array_sum(array_map(fn(int $id): int => self::int($this->files[$id]['file_size']), $files));
    }

    /** @param list<int> $files */
    private function averageSize(array $files): ?float
    {
        $media = array_values(array_filter($files, $this->carriesMedia(...)));

        return $media === [] ? null : $this->size($media) / count($media);
    }

    /** @param list<int> $files */
    private function average(array $files, string $column): ?float
    {
        $values = [];
        foreach (array_filter($files, $this->carriesMedia(...)) as $id) {
            $value = $this->general[$id][$column] ?? null;
            if ($value !== null) {
                $values[] = RowCast::float($value);
            }
        }

        return $values === [] ? null : array_sum($values) / count($values);
    }

    /** @param list<int> $files */
    private function distinctOfTracks(string $table, string $column, array $files): int
    {
        $values = [];
        foreach ($files as $id) {
            foreach ($this->rows("SELECT {$column} AS value FROM {$table} WHERE {$column} IS NOT NULL AND media_file_id = {$id}") as $row) {
                $values[] = RowCast::string($row['value']);
            }
        }

        return count(array_unique($values));
    }

    private function carriesMedia(int $file): bool
    {
        $extension = RowCast::string($this->files[$file]['file_extension']);

        return $extension === '' || FileTypeService::isPrimaryMediaExtension($extension);
    }

    private static function int(mixed $value): int
    {
        return RowCast::int($value);
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $read = $this->db->query($sql);
        Assert::assertNotFalse($read, $this->db->lastErrorMsg() . ' in ' . $sql);
        $rows = [];
        while (($row = $read->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }
}
