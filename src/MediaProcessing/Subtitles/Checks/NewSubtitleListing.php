<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

use App\Core\Utils\Cast;
use App\Core\Utils\EpisodeCode;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * One row of the New Subtitles page as the page draws it: the subtitle's file, the title,
 * season, and episode it belongs to, why it is listed, and whether it is checked.
 *
 * A track inside a video names the video's file and its `trackNumber`, which is the track's
 * stream order, and carries what MediaInfo read of the track: its title, its language as
 * MediaInfo normalizes it, its service kind, which holds `HI` for a hearing impaired track, and
 * its Default and Forced flags. A subtitle file, and a track MediaInfo has not read, has none of
 * them.
 */
final readonly class NewSubtitleListing
{
    /**
     * @param int|null $season   The season the page groups the row by, the first its video holds.
     * @param int|null $episode  The first episode its video holds, which the page orders the row by.
     * @param list<array{int, int}> $episodes Each episode its video holds, as its season and its number, which names the row.
     */
    public function __construct(
        public int $id,
        public int $mediaFileId,
        public ?int $trackNumber,
        public string $fileName,
        public string $filePath,
        public NewSubtitleSource $source,
        public NewSubtitleReason $reason,
        public string $listedAt,
        public ?string $checkedAt,
        public int $titleId,
        public string $title,
        public ?int $year,
        public string $titleKind,
        public ?int $season,
        public ?int $episode,
        public ?string $trackTitle = null,
        public ?string $trackLanguage = null,
        public ?string $trackServiceKind = null,
        public bool $trackDefault = false,
        public bool $trackForced = false,
        public ?string $trackUniqueId = null,
        public ?string $language = null,
        public ?string $ignoredAt = null,
        public array $episodes = [],
    ) {}

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            id: RowCast::int($row['id'] ?? null),
            mediaFileId: RowCast::int($row['media_file_id'] ?? null),
            trackNumber: RowCast::nullableInt($row['track_number'] ?? null),
            fileName: RowCast::string($row['filename'] ?? null),
            filePath: RowCast::string($row['file_path'] ?? null),
            source: NewSubtitleSource::tryFrom(RowCast::string($row['source_kind'] ?? null)) ?? NewSubtitleSource::Scan,
            reason: NewSubtitleReason::tryFrom(RowCast::string($row['reason_kind'] ?? null)) ?? NewSubtitleReason::New,
            listedAt: RowCast::string($row['listed_at'] ?? null),
            checkedAt: RowCast::nullableString($row['checked_at'] ?? null),
            titleId: RowCast::int($row['title_id'] ?? null),
            title: RowCast::string($row['title'] ?? null),
            year: RowCast::nullableInt($row['release_year'] ?? null),
            titleKind: RowCast::string($row['title_kind'] ?? null),
            season: RowCast::nullableInt($row['season'] ?? null),
            episode: RowCast::nullableInt($row['episode'] ?? null),
            trackTitle: self::text($row['track_title'] ?? null),
            trackLanguage: self::text($row['track_language'] ?? null),
            trackServiceKind: self::text($row['track_service_kind'] ?? null),
            trackDefault: RowCast::nullableInt($row['track_default'] ?? null) === 1,
            trackForced: RowCast::nullableInt($row['track_forced'] ?? null) === 1,
            trackUniqueId: self::text($row['track_unique_id'] ?? null),
            language: RowCast::nullableString($row['language'] ?? null),
            ignoredAt: RowCast::nullableString($row['ignored_at'] ?? null),
            episodes: self::pairs(Json::decodeArrayOrEmpty(RowCast::string($row['episodes'] ?? null))),
        );
    }

    /** The episodes the row's video holds, such as `S01E02`, or `S01E02-E03` for two, or empty for a movie. */
    public function episodeCode(): string
    {
        return EpisodeCode::ofFile($this->held());
    }

    /**
     * Where in its title the subtitle belongs, as a sentence says it after the title's name: `,
     * Season 2, Episode 3`, `, S02E03-E04` for a video of several episodes, or empty for a movie.
     */
    public function placeInTitle(): string
    {
        return match (true) {
            count($this->held()) > 1 => ', ' . $this->episodeCode(),
            $this->season === null   => '',
            default                  => ', Season ' . $this->season . ($this->episode === null ? '' : ', Episode ' . $this->episode),
        };
    }

    /** @return list<array{int, int}> */
    private function held(): array
    {
        return $this->episodes === [] && $this->season !== null && $this->episode !== null ? [[$this->season, $this->episode]] : $this->episodes;
    }

    /**
     * @param array<array-key, mixed> $stored
     * @return list<array{int, int}>
     */
    private static function pairs(array $stored): array
    {
        return array_map(
            static fn(array $pair): array => [Cast::toInt($pair[0] ?? null), Cast::toInt($pair[1] ?? null)],
            array_values(array_filter($stored, is_array(...))),
        );
    }

    /** @return list<string> The uppercase code of each language of the subtitle, which is several for a VobSub file alone. */
    public function languages(): array
    {
        return SubtitleLanguageList::codes($this->language);
    }

    /** A text MediaInfo read, or null for none or only spaces. */
    private static function text(mixed $value): ?string
    {
        $text = trim((string) RowCast::nullableString($value));

        return $text === '' ? null : $text;
    }

    /** Whether the row waits for a check, which an ignored row does not. */
    public function isWaiting(): bool
    {
        return $this->status() === NewSubtitleStatus::Waiting;
    }

    public function status(): NewSubtitleStatus
    {
        return NewSubtitleStatus::of($this->checkedAt, $this->ignoredAt);
    }

    public function isTrack(): bool
    {
        return $this->trackNumber !== null;
    }

    /**
     * The key Edit Subtitles opens a track by in `opened_keys[]`, as `SubtitleSource::key()`
     * gives it: by the track's UID, or by its stream order when it has none. A subtitle file has
     * none, because Edit Subtitles opens a file by its `media_files` id in `opened_ids[]`.
     */
    public function sourceKey(): ?string
    {
        if ($this->trackNumber === null) {
            return null;
        }

        return $this->trackUniqueId !== null
            ? 'embedded:' . $this->mediaFileId . ':uid:' . $this->trackUniqueId
            : 'embedded:' . $this->mediaFileId . ':order:' . $this->trackNumber;
    }

    /** The key of the group the row is drawn in: its title, and its season when it has one. */
    public function groupKey(): string
    {
        return $this->titleId . ':' . ($this->season ?? '');
    }
}
