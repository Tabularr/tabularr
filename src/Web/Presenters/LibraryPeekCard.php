<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Web\Repositories\TitleDetailsSummary;

/**
 * The card a poster on the library band's shelf opens on hover: the detail band's head, shrunk,
 * over the title's own artwork.
 *
 * It reads the title payload the detail panel renders from, through {@see TitleSources}, and
 * the summary of the title's files the title details pane counts, so the card and the detail
 * band never disagree about a title.
 *
 * @phpstan-import-type Source from TitleSources
 */
final readonly class LibraryPeekCard
{
    /** How many genres the card lists, and how many ratings its head shows. */
    private const int GENRES = 4;
    private const int RATINGS = 2;

    /**
     * @param list<string> $meta the kind, the year, then the status and the company
     * @param list<array{label: string, value: string, logo: string}> $ratings
     * @param list<string> $genres
     * @param list<array{key: string, label: string, url: string}> $sources
     * @param list<array{label: string, url: string}> $sites
     * @param list<string> $inLibrary the parts of the In the library line
     * @param list<string> $tracks the parts of the Tracks line
     */
    public function __construct(
        public int $titleId,
        public string $title,
        public bool $isAlbum,
        public string $poster,
        public TitleBackdrop $backdrop,
        public array $meta,
        public array $ratings,
        public string $overview,
        public ?int $addedAt,
        public array $inLibrary,
        public array $tracks,
        public array $genres,
        public array $sources,
        public array $sites,
        public string $titlePath,
    ) {}

    /**
     * @param array<string, mixed> $detail the title payload of MediaTableService::fetchTitleDetail()
     * @param array<string, array<string, list<string>>> $textLists the payload's decoded lists
     */
    public static function build(array $detail, ?TitleDetailsSummary $summary, array $textLists, ByteFormatter $bytes): self
    {
        $kind = MediaKind::fromTitleKind(Cast::toString($detail['kind'] ?? ''));
        $isAlbum = $kind === MediaKind::Music;
        $sources = TitleSources::list($detail);
        $poster = trim(Cast::toString($detail['poster'] ?? ''));
        // The card's header is small, so a poster drawn there as it is stays recognizable, and the
        // placeholder ends the list, as it ends every band's.
        $backdrop = TitleBackdrop::ofImages([
            ['url' => Cast::toString($detail['fanart'] ?? ''), 'look' => TitleBackdrop::LOOK_ART],
            ['url' => Cast::toString($detail['banner'] ?? ''), 'look' => TitleBackdrop::LOOK_ART],
            ['url' => $poster, 'look' => TitleBackdrop::LOOK_ART],
        ]);

        // An album's status is its artist's, which says nothing about the album.
        $company = $summary === null ? '' : ($isAlbum ? $summary->musicLabel : $summary->studio);
        $status = $summary === null || $isAlbum ? '' : MediaDetailTitlePanel::status($summary->status);
        $meta = array_values(array_filter([
            $kind?->titleLabel() ?? '',
            Cast::toString($detail['release_year'] ?? ''),
            $status,
            $company,
        ], static fn(string $part): bool => $part !== '' && $part !== '0'));

        $sites = [];
        foreach (TitleSources::sites($detail) as $site) {
            if ($site['chip']) {
                $sites[] = ['label' => $site['label'], 'url' => $site['url']];
            }
        }

        return new self(
            titleId: Cast::toInt($detail['id'] ?? 0),
            title: Cast::toString($detail['title'] ?? ''),
            isAlbum: $isAlbum,
            poster: $poster,
            backdrop: $backdrop,
            meta: $meta,
            ratings: array_slice(TitleSources::ratings($sources), 0, self::RATINGS),
            overview: TitleSources::overview($sources, Cast::toString($detail['summary'] ?? '')),
            addedAt: $summary?->addedAt,
            inLibrary: $summary === null ? [] : self::inLibrary($summary, $kind, $bytes),
            tracks: $summary === null ? [] : self::tracks($summary),
            genres: array_slice(TitleSources::genres($sources, $textLists), 0, self::GENRES),
            sources: array_map(
                static fn(array $source): array => ['key' => $source['key'], 'label' => $source['label'], 'url' => $source['url']],
                $sources,
            ),
            sites: $sites,
            titlePath: trim(Cast::toString($detail['title_path'] ?? '')),
        );
    }

    /**
     * `2 seasons`, `38 files`, and `41.6 GB`, or for a movie `1 file`, `61.8 GB`, and `2h 46m`.
     *
     * @return list<string>
     */
    private static function inLibrary(TitleDetailsSummary $summary, ?MediaKind $kind, ByteFormatter $bytes): array
    {
        $groupTerm = $kind?->groupTerm();
        $parts = [];
        if ($groupTerm !== null && $summary->groupCount > 0) {
            $parts[] = CountFormatter::withNoun($summary->groupCount, strtolower($groupTerm), strtolower($groupTerm) . 's');
        }
        $parts[] = CountFormatter::withNoun($summary->fileCount, 'file', 'files');
        if ($summary->totalSize > 0) {
            $parts[] = $bytes->format($summary->totalSize);
        }
        if ($kind === MediaKind::Movie && $summary->runtime > 0) {
            $parts[] = MediaDetailTitlePanel::duration($summary->runtime);
        }

        return $parts;
    }

    /**
     * The commonest video and audio format, then how many subtitle languages the files carry.
     *
     * @return list<string>
     */
    private static function tracks(TitleDetailsSummary $summary): array
    {
        $video = array_key_first($summary->videoFormats);
        $audio = array_key_first($summary->audioFormats);
        $subtitles = count($summary->subtitleLanguages);

        return array_values(array_filter([
            $video === null ? '' : (string) $video,
            $audio === null ? '' : (string) $audio,
            $subtitles > 0 ? CountFormatter::withNoun($subtitles, 'subtitle language', 'subtitle languages') : '',
        ]));
    }
}
