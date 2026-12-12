<?php
declare(strict_types=1);

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Connections\Registry\ConnectionRole;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Library\Merge\MetadataSourceCounts;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerCalendarDay;
use App\MetadataProvider\MetadataProviderGoneMatches;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Support\MetadataProviderTitlePage;
use App\Web\Presenters\CopySlot;
use App\Web\Presenters\EpisodeFitText;
use App\Web\Presenters\MediaDetailTitlePanel;
use App\Web\Presenters\MetadataSourcesLine;
use App\Web\Presenters\StateDot;
use App\Web\Presenters\StateDotTone;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\TitleBackdrop;
use App\Web\Presenters\TitleSources;
use App\Web\Presenters\ViewEscape;
use App\Web\Templating\AssetVersionStamp;

/**
 * The media panel's detail view: a band of three lines over the title's artwork, and one sheet
 * under it that a tab opens.
 *
 * The band reads the title on its first line, the code, the library and the location on its
 * second, and the tabs on its third. Its right side links out: one link per connection that
 * holds the title, then the TVDB, TMDB and IMDb chips, then the band options and the title
 * commands. A tab opens the 200 px sheet at its pane, and every pane renders here with the
 * band, except those that load on their first open: Cast, the title's details, the Episodes or
 * Tracklist comparison, Order, a folder's Files and Totals, and Tags.
 *
 * A file shows File and Tracks for itself and its title's Episodes, or Tracklist for an album. A
 * series has Order after them, the episode orders and how its files fit each.
 * A title shows the folder the table stands in, which is the title folder or one season's:
 * Files compares that folder's files and Tracks totals their tracks, and a season folder carries
 * its `S01` code and a season block in the Overview.
 *
 * Every part the band options can hide renders here regardless, and the panel shell's data
 * attributes hide it, so changing an option needs no new render. app/media-panel-sheet owns
 * the sheet, its tabs and the options. The band's look is media-detail-panel.css, and the
 * frame and the sheet's ground are media-panel.css.
 *
 * Variables injected by the controller:
 *
 * @param array<string, mixed> $detail The file or title payload of MediaTableService.
 * @param \App\Web\Presenters\MediaDetailFilePanels|null $filePanels The file's facts and tracks,
 *     in file view only.
 * @param \App\Web\Presenters\MediaFolderSummary|null $folderSummary What the folder holds, in title
 *     view only.
 * @param string $titleTagLaneHtml Prebuilt title tag lane from TitleTagStrip, escaped by TitleTagChip.
 * @param bool $titleEpisodeOrders Whether a media server with episode orders holds the title as a series.
 * @param array{url: string, tooltip: string}|array{why: string}|null $titleEpisodeMatching Where the
 *     series' card stands on Episode Matching, which the title commands open, or null.
 * @param list<array{connection_id: int, name: string, type: string}> $titleEditConnections The
 *     connections the title commands offer Edit Title for.
 * @param array{files: int, volumes: int} $titleFolderCounts The files under the title's folder
 *     and the volumes they fall in, for the title commands' heading.
 * @param list<string> $libraryFolders The folders between the library path's root and the
 *     title's folder, which the location names after the library.
 * @param bool $showPoster Whether to render the poster.
 * @param \App\Web\Presenters\MetadataChoicesPanel|null $metadataChoices What a person chose for the title's
 *     metadata, or null for none.
 * @param \App\Web\Repositories\AlbumArtistTexts|null $albumArtists What the NFO files of an album's artists say.
 * @param TitleBackdrop|null $backdrop The images behind the band, in the order the browser tries
 *     them. Null draws the placeholder.
 */

$detail = $detail ?? [];
/** @var array<string, mixed> $detail */
/** @var \App\Web\Presenters\MediaDetailFilePanels|null $filePanels */
$filePanels = $filePanels ?? null;
/** @var \App\Web\Presenters\MediaFolderSummary|null $folderSummary */
$folderSummary = $folderSummary ?? null;
$showPoster = $showPoster ?? true;
$backdrop = ($backdrop ?? null) instanceof TitleBackdrop ? $backdrop : TitleBackdrop::placeholder();
/** @var \App\Web\Presenters\MetadataChoicesPanel|null $metadataChoices */
$metadataChoices = $metadataChoices ?? null;
/** @var \App\Web\Repositories\AlbumArtistTexts|null $albumArtists */
$albumArtists = $albumArtists ?? null;
$backdropImages = $backdrop->stamped(AssetVersionStamp::fromServer());
$backdropFirst = $backdropImages[0];
/** @var string $titleTagLaneHtml */
$titleTagLaneHtml = $titleTagLaneHtml ?? '';
/** @var list<array{connection_id: int, name: string, type: string}> $titleEditConnections */
$titleEditConnections = $titleEditConnections ?? [];
$titleEpisodeOrders = (bool) ($titleEpisodeOrders ?? false);
/** @var array{url: string, tooltip: string}|array{why: string}|null $titleEpisodeMatching */
$titleEpisodeMatching = $titleEpisodeMatching ?? null;
/** @var array{files: int, volumes: int} $titleFolderCounts */
$titleFolderCounts = $titleFolderCounts ?? ['files' => 0, 'volumes' => 0];
/** @var list<string> $libraryFolders */
$libraryFolders = $libraryFolders ?? [];
/** @var \App\Core\Files\WritePolicy|null $writePolicy */
$writePolicy = $writePolicy ?? null;
/** @var \App\Core\Utils\DateFormatter|null $dateFormatter */
$dateFormatter = $dateFormatter ?? null;
/** @var array<string, array<string, list<string>>> $detailTextLists */
$detailTextLists = $detailTextLists ?? [];

// `$byteFormatter` is a ViewRenderer global (see WebRuntimeBootstrapper) and is the
// single byte-size authority.
/** @var \App\Core\Utils\ByteFormatter|null $byteFormatter */
$byteFormatter = $byteFormatter ?? null;
$formatBytes = $byteFormatter !== null
        ? $byteFormatter->format(...)
        : static fn(int $bytes): string => '-';

// Defines $showPath(). Display only, because `data-target-path` below stays the
// server path, which is what the file actions address.
require __DIR__ . '/_path-display.php';
/** @var callable(string): string $showPath */

$formatDuration = static function (float $seconds): string {
    if ($seconds <= 0) return '';
    $totalMinutes = (int) round($seconds / 60);
    $hours = intdiv($totalMinutes, 60);
    $mins = $totalMinutes % 60;
    if ($hours > 0 && $mins > 0) return $hours . 'h ' . $mins . 'm';
    if ($hours > 0) return $hours . 'h';
    return $mins . 'm';
};

$rating = TitleSources::rating(...);
$percent = static function (mixed $value) use ($rating): string {
    $shown = $rating($value);
    return $shown === '' ? '' : $shown . '%';
};

/** The date part of a stored date or timestamp, as `2022-04-08`. */
$dateOnly = static function (mixed $value): string {
    $raw = trim(Cast::toString($value));
    return preg_match('/^\d{4}-\d{2}-\d{2}/', $raw, $match) === 1 ? $match[0] : $raw;
};

/**
 * Format an event through the application's date authority. A unix epoch arrives as a string
 * of digits, as the File pane's Modified and Added do, and is read as the epoch it is.
 */
$eventHtml = static function (mixed $value) use ($dateFormatter): string {
    $raw = trim(Cast::toString($value));
    if ($raw === '') {
        return '';
    }
    return $dateFormatter !== null ? $dateFormatter->eventHtml(ctype_digit($raw) ? (int) $raw : $raw) : ViewEscape::escape($raw);
};

/**
 * Drop the rows whose value is empty, so a pane never shows a label with nothing beside it.
 *
 * A row carries either `value`, plain text this file escapes on the way out, or `valueHtml`,
 * markup a presenter already escaped, such as a `DateFormatter` time element.
 *
 * @param list<array{label: string, value?: string, valueHtml?: string}> $rows
 * @return list<array{label: string, value?: string, valueHtml?: string}>
 */
$availableRows = static function (array $rows): array {
    $available = [];
    foreach ($rows as $row) {
        if (is_array($row) && ($row['value'] ?? $row['valueHtml'] ?? '') !== '') {
            $available[] = $row;
        }
    }
    return $available;
};

/**
 * Names that are each a value of their own, such as a title's alternate titles, one to a line.
 * The first five show, and the rest wait behind Show N More.
 *
 * @param list<string> $names
 */
$nameLines = static function (array $names): string {
    if ($names === []) {
        return '';
    }
    $shown = '';
    $rest = '';
    foreach (array_values($names) as $index => $name) {
        $line = '<span class="media-detail__name-line">' . ViewEscape::escape(Cast::toString($name)) . '</span>';
        if ($index < 5) {
            $shown .= $line;
        } else {
            $rest .= $line;
        }
    }
    if ($rest !== '') {
        $shown .= '<details class="media-detail__name-more"><summary>Show ' . CountFormatter::format(count($names) - 5) . ' More</summary>'
            . $rest . '</details>';
    }
    return '<div class="media-detail__name-lines">' . $shown . '</div>';
};

/**
 * A row's value as markup: its `value` escaped, or its `valueHtml`, markup a presenter already
 * escaped, as it is.
 *
 * @param array{label: string, value?: string, valueHtml?: string} $row
 */
$rowValueHtml = static fn(array $row): string => isset($row['valueHtml'])
    ? Cast::toString($row['valueHtml'])
    : ViewEscape::escape(Cast::toString($row['value'] ?? ''));

/**
 * A value with its copy button's slot after it, drawn by {@see CopySlot}.
 *
 * @param string $innerHtml the value's own markup, which the caller has already escaped
 * @param string $slotClass a class the slot adds to its own, such as the title's
 */
$copySlot = static fn(string $innerHtml, string $copyText, string $label, string $slotClass = ''): string => CopySlot::html($innerHtml, $copyText, $label, $slotClass);

/** A source's dot, in the connection type's own color. */
$sourceDot = static fn(string $key): string => StateDot::html(
    StateDotTone::Data,
    attributes: ['style' => '--state-dot-color: var(--' . $key . ', var(--accent))'],
);

$poster = trim(Cast::toString($detail['poster'] ?? ''));
// A season's or an episode's poster falls back to the title's when it fails to load.
$posterFallback = trim(Cast::toString($detail['poster_fallback'] ?? ''));
// The sources the title's details came from, which the band's Metadata line names.
$metadataSources = MetadataSourceCounts::decode($detail['metadata_sources_json'] ?? null);
// The media manager's other names for the title, which the band lists behind an icon after its name.
$alternateTitles = $detailTextLists['media_manager']['alternate_titles'] ?? [];
$mediaId = Cast::toInt($detail['id'] ?? 0);
$titleName = Cast::toString($detail['title'] ?? '-');

// The title's kind names the type badge and the group and member words, so a music title
// reads Disc and Track rather than Season and Episode. A file with no kind has no badge.
$kind = MediaKind::fromTitleKind(Cast::toString($detail['kind'] ?? ''));
$isAlbum = $kind === MediaKind::Music;
$isMovie = $kind === MediaKind::Movie;
$mediaTypeLabel = $kind?->titleLabel() ?? '';
$groupTerm = $kind?->groupTerm() ?? '';
$memberTerm = $kind?->memberTerm() ?? '';
// A file with no title folder has no badge: a loose movie the scan has not placed, or a file
// without a title, such as a picture in an artist's folder.
$titlePath = trim(Cast::toString($detail['title_path'] ?? ''));
if ($titlePath === '') {
    $mediaTypeLabel = '';
}

$filePath = trim(Cast::toString($detail['file_path'] ?? ''));
$isFileView = $filePath !== '' && $filePath !== '-';
$folderPath = $isFileView ? dirname($filePath) : ($folderSummary !== null ? $folderSummary->path : $titlePath);
// A folder under the title whose files all fall in one volume is that volume's folder.
$isVolumeFolder = !$isFileView && $folderSummary !== null && $folderSummary->volume !== null
    && $folderSummary->path !== rtrim($titlePath, '/');
$mediaTitleId = $isFileView ? Cast::toInt($detail['media_title_id'] ?? 0) : $mediaId;

// The title commands' heading counts the files the folder commands cover, then the seasons or
// discs they fall in. Their write refusal is the title folder's library's, the one a folder row
// of that path would carry.
$titleCommandsSummary = CountFormatter::withNoun($titleFolderCounts['files'], 'file', 'files');
if ($groupTerm !== '' && $titleFolderCounts['volumes'] > 0) {
    $titleCommandsSummary .= ' in ' . CountFormatter::withNoun($titleFolderCounts['volumes'], strtolower($groupTerm), strtolower($groupTerm) . 's');
}
$titleWriteRefusal = $titlePath !== '' && $writePolicy !== null ? $writePolicy->verdictFor($titlePath)->refusal : null;

/** @var array<string, mixed> $mediaManagerDetails */
$mediaManagerDetails = is_array($detail['media_manager_details'] ?? null) ? $detail['media_manager_details'] : [];
/** @var array{available?: bool, url?: string, label?: string, type?: string} $mediaManagerLink */
$mediaManagerLink = is_array($detail['media_manager_link'] ?? null) ? $detail['media_manager_link'] : ['available' => false];

// An album's artist sits beside its title.
$artist = trim(Cast::toString($detail['artist'] ?? ''));
if ($artist === '') {
    $artist = trim(Cast::toString($detail['album_performer'] ?? ''));
}

// The code on line 2: `S01E09` for an episode, `S01E01-E02` for a double, a track's place
// on an album, and nothing for a movie.
/** @var list<array{volume?: int|null, number?: int|null, name?: string, release_date?: string, duration?: float|null, summary?: string, server_ids?: array<string, array{tvdb_id?: int|null, tmdb_id?: int|null, imdb_id?: string}>}> $entries */
$entries = is_array($detail['entries'] ?? null) ? array_values($detail['entries']) : [];
$entry = $entries[0] ?? null;
$code = '';
if ($kind === MediaKind::Series && $entry !== null && ($entry['number'] ?? null) !== null) {
    $code = sprintf('S%02dE%02d', Cast::toInt($entry['volume'] ?? 0), Cast::toInt($entry['number']));
    $last = $entries[count($entries) - 1];
    if (count($entries) > 1 && ($last['number'] ?? null) !== null) {
        $code .= sprintf('-E%02d', Cast::toInt($last['number']));
    }
} elseif ($isAlbum) {
    $trackPos = Cast::toInt($detail['track_position'] ?? 0);
    $trackTotal = Cast::toInt($detail['track_total'] ?? 0);
    $discPos = Cast::toInt($detail['disc_position'] ?? 0);
    // A disc number is noise on the 93% of albums that have one disc.
    $discPrefix = $discPos > 0 && Cast::toInt($detail['disc_total'] ?? 0) > 1 ? 'Disc ' . $discPos . ', ' : '';
    $code = $trackPos > 0 ? $discPrefix . 'Track ' . $trackPos . ($trackTotal > 0 ? ' / ' . $trackTotal : '') : '';
}
if ($isVolumeFolder && $folderSummary !== null) {
    $code = $kind === MediaKind::Series
        ? sprintf('S%02d', (int) $folderSummary->volume)
        : trim($groupTerm . ' ' . (int) $folderSummary->volume);
}

// The location on line 2. Short is the folders between the library's root and the title folder,
// each in a chip like the library's, then the title folder and the folders under it. Full is
// the whole folder. The library's name leads both in its chip.
$libraryName = trim(Cast::toString($detail['library_name'] ?? ''));
$locationParts = [];
if ($titlePath !== '' && str_starts_with($folderPath, $titlePath)) {
    $locationParts[] = basename($titlePath);
    foreach (explode('/', trim(substr($folderPath, strlen($titlePath)), '/')) as $part) {
        if ($part !== '') {
            $locationParts[] = $part;
        }
    }
} elseif ($folderPath !== '') {
    $locationParts[] = basename($folderPath);
}

// The content rating, from the title's merged details, then the media manager, then a server.
$contentRating = trim(Cast::toString($detail['certification'] ?? ''));
if ($contentRating === '') {
    $contentRating = trim(Cast::toString($mediaManagerDetails['certification'] ?? ''));
}

// Media-server panels (Plex / Jellyfin / Emby), generated from the media server types rather
// than written out per service. A server with no link for this title contributes nothing.
/** @var list<array{key: string, label: string, url: string, details: array<string, mixed>, matched: bool, rows: list<array{label: string, value?: string, valueHtml?: string}>, identity_rows: list<array{label: string, value?: string, valueHtml?: string}>, rating_rows: list<array{label: string, value?: string, valueHtml?: string}>, lists: list<array{label: string, values: list<string>}>}> $mediaServerPanels */
$mediaServerPanels = [];
$nfoIdConflicts = is_array($detail['nfo_id_conflicts'] ?? null) ? $detail['nfo_id_conflicts'] : [];
foreach (MediaServerService::cases() as $mediaServer) {
    $serviceKey = $mediaServer->value;
    /** @var array<string, mixed> $serverLink */
    $serverLink = is_array($detail[$serviceKey . '_link'] ?? null) ? $detail[$serviceKey . '_link'] : [];
    if (empty($serverLink['available']) || empty($serverLink['url'])) {
        continue;
    }
    /** @var array<string, mixed> $serverDetails */
    $serverDetails = is_array($detail[$serviceKey . '_details'] ?? null) ? $detail[$serviceKey . '_details'] : [];

    $serverGuid = trim(Cast::toString($serverDetails['guid'] ?? ''));
    // A GUID that is an internal handle has no value to a reader, so the identity row drops it.
    if ($mediaServer->isInternalGuid($serverGuid)) {
        $serverGuid = '';
    }
    if ($contentRating === '' && TitleSources::inUse(['details' => $serverDetails])) {
        $contentRating = trim(Cast::toString($serverDetails['content_rating'] ?? ''));
    }

    // The ids the server sends for the file's episode, and for each episode of a double one.
    $episodeIds = [];
    foreach (['tvdb_id', 'tmdb_id', 'imdb_id'] as $idColumn) {
        $episodeIds[$idColumn] = implode(', ', array_filter(array_map(
            static fn(array $held): string => trim(Cast::toString($held['server_ids'][$serviceKey][$idColumn] ?? '')),
            $entries,
        )));
    }

    $mediaServerPanels[] = [
        'key' => $serviceKey,
        'label' => $mediaServer->label(),
        'url' => Cast::toString($serverLink['url']),
        'details' => $serverDetails,
        'rows' => $availableRows([
            ['label' => 'Added', 'valueHtml' => $eventHtml($serverDetails['added_at'] ?? '')],
            ['label' => 'Source Updated', 'valueHtml' => $eventHtml($serverDetails['updated_at'] ?? '')],
            ['label' => 'Library', 'value' => trim(Cast::toString($serverDetails['section_title'] ?? ''))],
            ['label' => $mediaServer->remoteIdLabel(), 'value' => trim(Cast::toString($serverDetails['remote_id'] ?? ''))],
            ['label' => 'ID Conflict', 'value' => Cast::toString($nfoIdConflicts[$serviceKey] ?? '')],
            ['label' => 'Content Rating', 'value' => trim(Cast::toString($serverDetails['content_rating'] ?? ''))],
            ['label' => 'Originally Available', 'value' => MediaServerCalendarDay::of(Cast::toString($serverDetails['originally_available_at'] ?? ''))],
            ['label' => 'Studio', 'value' => trim(Cast::toString($serverDetails['studio'] ?? ''))],
            ['label' => $memberTerm !== '' ? $memberTerm . 's' : 'Items', 'value' => isset($serverDetails['leaf_count']) ? CountFormatter::format(Cast::toInt($serverDetails['leaf_count'])) : ''],
            ['label' => 'Seasons', 'value' => $kind === MediaKind::Series && isset($serverDetails['child_count']) ? CountFormatter::format(Cast::toInt($serverDetails['child_count'])) : ''],
            ['label' => 'Trailer', 'value' => is_bool($serverDetails['has_trailer'] ?? null) ? (($serverDetails['has_trailer'] ?? false) ? 'Available' : 'None') : ''],
            ['label' => 'Episode Order', 'value' => trim(Cast::toString($serverDetails['episode_order'] ?? ''))],
        ]),
        'identity_rows' => $availableRows([
            ['label' => $mediaServer->label() . ' Title', 'value' => trim(Cast::toString($serverDetails['title'] ?? ''))],
            ['label' => 'Sort Title', 'value' => trim(Cast::toString($serverDetails['title_sort'] ?? ''))],
            ['label' => 'Original Title', 'value' => trim(Cast::toString($serverDetails['original_title'] ?? ''))],
            ['label' => 'Artist', 'value' => trim(Cast::toString($serverDetails['artist_title'] ?? ''))],
            ['label' => 'GUID', 'value' => $serverGuid],
            ['label' => 'Episode TVDB ID', 'value' => $episodeIds['tvdb_id']],
            ['label' => 'Episode TMDB ID', 'value' => $episodeIds['tmdb_id']],
            ['label' => 'Episode IMDb ID', 'value' => $episodeIds['imdb_id']],
        ]),
        'rating_rows' => $availableRows([
            ['label' => 'Audience', 'value' => $rating($serverDetails['rating_audience'] ?? null)],
            ['label' => 'Critics', 'value' => $rating($serverDetails['rating_critic'] ?? null)],
            ['label' => 'IMDb', 'value' => $rating($serverDetails['rating_imdb'] ?? null)],
            ['label' => 'TMDB', 'value' => $rating($serverDetails['rating_tmdb'] ?? null)],
            ['label' => 'RT Critics', 'value' => $percent($serverDetails['rating_rt_critic'] ?? null)],
            ['label' => 'RT Audience', 'value' => $percent($serverDetails['rating_rt_audience'] ?? null)],
        ]),
        'lists' => array_values(array_filter([
            ['label' => 'Genres', 'values' => $detailTextLists[$serviceKey]['genres'] ?? []],
            ['label' => 'Labels', 'values' => $detailTextLists[$serviceKey]['labels'] ?? []],
            ['label' => 'Collections', 'values' => $detailTextLists[$serviceKey]['collections'] ?? []],
        ], static fn(array $list): bool => $list['values'] !== [])),
    ];
}

// Metadata providers (TMDB, TheTVDB), one source each after the media servers, generated from
// the payload's list. Each links to the title's page on the provider's site, which is also
// TheTVDB's attribution where its data shows.
/** @var list<array{key: string, label: string, url: string, details: array<string, mixed>, rows: list<array{label: string, value?: string, valueHtml?: string}>, identity_rows: list<array{label: string, value?: string, valueHtml?: string}>, rating_rows: list<array{label: string, value?: string, valueHtml?: string}>, lists: list<array{label: string, values: list<string>}>, links: list<array{label: string, url: string}>, trailers: list<array{label: string, url: string}>}> $providerPanels */
$providerPanels = [];
foreach (is_array($detail['metadata_providers'] ?? null) ? $detail['metadata_providers'] : [] as $provider) {
    if (!is_array($provider) || Cast::toString($provider['url'] ?? '') === '') {
        continue;
    }
    /** @var array<string, mixed> $providerDetails */
    $providerDetails = is_array($provider['details'] ?? null) ? $provider['details'] : [];
    $providerLabel = Cast::toString($provider['label'] ?? '');
    $matchMethod = Cast::toString($providerDetails['match_method'] ?? '');
    $matchSource = trim(Cast::toString($providerDetails['match_source'] ?? ''));
    $episodesNote = isset($providerDetails['episodes_at_number']) ? EpisodeFitText::sentence(
        Cast::toInt($providerDetails['episodes_at_number']),
        Cast::toInt($providerDetails['episodes_at_another'] ?? 0),
        Cast::toInt($providerDetails['episodes_without_match'] ?? 0),
        Cast::toInt($providerDetails['episodes_to_review'] ?? 0),
    ) : '';
    $orderName = trim(Cast::toString($providerDetails['episode_order_name'] ?? ''));
    if ($orderName !== '' && ($providerDetails['episode_order_fell_back'] ?? false) === true) {
        $orderName .= ', fell back from the chosen order';
    }
    $listValues = static fn(mixed $values): array => array_values(array_map(static fn(mixed $value): string => Cast::toString($value), is_array($values) ? $values : []));
    // The facts the provider keeps for the media table and its Details, which ProviderSourceFacts
    // names and formats, as rows, lists, and links of this source.
    $parts = static fn(string $key): array => array_values(array_filter(is_array($providerDetails[$key] ?? null) ? $providerDetails[$key] : [], is_array(...)));
    $factRows = static fn(string $key): array => array_map(
        static fn(array $part): array => ['label' => Cast::toString($part['label'] ?? ''), 'value' => Cast::toString($part['value'] ?? '')],
        $parts($key),
    );
    $factLists = static fn(string $key): array => array_map(
        static fn(array $part): array => ['label' => Cast::toString($part['label'] ?? ''), 'values' => $listValues($part['values'] ?? [])],
        $parts($key),
    );
    // A link of this source, such as its homepage or a trailer, is one only with a name and a web address.
    $webLinks = static fn(string $key): array => array_values(array_filter(array_map(
        static fn(array $part): array => ['label' => Cast::toString($part['label'] ?? ''), 'url' => Cast::toString($part['url'] ?? '')],
        $parts($key),
    ), static fn(array $link): bool => $link['label'] !== '' && preg_match('~^https?://~i', $link['url']) === 1));
    $providerPanels[] = [
        // The logo key, which names the provider's color token, or else its type.
        'key' => Cast::toString($provider['logo'] ?? '') !== '' ? Cast::toString($provider['logo']) : Cast::toString($provider['type'] ?? ''),
        'label' => $providerLabel,
        'url' => Cast::toString($provider['url']),
        'details' => $providerDetails,
        // The provider holds the title's record: a fetch filled it, and no confirmed record is gone.
        'matched' => trim(Cast::toString($providerDetails['fetched_at'] ?? '')) !== '' && trim(Cast::toString($providerDetails['gone_note'] ?? '')) === '',
        'rows' => $availableRows([
            ['label' => 'Fetched', 'valueHtml' => $eventHtml($providerDetails['fetched_at'] ?? '')],
            ['label' => 'Connection', 'value' => trim(Cast::toString($providerDetails['connection_name'] ?? ''))],
            ['label' => 'Requested Language', 'value' => trim(Cast::toString($providerDetails['asked_language'] ?? ''))],
            ['label' => 'Requested Country', 'value' => trim(Cast::toString($providerDetails['asked_country'] ?? ''))],
            ['label' => 'API Key', 'value' => is_bool($providerDetails['own_key'] ?? null) ? ($providerDetails['own_key'] ? 'Your own' : 'The one that comes with Tabularr') : ''],
            ['label' => 'Match Method', 'value' => $matchMethod . ($matchSource !== '' ? ' from ' . $matchSource : '')],
            // A match score runs from 0 to 1, so it shows as that number rather than as a rating.
            ['label' => 'Match Score', 'value' => is_numeric($providerDetails['match_score'] ?? null) ? number_format(Cast::toFloat($providerDetails['match_score']), 2) : ''],
            ['label' => 'ID Conflict', 'value' => trim(Cast::toString($providerDetails['id_conflict_note'] ?? ''))],
            ['label' => 'Status', 'value' => MediaDetailTitlePanel::status(Cast::toString($providerDetails['status'] ?? ''))],
            ['label' => 'Original Language', 'value' => trim(Cast::toString($providerDetails['original_language'] ?? ''))],
            ['label' => 'Certification', 'value' => trim(Cast::toString($providerDetails['certification'] ?? ''))],
            ['label' => 'Release Date', 'value' => trim(Cast::toString($providerDetails['release_date'] ?? ''))],
            ['label' => 'Runtime', 'value' => isset($providerDetails['duration']) ? $formatDuration(Cast::toFloat($providerDetails['duration'])) : ''],
            ['label' => 'Studio', 'value' => trim(Cast::toString($providerDetails['studio'] ?? ''))],
            ['label' => 'Collection', 'value' => trim(Cast::toString($providerDetails['collection'] ?? ''))],
            ['label' => 'Episode Order', 'value' => $orderName],
            ['label' => 'Episodes', 'value' => $episodesNote],
            // Record Gone says why the record is missing, so the older failure is not said twice.
            ['label' => 'Fetch Failure', 'value' => trim(Cast::toString($providerDetails['gone_note'] ?? '')) !== '' ? '' : trim(Cast::toString($providerDetails['failure'] ?? ''))],
            ...$factRows('facts'),
        ]),
        // A match a person confirmed whose record the provider no longer holds says so, with what to do.
        'lines' => trim(Cast::toString($providerDetails['gone_note'] ?? '')) === '' ? [] : [['tone' => StatusTone::Warning, 'text' => Cast::toString($providerDetails['gone_note']), 'advice' => MetadataProviderGoneMatches::ADVICE, 'href' => '']],
        'identity_rows' => $availableRows([
            ['label' => $providerLabel . ' Title', 'value' => trim(Cast::toString($providerDetails['title'] ?? ''))],
            ['label' => 'Original Title', 'value' => trim(Cast::toString($providerDetails['original_title'] ?? ''))],
            ['label' => 'Year', 'value' => isset($providerDetails['year']) ? Cast::toString($providerDetails['year']) : ''],
            ['label' => 'TVDB ID', 'value' => trim(Cast::toString($providerDetails['tvdb_id'] ?? ''))],
            ['label' => 'TMDB ID', 'value' => trim(Cast::toString($providerDetails['tmdb_id'] ?? ''))],
            ['label' => 'IMDb ID', 'value' => trim(Cast::toString($providerDetails['imdb_id'] ?? ''))],
            ...$factRows('fact_ids'),
        ]),
        'rating_rows' => $availableRows([
            ['label' => 'TMDB', 'value' => $rating($providerDetails['rating_tmdb'] ?? null)],
        ]),
        'lists' => array_values(array_filter([
            ['label' => 'Genres', 'values' => $listValues($providerDetails['genres'] ?? [])],
            ['label' => 'Origin Countries', 'values' => $listValues($providerDetails['origin_countries'] ?? [])],
            ['label' => 'Spoken Languages', 'values' => $listValues($providerDetails['spoken_languages'] ?? [])],
            ...$factLists('fact_lists'),
            ...$factLists('detail_lists'),
        ], static fn(array $list): bool => $list['values'] !== [])),
        'links' => $webLinks('links'),
        // A trailer with no web address has an empty one and shows as text in the same list.
        'trailers' => array_values(array_filter(array_map(
            static fn(array $part): array => ['label' => Cast::toString($part['label'] ?? ''), 'url' => Cast::toString($part['url'] ?? '')],
            $parts('trailers'),
        ), static fn(array $link): bool => $link['label'] !== '' && ($link['url'] === '' || preg_match('~^https?://~i', $link['url']) === 1))),
    ];
}

// NFO files, the last source, with a sentence per thing worth knowing about them. They are no site.
$nfo = is_array($detail['nfo'] ?? null) ? $detail['nfo'] : null;
$nfoPanels = [];
if ($nfo !== null) {
    /** @var array<string, mixed> $nfoDetails */
    $nfoDetails = is_array($nfo['details'] ?? null) ? $nfo['details'] : [];
    /** @var array<string, mixed> $nfoFile */
    $nfoFile = is_array($nfo['file'] ?? null) ? $nfo['file'] : [];
    $nfoConflicts = array_intersect_key($nfoIdConflicts, array_flip([MetadataProviderAnchor::FOLDER_SOURCE, ...ConnectionRole::MetadataProvider->types()]));
    $nfoNames = static fn(string $key): array => array_values(array_map(Cast::toString(...), is_array($nfoDetails[$key] ?? null) ? $nfoDetails[$key] : []));
    $nfoPanels[] = [
        'key' => MetadataSource::NFO,
        'label' => MetadataSource::from(MetadataSource::NFO)->label(),
        'url' => '',
        'details' => $nfoDetails,
        'lines' => is_array($nfo['lines'] ?? null) ? array_values($nfo['lines']) : [],
        'preview' => ['id' => Cast::toInt($nfoFile['media_file_id'] ?? 0), 'name' => Cast::toString($nfoFile['name'] ?? '')],
        'rows' => $availableRows([
            ['label' => 'File', 'value' => Cast::toString($nfoFile['name'] ?? '')],
            ['label' => 'ID Conflict', 'value' => implode(' ', array_map(Cast::toString(...), $nfoConflicts))],
            ['label' => 'Read', 'valueHtml' => $eventHtml($nfoFile['read_at'] ?? '')],
            ['label' => 'Status', 'value' => MediaDetailTitlePanel::status(Cast::toString($nfoDetails['status'] ?? ''))],
            ['label' => 'Certification', 'value' => trim(Cast::toString($nfoDetails['certification'] ?? ''))],
            ['label' => 'Release Date', 'value' => trim(Cast::toString($nfoDetails['release_date'] ?? ''))],
            ['label' => 'Runtime', 'value' => isset($nfoDetails['duration']) ? $formatDuration(Cast::toFloat($nfoDetails['duration'])) : ''],
            ['label' => 'Studio', 'value' => trim(Cast::toString($nfoDetails['studio'] ?? ''))],
            ['label' => 'Label', 'value' => trim(Cast::toString($nfoDetails['record_label'] ?? ''))],
            ['label' => 'Album Type', 'value' => trim(Cast::toString($nfoDetails['album_type'] ?? ''))],
            ['label' => 'Collection', 'value' => trim(Cast::toString($nfoDetails['collection'] ?? ''))],
            ['label' => 'Episode Order', 'value' => trim(Cast::toString($nfoDetails['episode_order'] ?? ''))],
            ['label' => 'Edition', 'value' => trim(Cast::toString($nfoDetails['edition'] ?? ''))],
            ['label' => 'Source', 'value' => trim(Cast::toString($nfoDetails['release_source'] ?? ''))],
            ['label' => 'Original File Name', 'value' => trim(Cast::toString($nfoDetails['original_file_name'] ?? ''))],
            ['label' => 'User Note', 'value' => trim(Cast::toString($nfoDetails['user_note'] ?? ''))],
        ]),
        'identity_rows' => $availableRows([
            ['label' => 'NFO Title', 'value' => trim(Cast::toString($nfoDetails['title'] ?? ''))],
            ['label' => 'Artist', 'value' => trim(Cast::toString($nfoDetails['artist'] ?? ''))],
            ['label' => 'Original Title', 'value' => trim(Cast::toString($nfoDetails['original_title'] ?? ''))],
            ['label' => 'English Title', 'value' => trim(Cast::toString($nfoDetails['english_title'] ?? ''))],
            ['label' => 'Local Title', 'value' => trim(Cast::toString($nfoDetails['local_title'] ?? ''))],
            ['label' => 'Sort Title', 'value' => trim(Cast::toString($nfoDetails['title_sort'] ?? ''))],
            ['label' => 'Year', 'value' => isset($nfoDetails['year']) ? Cast::toString($nfoDetails['year']) : ''],
            ['label' => 'TVDB ID', 'value' => trim(Cast::toString($nfoDetails['tvdb_id'] ?? ''))],
            ['label' => 'TMDB ID', 'value' => trim(Cast::toString($nfoDetails['tmdb_id'] ?? ''))],
            ['label' => 'IMDb ID', 'value' => trim(Cast::toString($nfoDetails['imdb_id'] ?? ''))],
            ['label' => 'TVmaze ID', 'value' => trim(Cast::toString($nfoDetails['tvmaze_id'] ?? ''))],
            ['label' => 'MusicBrainz Artist ID', 'value' => trim(Cast::toString($nfoDetails['musicbrainz_artist_id'] ?? ''))],
            ['label' => 'MusicBrainz Release Group ID', 'value' => trim(Cast::toString($nfoDetails['musicbrainz_release_group_id'] ?? ''))],
            ['label' => 'MusicBrainz Release ID', 'value' => trim(Cast::toString($nfoDetails['musicbrainz_release_id'] ?? ''))],
        ]),
        'rating_rows' => $availableRows([
            ['label' => 'IMDb', 'value' => $rating($nfoDetails['rating_imdb'] ?? null)],
            ['label' => 'TMDB', 'value' => $rating($nfoDetails['rating_tmdb'] ?? null)],
            ['label' => 'Metacritic', 'value' => $rating($nfoDetails['rating_metacritic'] ?? null)],
            ['label' => 'RT Critics', 'value' => $percent($nfoDetails['rating_rt_critic'] ?? null)],
            ['label' => 'RT Audience', 'value' => $percent($nfoDetails['rating_rt_audience'] ?? null)],
        ]),
        'lists' => array_values(array_filter([
            ['label' => 'Genres', 'values' => $nfoNames('genres')],
            ['label' => 'Styles', 'values' => $nfoNames('styles')],
            ['label' => 'Countries', 'values' => $nfoNames('countries')],
            ['label' => 'Tags', 'values' => $nfoNames('tags')],
            ['label' => 'Languages', 'values' => $nfoNames('languages')],
        ], static fn(array $list): bool => $list['values'] !== [])),
    ];
}

// The media manager, as one more source, first in every list.
$hasMediaManager = !empty($mediaManagerLink['available']) && !empty($mediaManagerLink['url']);
$mediaManagerKey = strtolower(Cast::toString($mediaManagerLink['type'] ?? 'servarr'));
$mediaManagerLabel = trim(Cast::toString($mediaManagerLink['label'] ?? ''));
$mediaManagerLabel = $mediaManagerLabel !== '' ? $mediaManagerLabel : 'Media Manager';
$mediaManagerTagLabels = is_array($mediaManagerDetails['tag_labels'] ?? null)
    ? array_values(array_filter(array_map(static fn(mixed $value): string => trim(Cast::toString($value)), $mediaManagerDetails['tag_labels']), static fn(string $label): bool => $label !== ''))
    : [];
$mediaManagerSource = null;
// Why a series Sonarr holds has no TheTVDB ID, as a line that wraps under the facts.
$managerTvdbNote = MediaDetailTitlePanel::managerTvdbNote($mediaManagerDetails, $kind, $mediaManagerLabel);
if ($hasMediaManager) {
    $mediaManagerSource = [
        'key' => $mediaManagerKey,
        'label' => $mediaManagerLabel,
        'url' => Cast::toString($mediaManagerLink['url'] ?? ''),
        'details' => $mediaManagerDetails,
        'lines' => $managerTvdbNote === '' ? [] : [['tone' => StatusTone::Neutral, 'text' => $managerTvdbNote, 'href' => '']],
        'rows' => $availableRows([
            ['label' => 'Added', 'valueHtml' => $eventHtml($mediaManagerDetails['added_at'] ?? '')],
            ['label' => 'Source Updated', 'valueHtml' => $eventHtml($mediaManagerDetails['updated_at'] ?? '')],
            ['label' => 'Connection', 'value' => trim(Cast::toString($mediaManagerDetails['connection_name'] ?? ''))],
            ['label' => 'Source ID', 'value' => isset($mediaManagerDetails['title_id']) ? Cast::toString($mediaManagerDetails['title_id']) : ''],
            ['label' => 'ID Conflict', 'value' => Cast::toString($nfoIdConflicts[MetadataSource::SERVARR] ?? '')],
            ['label' => $isAlbum ? 'Artist Status' : 'Status', 'value' => MediaDetailTitlePanel::status(Cast::toString($mediaManagerDetails['status'] ?? ''))],
            ['label' => 'Monitored', 'value' => is_bool($mediaManagerDetails['monitored'] ?? null) ? (($mediaManagerDetails['monitored'] ?? false) ? 'Yes' : 'No') : ''],
            ['label' => 'Quality Profile', 'value' => trim(Cast::toString($mediaManagerDetails['quality_profile'] ?? ''))],
            ['label' => 'Certification', 'value' => trim(Cast::toString($mediaManagerDetails['certification'] ?? ''))],
            ['label' => 'Release Date', 'value' => trim(Cast::toString($mediaManagerDetails['release_date'] ?? ''))],
            ['label' => 'Home Release', 'value' => trim(Cast::toString($mediaManagerDetails['home_release_date'] ?? ''))],
            ['label' => 'Collection', 'value' => trim(Cast::toString($mediaManagerDetails['collection'] ?? ''))],
            ['label' => 'Runtime', 'value' => isset($mediaManagerDetails['duration']) ? $formatDuration(Cast::toFloat($mediaManagerDetails['duration'])) : ''],
            ['label' => 'Episode Order', 'value' => trim(Cast::toString($mediaManagerDetails['episode_order_name'] ?? ''))],
            ['label' => 'Metadata Language', 'value' => trim(Cast::toString($mediaManagerDetails['metadata_language'] ?? ''))],
        ]),
        // The source's own names for this title, read against each other, with the title slug
        // standing in for a server GUID as Servarr's stable handle.
        'identity_rows' => $availableRows([
            ['label' => $mediaManagerLabel . ' Title', 'value' => trim(Cast::toString($mediaManagerDetails['title'] ?? ''))],
            ['label' => 'Sort Title', 'value' => trim(Cast::toString($mediaManagerDetails['sort_title'] ?? ''))],
            ['label' => 'Original Title', 'value' => trim(Cast::toString($mediaManagerDetails['original_title'] ?? ''))],
            ['label' => 'Alternate Titles', 'valueHtml' => $nameLines($detailTextLists['media_manager']['alternate_titles'] ?? [])],
            ['label' => 'Translated Titles', 'valueHtml' => $nameLines($detailTextLists['media_manager']['translated_titles'] ?? [])],
            ['label' => 'Title Slug', 'value' => trim(Cast::toString($mediaManagerDetails['title_slug'] ?? ''))],
            ['label' => 'TVDB ID', 'value' => $managerTvdbNote === '' ? '' : 'None'],
        ]),
        'rating_rows' => $availableRows([
            ['label' => 'IMDb', 'value' => $rating($mediaManagerDetails['rating_imdb'] ?? null)],
            ['label' => 'TMDB', 'value' => $rating($mediaManagerDetails['rating_tmdb'] ?? null)],
            ['label' => 'Community', 'value' => $rating($mediaManagerDetails['rating_community'] ?? null)],
            ['label' => 'Metacritic', 'value' => $rating($mediaManagerDetails['rating_metacritic'] ?? null)],
            ['label' => 'RT Critics', 'value' => $percent($mediaManagerDetails['rating_rt_critic'] ?? null)],
        ]),
        'lists' => array_values(array_filter([
            ['label' => 'Genres', 'values' => $detailTextLists['media_manager']['genres'] ?? []],
            ['label' => 'Tags', 'values' => $mediaManagerTagLabels],
        ], static fn(array $list): bool => $list['values'] !== [])),
    ];
}

/** @var list<array{key: string, label: string, url: string, details: array<string, mixed>, rows: list<array{label: string, value?: string, valueHtml?: string}>, identity_rows: list<array{label: string, value?: string, valueHtml?: string}>, rating_rows: list<array{label: string, value?: string, valueHtml?: string}>, lists: list<array{label: string, values: list<string>}>, links?: list<array{label: string, url: string}>}> $sources */
$sources = $mediaManagerSource !== null ? [$mediaManagerSource, ...$mediaServerPanels, ...$providerPanels, ...$nfoPanels] : [...$mediaServerPanels, ...$providerPanels, ...$nfoPanels];
// The sources with a page of their own, which NFO files have not.
$linkedSources = array_values(array_filter($sources, static fn(array $source): bool => $source['url'] !== ''));
// A server that is turned off is asked nothing, so it has no locks to show and no chip on the band.
$serversInUse = array_values(array_filter($mediaServerPanels, static fn(array $panel): bool => TitleSources::inUse($panel)));
$lockSources = array_map(static fn(array $panel): string => $panel['key'], $serversInUse);
// The band's connection chips leave the metadata providers out, since each provider's site
// has an ID chip under them, which carries the provider's dot instead.
$bandSources = $mediaManagerSource !== null && TitleSources::inUse($mediaManagerSource) ? [$mediaManagerSource, ...$serversInUse] : $serversInUse;

// The ratings, of which the band shows the first two.
$ratings = TitleSources::ratings($sources);

// The sites. TVDB, TMDB, IMDb and MusicBrainz are chips on the band, and every site is a row in Links.
$sites = TitleSources::sites($detail);
$idChips = array_values(array_filter($sites, static fn(array $site): bool => $site['chip']));

// The title's page in each source the Metadata line names, where the app knows one: the media manager's,
// each media server's, each provider's record, else the provider's page of the title's ID, and MusicBrainz's.
$metadataPages = [];
if ($mediaManagerSource !== null) {
    $metadataPages[$mediaManagerSource['key']] = $mediaManagerSource['url'];
}
foreach ($mediaServerPanels as $panel) {
    $metadataPages[$panel['key']] = $panel['url'];
}
foreach (is_array($detail['metadata_providers'] ?? null) ? $detail['metadata_providers'] : [] as $provider) {
    if (is_array($provider) && Cast::toString($provider['url'] ?? '') !== '') {
        $metadataPages[Cast::toString($provider['type'] ?? '')] ??= Cast::toString($provider['url']);
    }
}
// A title with no row of a metadata provider still has its page there when an ID chip links to the
// page the provider's own descriptor builds from that ID. A provider's ID that a person marked the
// title as not on is the media manager's, and no page of the title.
foreach (is_array($detail['external_links'] ?? null) ? $detail['external_links'] : [] as $externalLink) {
    if (!is_array($externalLink) || Cast::toString($externalLink['named_by'] ?? '') !== '' || Cast::toString($externalLink['url'] ?? '') === '') {
        continue;
    }
    foreach (ConnectionRole::MetadataProvider->types() as $providerType) {
        if (MetadataProviderTitlePage::url($providerType, $kind?->titleKind() ?? '', Cast::toString($externalLink['id'] ?? '')) === Cast::toString($externalLink['url'])) {
            $metadataPages[$providerType] ??= Cast::toString($externalLink['url']);
        }
    }
}
$musicBrainzPages = [];
foreach (is_array($detail['musicbrainz_links'] ?? null) ? $detail['musicbrainz_links'] : [] as $musicBrainzLink) {
    if (is_array($musicBrainzLink) && Cast::toString($musicBrainzLink['url'] ?? '') !== '') {
        $musicBrainzPages[Cast::toString($musicBrainzLink['entity'] ?? '')] = Cast::toString($musicBrainzLink['url']);
    }
}
$musicBrainzPage = $musicBrainzPages['release_group'] ?? $musicBrainzPages['release'] ?? $musicBrainzPages['artist'] ?? '';
if ($musicBrainzPage !== '') {
    $metadataPages['musicbrainz'] = $musicBrainzPage;
}
// The names the band's Metadata line shows, which the sheet repeats under the tabs when the band has no room.
$metadataNames = MetadataSourcesLine::names($metadataSources, $metadataPages);

// The tabs, in their fixed order. A file shows File and its Tracks, then its title's Episodes or
// Tracklist. A folder shows Files and the Totals of its Tracks under the same two tabs, then
// the same Episodes or Tracklist, so each tab keeps its name and place as the panel moves
// between a title's folders and files, and the sheet reopens at the same place. Counts ride on
// Episodes, Files and Cast, and Summaries on the Tabs hides them with the summaries.
$hasTracks = $isFileView && $filePanels !== null && $filePanels->hasMediaInfo();
$hasFolderFiles = !$isFileView && $mediaTitleId > 0 && $folderSummary !== null && $folderSummary->fileCount > 0;
$memberListLabel = $mediaTitleId > 0 ? ($kind?->memberListLabel() ?? '') : '';
$castCount = $mediaTitleId > 0 ? Cast::toInt($detail['cast_count'] ?? 0) : 0;
$libraryId = Cast::toInt($detail['library_id'] ?? 0);
$tabs = ['overview' => 'Overview'];
$tabCounts = [];
if ($isFileView) {
    $tabs['file'] = 'File';
} elseif ($hasFolderFiles && $folderSummary !== null) {
    $tabs['file'] = 'Files';
    $tabCounts['file'] = $folderSummary->allFileCount > 0 ? $folderSummary->allFileCount : $folderSummary->fileCount;
}
if ($hasTracks || $hasFolderFiles) {
    $tabs['tracks'] = 'Tracks';
}
if ($memberListLabel !== '') {
    $tabs['members'] = $memberListLabel;
    $memberCount = Cast::toInt($detail[$isAlbum ? 'track_total' : 'episode_count'] ?? 0);
    if ($memberCount > 0) {
        $tabCounts['members'] = $memberCount;
    }
}
if ($kind === MediaKind::Series && $mediaTitleId > 0) {
    $tabs['order'] = 'Order';
}
if ($sources !== []) {
    $tabs['sources'] = 'Sources';
}
if ($castCount > 0) {
    $tabs['cast'] = 'Cast';
    $tabCounts['cast'] = $castCount;
}
if ($mediaTitleId > 0) {
    $tabs['tags'] = 'Tags';
}
if ($linkedSources !== [] || $sites !== []) {
    $tabs['links'] = 'Links';
}

// The tab summaries: the file's size and runtime, and what its tracks hold.
$fileSize = Cast::toInt($detail['file_size'] ?? 0);
$runtime = $formatDuration(Cast::toFloat($detail['duration'] ?? 0));
// Each summary is the parts of its line, which the tab sets apart by a gap.
$fileSummary = array_values(array_filter([$fileSize > 0 ? $formatBytes($fileSize) : '', $runtime]));
$tracksSummary = [];
if ($hasTracks && $filePanels !== null) {
    $audio = $filePanels->audioTracks;
    $defaultAudio = $audio[0] ?? null;
    foreach ($audio as $track) {
        if (in_array('Default', $track['flags'], true)) {
            $defaultAudio = $track;
            break;
        }
    }
    $audioPart = '';
    if ($defaultAudio !== null) {
        $language = trim((string) preg_replace('/^#\d+\s*/', '', explode(',', $defaultAudio['label'])[0]));
        $audioPart = trim($language . ' ' . explode(',', $defaultAudio['value'])[0]);
        if (count($audio) > 1) {
            $audioPart .= ' +' . (count($audio) - 1);
        }
    }
    $subtitleCount = count($filePanels->subtitleTracks);
    $tracksSummary = array_values(array_filter([
        $filePanels->videoLabel,
        $audioPart,
        $subtitleCount > 0 ? CountFormatter::withNoun($subtitleCount, 'subtitle', 'subtitles') : '',
    ]));
}
if ($hasFolderFiles && $folderSummary !== null) {
    $fileSummary = array_values(array_filter([
        $folderSummary->size > 0 ? $formatBytes($folderSummary->size) : '',
        $formatDuration($folderSummary->duration),
    ]));
    $tracksSummary = array_values(array_filter([$folderSummary->video, $folderSummary->audio]));
}
?>
<?php /*
    No live region: every row replaces the section whole, which a live region never announces,
    so one here spoke only what changes inside it, each pane as it loads.
*/ ?>
<section class="media-detail"
         tabindex="-1"
         data-detail-view="<?= $isFileView ? 'file' : 'title'; ?>"
         data-kind="<?= ViewEscape::escape($kind?->titleKind() ?? ''); ?>"
         data-group-term="<?= ViewEscape::escape($groupTerm); ?>"
         data-member-term="<?= ViewEscape::escape($memberTerm); ?>"
         data-media-title-id="<?= $mediaTitleId; ?>"
        <?php if ($isFileView): ?>
            data-media-file-id="<?= $mediaId; ?>"
            data-target-path="<?= ViewEscape::path($filePath); ?>"
        <?php else: ?>
            data-title-id="<?= $mediaId; ?>"
        <?php endif; ?>>
    <?php // The artwork and its shade are clipped to the band's corners in a layer of their own, so the band's menus can hang outside it.?>
    <div class="media-detail__clip" aria-hidden="true">
        <?php // The hidden image tries the backdrop's images in turn, and a failed one hands the backdrop to the next.?>
        <div class="media-detail__backdrop" style="background-image:url(<?= ViewEscape::escape($backdropFirst['url']) ?>);"<?= $backdropFirst['look'] !== TitleBackdrop::LOOK_ART ? ' data-backdrop="' . ViewEscape::escape($backdropFirst['look']) . '"' : '' ?>>
            <?php if (count($backdropImages) > 1): ?>
                <?php
                $probeUrl = $backdropFirst['url'];
                $probeNext = array_slice($backdropImages, 1);
                require __DIR__ . '/backdrop-probe.php';
                ?>
            <?php endif; ?>
        </div>
        <div class="media-detail__shade"></div>
    </div>
    <?php require __DIR__ . '/media-detail/band.php'; ?>
    <?php require __DIR__ . '/media-detail/sheet.php'; ?>
</section>
