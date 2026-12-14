<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\MediaManager\MediaManagerUnlistedFileReason;
use App\MediaTable\Fields\FieldValueNames;
use App\Web\Repositories\TitleDetailsSummary;
use App\Web\ValueCatalogs\CountryCatalog;

/**
 * The title's details at the foot of the detail sheet's Overview: what the title is and what
 * the library holds of it on the left, and the format and language counts across its files
 * on the right. Added is Title Added, the date its sources first held it, or the oldest
 * modified date of its files when no source dates it. The library table names the folder a
 * media manager keeps this title's item at, when another title holds it, and the files a
 * media manager does not list, with the reason.
 *
 * A fact row is `['label', 'value']`, or `['label', 'event']` for an instant the view formats.
 * A count table lists its largest entries and folds the rest into one `N more` row.
 *
 * @phpstan-type FactRow = array{label: string, value?: string, event?: string}
 * @phpstan-type CountRow = array{label: string, count: int, share: string}
 * @phpstan-type CountTable = array{title: string, rows: list<CountRow>, more: int}
 */
final readonly class MediaDetailTitlePanel
{
    /** Entries a count table lists before it folds the rest into `N more`. */
    public const int COUNT_ROWS = 5;

    /**
     * @param list<FactRow> $about
     * @param list<FactRow> $library
     * @param list<CountTable> $counts
     */
    public function __construct(
        public array $about,
        public array $library,
        public array $counts,
    ) {}

    public static function fromSummary(TitleDetailsSummary $summary, ByteFormatter $bytes, LanguageUtils $languages): self
    {
        $kind = MediaKind::fromTitleKind($summary->kind);
        $isAlbum = $kind === MediaKind::Music;
        $groupTerm = $kind?->groupTerm();
        $memberTerm = $kind?->memberTerm();
        $companyLabel = $kind?->companyTerm() ?? MediaKind::Movie->companyTerm();

        $about = self::rows([
            ['label' => 'Original title', 'value' => $summary->originalTitle],
            ['label' => 'Tagline', 'value' => $summary->tagline],
            ['label' => $companyLabel, 'value' => $isAlbum ? $summary->musicLabel : $summary->studio],
            ['label' => 'Status', 'value' => $isAlbum ? '' : self::status($summary->status)],
            // A release date can carry a midnight time, which says nothing.
            ['label' => 'Released', 'value' => preg_match('/^\d{4}-\d{2}-\d{2}/', $summary->releaseDate, $date) === 1 ? $date[0] : $summary->releaseDate],
            ['label' => 'Runtime', 'value' => self::duration($summary->runtime)],
            ['label' => 'Certification', 'value' => $summary->certification],
            ['label' => 'Original Language', 'value' => $languages->displayName($summary->originalLanguage)],
            ['label' => count($summary->countries) > 1 ? 'Countries' : 'Country', 'value' => implode(', ', array_map(static fn(string $code): string => new CountryCatalog()->name($code) ?? $code, $summary->countries))],
            ['label' => 'Collection', 'value' => $summary->collection],
        ]);
        $library = self::rows([
            ['label' => $groupTerm . 's', 'value' => $groupTerm !== null && $summary->groupCount > 0 ? CountFormatter::format($summary->groupCount) : ''],
            ['label' => $memberTerm . 's', 'value' => $memberTerm !== null && $summary->memberCount > 0 ? CountFormatter::format($summary->memberCount) : ''],
            ['label' => 'Files', 'value' => CountFormatter::format($summary->fileCount)],
            ['label' => 'Total size', 'value' => $summary->totalSize > 0 ? $bytes->format($summary->totalSize) : ''],
            ['label' => 'Total runtime', 'value' => self::duration($summary->totalDuration)],
            ['label' => 'Added', 'event' => $summary->addedAt !== null ? (string) $summary->addedAt : ''],
            ['label' => ($summary->heldBy !== '' ? $summary->heldBy : 'Media manager') . ' folder', 'value' => $summary->heldAt],
            ...self::unlistedRows($summary->unlisted, $summary->owedRead),
        ]);

        $counts = array_values(array_filter([
            self::countTable('Video', $summary->videoFormats, $summary->fileCount),
            self::countTable('Audio', $summary->audioFormats, $summary->fileCount),
            self::countTable('Subtitles', $summary->subtitleFormats, $summary->fileCount),
            self::countTable('Audio languages', self::languageCounts($summary->audioLanguages, $languages), $summary->fileCount),
            self::countTable('Subtitle languages', self::languageCounts($summary->subtitleLanguages, $languages), $summary->fileCount),
        ], static fn(array $table): bool => $table['rows'] !== []));

        return new self(
            about: $about,
            library: $library,
            counts: $counts,
        );
    }

    /**
     * One Unlisted files row per media manager, naming why it cannot list each file. A file
     * with no reason is one it has not listed yet while the title is owed a read, and one it
     * does not list once the reads end, which only a fix in the media manager changes.
     *
     * @param array<string, array<string, int>> $unlisted
     * @return list<array{label: string, value: string}>
     */
    private static function unlistedRows(array $unlisted, bool $owedRead): array
    {
        $rows = [];
        foreach ($unlisted as $manager => $counts) {
            $manager = (string) $manager;
            $reasoned = [];
            foreach (MediaManagerUnlistedFileReason::cases() as $reason) {
                if (isset($counts[$reason->value])) {
                    $reasoned[$reason->value] = $counts[$reason->value];
                }
            }
            $parts = $reasoned !== [] ? [MediaManagerUnlistedFileReason::countsPhrase($reasoned, $manager)] : [];
            $open = $counts[''] ?? 0;
            if ($open > 0) {
                $parts[] = CountFormatter::withNoun($open, 'file', 'files') . ' ' . $manager . ($owedRead ? ' has not listed yet' : ' does not list');
            }
            $rows[] = ['label' => 'Unlisted files', 'value' => ucfirst(implode(' and ', $parts))];
        }

        return $rows;
    }

    /**
     * @param list<array{label: string, value?: string, event?: string}> $rows
     * @return list<FactRow>
     */
    private static function rows(array $rows): array
    {
        return array_values(array_filter($rows, static fn(array $row): bool => ($row['value'] ?? $row['event'] ?? '') !== ''));
    }

    /**
     * @param array<string|int, int> $counts largest first
     * @return CountTable
     */
    private static function countTable(string $title, array $counts, int $fileCount): array
    {
        $rows = [];
        foreach (array_slice($counts, 0, self::COUNT_ROWS, true) as $label => $count) {
            $share = $fileCount > 0 ? min(100, (int) round($count / $fileCount * 100)) : 0;
            $rows[] = ['label' => (string) $label, 'count' => $count, 'share' => $share . '%'];
        }

        return ['title' => $title, 'rows' => $rows, 'more' => max(0, count($counts) - self::COUNT_ROWS)];
    }

    /**
     * The counts keyed by language name rather than code, largest first. Codes that name one
     * language merge, and a track with no language reads as Unknown.
     *
     * @param array<string|int, int> $counts
     * @return array<string, int>
     */
    private static function languageCounts(array $counts, LanguageUtils $languages): array
    {
        $named = [];
        foreach ($counts as $code => $count) {
            $name = $languages->displayName((string) $code);
            $name = $name !== '' ? $name : 'Unknown';
            $named[$name] = ($named[$name] ?? 0) + $count;
        }
        arsort($named);

        return $named;
    }

    /** A stored status by the name the Status columns show, so Radarr's `inCinemas` reads `In Cinemas`. */
    public static function status(string $status): string
    {
        return FieldValueNames::nameOf('title.status', trim($status));
    }

    /**
     * The line under the media manager section's facts that says why a series its media manager
     * holds has no TheTVDB id, where the TVDB ID row reads None, and '' otherwise.
     *
     * Sonarr, the media manager of series, holds every series it reads from TheTVDB under its
     * TheTVDB id, so a series whose id the sync left out, because it is a stand-in TheTVDB never
     * issued, is served from another source. See docs/MEDIA_MANAGERS.md "A Sonarr that serves
     * another source's data".
     *
     * @param array<string, mixed> $details the media manager's row, with `title_id`, its own id of the series, which is null where it holds none, and `tvdb_id` and `tmdb_id`
     */
    public static function managerTvdbNote(array $details, ?MediaKind $kind, string $managerLabel): string
    {
        if (($details['title_id'] ?? null) === null || $kind !== MediaKind::Series || ($details['tvdb_id'] ?? null) !== null) {
            return '';
        }
        $found = ($details['tmdb_id'] ?? null) !== null ? 'by the TMDB ID that ' . $managerLabel . ' holds' : 'by its name';

        return $managerLabel . ' serves this series from another source than TVDB, so it holds no TVDB ID, and Tabularr finds the series on TMDB ' . $found . '.';
    }

    /** `2h 55m`, `29m` or '' for none, the header's own duration style. */
    public static function duration(float $seconds): string
    {
        $minutes = (int) round($seconds / 60);
        if ($minutes <= 0) {
            return '';
        }
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        return trim(($hours > 0 ? $hours . 'h ' : '') . ($rest > 0 || $hours === 0 ? $rest . 'm' : ''));
    }
}
