<?php

declare(strict_types=1);

/**
 * Records contract fixtures for the external integrations (Sonarr, Radarr, Lidarr, Plex,
 * Jellyfin and Emby) against the live local instances, and writes them under
 * `tests/Fixtures/Contracts/<product>/`.
 *
 * This script is never part of a test run
 *
 * It is invoked by hand, by someone who has those servers reachable. `composer test`
 * replays what it committed and never touches a network. Re-run it after a product
 * upgrade: shape drift then shows up as a fixture diff in `git status`, which is the
 * entire point of committing the recordings.
 *
 *   php tools/record-integration-fixtures.php                 # every product with a connection
 *   php tools/record-integration-fixtures.php --product=plex --product=lidarr
 *   php tools/record-integration-fixtures.php --dry-run       # record and report, write nothing
 *   php tools/record-integration-fixtures.php --product=themoviedb --case=title-movie-details
 *                                                             # one case, every other file kept
 *
 * How it records
 *
 * Through {@see \Tests\Support\Contracts\RecordingHttpClient}, which wraps the container's
 * own transport and is handed to the real client classes. So what lands in a fixture is
 * literally the request `ServarrItemClient` / `PlexApiClient` / `JellyfinFamilyApiClient`
 * made and the body the server answered, the recorder never composes a URL of its own,
 * and therefore cannot record a URL that has drifted from the one production builds.
 *
 * Credentials and base URLs come from {@see ConnectionRegistry}; nothing here reads
 * config.json. A TMDB or TheTVDB connection that holds no key of its own sends the build's key, as
 * a stamped package does, read in memory from the key file `TABULARR_PROVIDER_KEYS` names, the one
 * `deploy/stamp-provider-keys.php` stamps from, so no key is written to a config or printed.
 * Everything is then redacted
 * ({@see \Tests\Support\Contracts\FixtureRedactor}), trimmed
 * ({@see \Tests\Support\Contracts\FixtureSampler}) and leak-checked before it is written,
 * a fixture whose bytes still contain an API key, a real host or a real media root is
 * refused, not written and warned about.
 *
 * Why it lives in tools/ and reaches into tests/
 *
 * The fixture format is a test concern and lives with the tests that consume it, under
 * `Tests\Support\Contracts`, one definition of the envelope, the redaction rules and the
 * replay key, shared by writer and reader. This script is the operator's end of it: an
 * argument parser, the list of cases, and the ids it discovers to fill them. `tools/` is
 * outside PHPStan's analyzed paths; everything with logic worth checking is on the other
 * side of that line, in `tests/Support/Contracts`, where it is analyzed and unit-tested.
 */

use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\Support\JellyfinFamilyAuth;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\DetailsKept;
use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\LidarrTrackClient;
use App\Connections\Servarr\Clients\LidarrTrackFileClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Clients\ServarrQualityProfileClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Clients\SonarrEpisodeClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Tmdb\TmdbClient;
use App\Connections\Tmdb\TmdbCredential;
use App\Connections\Tmdb\TmdbEpisodes;
use App\Connections\Tmdb\TmdbTitleMapper;
use App\Connections\Tmdb\TmdbTitles;
use App\Connections\Tvdb\TvdbClient;
use App\Connections\Tvdb\TvdbCredential;
use App\Connections\Tvdb\TvdbEpisodes;
use App\Connections\Tvdb\TvdbLocale;
use App\Connections\Tvdb\TvdbTitles;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\MetadataProviderPass;
use App\MetadataProvider\MetadataProviderRateLimiters;
use App\MetadataProvider\MetadataProviderRequests;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Repositories\MetadataProviderTokenRepository;
use Tests\Support\Contracts\CaseRecorder;
use Tests\Support\Contracts\ContractFixtureLibrary;
use Tests\Support\Contracts\FixtureNameAnonymizer;
use Tests\Support\Contracts\FixtureSampler;
use Tests\Support\Contracts\RecordingHttpClient;

// Recording stages every product before writing any of it, so the whole run - six
// products, a capped catalog prefix each for the *arr trio, and production-sized listing
// pages - is resident at once. That is a few hundred megabytes on the reference library and
// well past the CLI default. This is an operator tool run by hand, not a worker.
ini_set('memory_limit', '2G');

require __DIR__ . '/../bin/_cli_bootstrap.php';

if (!class_exists(ContractFixtureLibrary::class)) {
    fwrite(STDERR, "The fixture format lives in tests/; run `composer install` with dev dependencies.\n");
    exit(1);
}

// Options

$wantedProducts = [];
$wantedCases = [];
$dryRun = false;
$extraRoots = [];
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--dry-run') {
        $dryRun = true;
        continue;
    }
    if (str_starts_with($arg, '--product=')) {
        $wantedProducts[] = strtolower(substr($arg, 10));
        continue;
    }
    if (str_starts_with($arg, '--case=')) {
        $wantedCases[] = substr($arg, 7);
        continue;
    }
    if (str_starts_with($arg, '--path-root=')) {
        [$real, $placeholder] = array_pad(explode('=', substr($arg, 12), 2), 2, '');
        if ($real !== '' && $placeholder !== '') {
            $extraRoots[$real] = $placeholder;
        }
        continue;
    }
    fwrite(STDERR, "Unknown option: {$arg}\n");
    exit(1);
}
$products = $wantedProducts === [] ? ContractFixtureLibrary::PRODUCTS : $wantedProducts;

// Bootstrap parses $GLOBALS['argv'] as application options and exits on one it does not
// know (App\Config\Cli\CliArgsParser). This script's flags are its own, so they are
// consumed here and the array is handed on holding only the script name.
$GLOBALS['argv'] = [$argv[0]];
$_SERVER['argv'] = [$argv[0]];
$_SERVER['argc'] = 1;

// Boot

[$bootstrap, $container] = cli_boot();

/** @var ConnectionRegistry $connections */
$connections = $container->get(ConnectionRegistry::class);
/** @var LibraryRegistry $libraries */
$libraries = $container->get(LibraryRegistry::class);
/** @var LoggerInterface $logger */
$logger = $container->get(LoggerInterface::class);
/** @var HttpClient $transport */
$transport = $container->get(HttpClient::class);

$recording = new RecordingHttpClient($transport);
$recordedAt = gmdate('c');

// Redaction inputs, all from registries

/** @var array<string, string> $hosts real base URL => canonical fixture base URL */
$hosts = [];
/** @var list<string> $secrets */
$secrets = [];
/** @var array<string, Connection> $connectionByProduct */
$connectionByProduct = [];

$buildKeys = build_provider_keys();
foreach (ContractFixtureLibrary::PRODUCTS as $product) {
    $connection = $connections->getEnabledConnections($product)[0] ?? null;
    if ($connection === null) {
        continue;
    }
    if (!$connection->hasUsableApiKey() && ($buildKeys[$product] ?? '') !== '') {
        $connection = new Connection(
            $connection->id,
            $connection->name,
            $connection->type,
            $connection->enabled,
            $connection->address,
            $connection->port,
            $connection->ssl,
            $connection->baseUrl,
            $buildKeys[$product],
            $connection->webUrl,
            $connection->pathMappings,
            $connection->scanRequests,
            $connection->allowedChanges,
        );
    }
    $connectionByProduct[$product] = $connection;
    $baseUrl = $connections->buildConnectionBaseUrl($connection);
    if ($baseUrl !== '') {
        $hosts[$baseUrl] = ContractFixtureLibrary::baseUrl($product);
    }
    // The bare address as well: a payload can name the host without its scheme or port
    // (`LocalAddress`, an artwork URL), and the base-url rewrite would not see it. The
    // longer scheme-and-port form still wins, because substitutions run longest-first.
    if (trim($connection->address) !== '') {
        $hosts[trim($connection->address)] ??= ContractFixtureLibrary::HOST_PLACEHOLDER;
    }
    if ($connection->hasUsableApiKey()) {
        $secrets[] = $connection->apiKey;
    }
    foreach ($connection->pathMappings as $mapping) {
        foreach ([$mapping['remote'], $mapping['local']] as $root) {
            if (trim($root) !== '') {
                $extraRoots[$root] ??= ContractFixtureLibrary::MEDIA_ROOT;
            }
        }
    }
}

$pathRoots = media_roots($libraries) + $extraRoots;

/** Strings that must not survive into a committed file, whatever the redactor did. */
$forbidden = [...$secrets, ...array_keys($hosts), ...array_keys($pathRoots)];

$substitutions = [];
foreach ($secrets as $secret) {
    $substitutions[$secret] = '[redacted]';
}
foreach ($hosts as $real => $canonical) {
    $substitutions[$real] = $canonical;
}

$anonymizer = new FixtureNameAnonymizer(array_keys($pathRoots));

echo "Recording contract fixtures\n";
echo '  products: ' . implode(', ', $products) . "\n";
echo '  path roots: ' . (count($pathRoots) === 0 ? '(none)' : implode(', ', array_keys($pathRoots))) . "\n";
echo '  target: ' . ContractFixtureLibrary::root() . ($dryRun ? "  (dry run)\n" : "\n");

$report = static function (string $line): void {
    echo $line . "\n";
};

/** @var array<string, CaseRecorder> $recorders */
$recorders = [];

// -- Pass one: record and stage, harvesting names as they arrive ----------------------
foreach ($products as $product) {
    $connection = $connectionByProduct[$product] ?? null;
    if ($connection === null) {
        echo "\n[{$product}] no enabled connection - skipped\n";
        continue;
    }

    echo "\n[{$product}] {$connection->name}\n";
    $baseUrl = $connections->buildConnectionBaseUrl($connection);

    $recorder = new CaseRecorder(
        $product,
        $recording,
        $substitutions,
        $pathRoots,
        new FixtureSampler(),
        $recordedAt,
        $forbidden,
        $dryRun,
        $anonymizer,
        $report,
        null,
        $wantedCases,
    );
    $recorders[$product] = $recorder;

    match (true) {
        in_array($product, ['sonarr', 'radarr', 'lidarr'], true) => record_servarr(
            $product,
            $recorder,
            $recording,
            $logger,
            $baseUrl,
            $connection->apiKey,
        ),
        $product === 'plex' => record_plex($recorder, $recording, $logger, $baseUrl, $connection->apiKey),
        $product === 'themoviedb' => record_tmdb($recorder, $recording, $logger, $connection),
        $product === 'thetvdb' => record_tvdb($recorder, $recording, $logger, $connection, $container),
        default => record_jellyfin_family($recorder, $recording, $logger, $baseUrl, $connection->apiKey),
    };
}

// -- Pass two: write, now that the name map covers every product ----------------------
//
// Nothing was written above. A user's Sonarr and their Plex hold the same
// shows, so a title first harvested from the last product recorded has to be substituted
// in the first product's files too.
$written = 0;
$duplicates = 0;
$pruned = 0;
$failures = [];

foreach ($recorders as $product => $recorder) {
    echo "\n[{$product}] writing\n";
    $recorder->flush();
    $pruned += count($recorder->prune());
    $written += $recorder->written();
    $duplicates += $recorder->duplicates();
    $failures = [...$failures, ...$recorder->failures()];
}

if (!$dryRun && $written > 0) {
    // Only the pseudonyms that survived into a committed file are published. The
    // anonymizer mints one per name it saw, and it sees whole production-sized pages while
    // the sampler keeps a few items from each, so most mints are for records nobody
    // committed. Publishing those would bulk out the allowlist with entries no fixture can
    // ever match, and would say how many titles the run walked.
    $committed = '';
    foreach ($recorders as $recorder) {
        foreach ($recorder->builtFixtures() as $fixture) {
            $committed .= (string) json_encode($fixture->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
    }
    // Matched on the JSON-ESCAPED head of each pseudonym, not the raw whole. A name
    // holding a quote reaches the file as `\"…\"`, and a long overview reaches it
    // truncated by the sampler - both would look absent, and the inventory test would then
    // report a perfectly good pseudonym as a real name that got through.
    $pseudonyms = array_values(array_filter(
        $anonymizer->pseudonyms(),
        static function (string $pseudonym) use ($committed): bool {
            $escaped = trim((string) json_encode($pseudonym, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), '"');

            return str_contains($committed, mb_substr($escaped, 0, 150));
        },
    ));

    // A run narrowed by --product or --case rewrote only its own files, so the names the other
    // committed files hold stay listed.
    if ($wantedProducts !== [] || $wantedCases !== []) {
        $pseudonyms = array_values(array_unique([...ContractFixtureLibrary::pseudonyms(), ...$pseudonyms]));
    }
    $encoded = json_encode($pseudonyms, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($encoded !== false) {
        file_put_contents(ContractFixtureLibrary::pseudonymPath(), $encoded . "\n");
        echo "\n" . count($pseudonyms) . ' pseudonym(s) written to ' . ContractFixtureLibrary::pseudonymPath() . "\n";
    }
}

echo "\n{$written} fixture(s) written, {$duplicates} duplicate request(s) folded in, {$pruned} stale file(s) pruned.\n";

if ($failures === []) {
    exit(0);
}

// A refused or empty case is a hole in the suite - the inventory test will fail on it, and
// an operator who read "written" and walked away would find that out from CI instead.
echo "\n" . count($failures) . " case(s) failed:\n";
foreach ($failures as $failure) {
    echo '  ! ' . $failure . "\n";
}
exit(1);

// Recording passes

/**
 * Sonarr / Radarr / Lidarr.
 *
 * Ids are discovered from the catalog rather than configured, so the script needs no
 * hand-maintained "record series 1234" list that rots the first time a title is removed.
 */
function record_servarr(
    string             $product,
    CaseRecorder       $recorder,
    RecordingHttpClient $http,
    LoggerInterface    $logger,
    string             $baseUrl,
    string             $apiKey,
): void {
    $meta = ServarrTypeMeta::forType($product);
    if ($meta === null) {
        echo "  ! no ServarrTypeMeta for {$product}\n";
        return;
    }

    $context = new ServarrContext($meta, '', $baseUrl, $apiKey);
    $prefix = $context->getApiPrefix();
    $failures = new ServarrFetchFailureTracker();

    $version = Cast::toString(probe_json($http, $prefix . '/system/status', $apiKey)['version'] ?? '');
    $recorder->version($version === '' ? 'unknown' : $version);
    echo "  version {$version}\n";

    // The bulk catalog is recorded directly rather than through ServarrBulkClient, and the
    // byte cap is why: `GET /movie` is 165.9 MB on a production Radarr and this needs three
    // records. The URL is still production's own, composed from the same context object
    // the client composes it from, so the replayed client's request still has to match it.
    $recorder->direct(
        'bulk-catalog',
        'The catalog endpoint ServarrBulkClient projects through itemKeys. A field read off '
        . 'a bulk item must appear here, or it is present on the targeted path and absent on this one.',
        $prefix . '/' . $context->getEndpoint(),
        ['X-Api-Key: ' . $apiKey],
        maxBytes: 2_097_152,
    );

    // The item is chosen by property rather than by position. A contract test that asserts
    // a data-dependent shape, Radarr's alternateTitles flattening is the one here, passes
    // or fails on whether the catalog's first entry happened to carry the field. Picking the
    // first entry that does makes the recording answer the question the test asks; when
    // none does, the first usable entry is recorded anyway and the test skips, naming the
    // property it wanted.
    $catalog = $recorder->lastList();
    $first = servarr_catalog_pick($product, $catalog);
    $itemId = Cast::toInt($first['id'] ?? 0);
    if ($itemId <= 0) {
        echo "  ! catalog returned no usable item id — remaining cases skipped\n";
        return;
    }

    $items = new ServarrItemClient($logger, $http, $failures);
    $recorder->viaClient(
        'item-detail',
        'The targeted item record. Its key set is what the title mappers read; the bulk '
        . 'projection is a subset of it.',
        static fn(): mixed => $items->getItem($context, $itemId),
    );

    $detail = $recorder->lastMap();

    $externalId = Cast::toString($detail[$product === 'radarr' ? 'tmdbId' : ($product === 'sonarr' ? 'tvdbId' : 'foreignArtistId')] ?? '');
    if ($externalId !== '' && $externalId !== '0') {
        $lookups = new ServarrLookupClient($logger, $http, $failures);
        $recorder->viaClient(
            'item-lookup',
            'The lookup route the sync resolves an external id through. Answers a LIST; '
            . 'ServarrLookupClient reads element 0 and nothing else.',
            static fn(): mixed => $lookups->getLookupItem($context, $externalId),
        );
    }

    $files = new ServarrFilesClient($logger, $http, $failures);
    $recorder->viaClient(
        'files',
        'File records for one title. ServarrFilesClient compares every key against '
        . 'ServarrTypeMeta::fileKeys and warns on drift, and this is the payload that check '
        . 'runs on.'
        . ($product === 'lidarr'
            ? ' On Lidarr the SAME URL is the join the whole music sync rests on: a track '
            . "file's absolute `path` resolves to a media_file, and its `albumId` groups the "
            . 'files into albums. GET /trackfile with no params is a 400, so it is always '
            . 'per-artist, which is why LidarrTrackFileClient asks for exactly this.'
            : ''),
        static fn(): mixed => $files->getFiles($context, $itemId),
    );

    if ($product === 'sonarr') {
        $episodes = new SonarrEpisodeClient($logger, $http, $failures);
        $recorder->viaClient(
            'episodes',
            'Episode records for one series, which the client re-keys by episode id.',
            static fn(): mixed => $episodes->getEpisodes($context, $itemId),
        );
    }

    if ($product === 'lidarr') {
        record_lidarr_m2m($recorder, $http, $logger, $context, $itemId, $failures);
    }

    $tags = new ServarrTagClient($logger, $http, $failures);
    $recorder->viaClient(
        'tags',
        'The tag list every tag id on a title resolves through.',
        static fn(): mixed => $tags->getAllTags($context),
    );

    $profileId = Cast::toInt($detail['qualityProfileId'] ?? 0);
    if ($profileId > 0) {
        $profiles = new ServarrQualityProfileClient($logger, $http, $failures);
        $recorder->viaClient(
            'quality-profile',
            'ServarrQualityProfileClient REFUSES a profile carrying a key outside '
            . 'ServarrTypeMeta::qualityProfileKeys — it returns null and the scores are lost. '
            . 'Replaying this payload is what proves that list still matches the product.',
            static fn(): mixed => $profiles->getQualityProfile($context, $profileId),
        );
    }

    $recorder->direct(
        'import-list-exclusions',
        'The exclusion collection a delete-with-exclusion is supposed to create a row in. '
        . 'Route AND entity differ per product — measured 2026-09-01: Sonarr '
        . '/importlistexclusion {id,title,tvdbId}; Radarr /exclusions (404 on the Sonarr '
        . 'route) {id,movieTitle,movieYear,tmdbId}; Lidarr /importlistexclusion '
        . '{id,artistName,foreignId}. LidarrAlbumClient::deleteAlbum() reads foreignId here.',
        $prefix . $meta->exclusionCollectionPath,
        ['X-Api-Key: ' . $apiKey],
    );

    if ($product === 'radarr') {
        // The 404 is the finding, so it is recorded rather than described. Sonarr and
        // Lidarr both serve /importlistexclusion; asking Radarr for it gets nothing, and a
        // shared reader that assumed one route would verify no exclusion at all.
        $recorder->direct(
            'import-list-exclusions-404',
            'Radarr answers 404 on /importlistexclusion, the route Sonarr and Lidarr both '
            . 'serve. Recorded so the per-product route is evidence rather than a comment.',
            $prefix . '/importlistexclusion',
            ['X-Api-Key: ' . $apiKey],
        );
    }
}

/**
 * The catalog entry to record, chosen by the property the contract tests need.
 *
 * @param list<mixed> $catalog
 * @return array<string, mixed>
 */
function servarr_catalog_pick(string $product, array $catalog): array
{
    $firstUsable = [];
    foreach ($catalog as $item) {
        if (!is_array($item) || Cast::toInt($item['id'] ?? 0) <= 0) {
            continue;
        }
        /** @var array<string, mixed> $item */
        if ($firstUsable === []) {
            $firstUsable = $item;
        }
        // Radarr: the bulk path flattens `alternateTitles` to bare strings, and a movie
        // with none proves nothing about the flattening.
        if ($product === 'radarr' && is_array($item['alternateTitles'] ?? null) && $item['alternateTitles'] !== []) {
            return $item;
        }
        // Lidarr: the album/track cases want an artist with more than one album, or the
        // repeated-parameter batch fetch is recorded asking for a single id and stops
        // being evidence that repetition is the accepted form.
        $statistics = $item['statistics'] ?? null;
        if ($product === 'lidarr' && is_array($statistics) && Cast::toInt($statistics['albumCount'] ?? 0) >= 2) {
            return $item;
        }
    }

    return $firstUsable;
}

/**
 * Lidarr's artist → album → track chain, the shapes the music sync joins on.
 */
function record_lidarr_m2m(
    CaseRecorder               $recorder,
    RecordingHttpClient        $http,
    LoggerInterface            $logger,
    ServarrContext             $context,
    int                        $artistId,
    ServarrFetchFailureTracker $failures,
): void {
    // LidarrTrackFileClient asks the same URL `files` already recorded, so there is no
    // second case here: the rationale is folded into that fixture's `why` instead. The
    // client is still exercised against the recording by the contract test.
    $trackFiles = new LidarrTrackFileClient($logger, $http, $failures);
    $trackFiles->getTrackFiles($context, $artistId);

    $albumIds = [];
    foreach ($recorder->lastList() as $file) {
        $albumId = is_array($file) ? Cast::toInt($file['albumId'] ?? 0) : 0;
        if ($albumId > 0 && !in_array($albumId, $albumIds, true)) {
            $albumIds[] = $albumId;
        }
        if (count($albumIds) >= 2) {
            break;
        }
    }

    if ($albumIds === []) {
        echo "  ! artist has no track files — album/track cases skipped\n";
        return;
    }

    $albums = new LidarrAlbumClient($logger, $http, $failures);
    $recorder->viaClient(
        'albums-by-ids',
        'The repeated-parameter form (albumIds=1&albumIds=2). The comma-separated form '
        . 'answers 400, and the unfiltered /album is the entire known discography (~610 MB). '
        . 'foreignAlbumId here is the MusicBrainz release group the delete-exclusion check reads.',
        static fn(): mixed => $albums->getAlbumsByIds($context, $albumIds),
    );

    $tracks = new LidarrTrackClient($logger, $http, $failures);
    $recorder->viaClient(
        'tracks-by-album',
        'Per-album tracks, re-keyed by track id. Carries trackNumber as a STRING, plus '
        . 'mediumNumber (disc) and the MusicBrainz foreignTrackId/foreignRecordingId.',
        static fn(): mixed => $tracks->getTracks($context, $albumIds[0]),
    );

    $tracks->clear();
    $recorder->viaClient(
        'tracks-by-artist',
        'The artist-wide track pull warmArtistCache() files into the per-album cache. '
        . 'Every track must carry albumId or it cannot be filed at all.',
        static fn(): mixed => $tracks->warmArtistCache($context, $artistId, $albumIds),
    );
}

/**
 * Plex Media Server.
 */
/**
 * TMDB, through the real client and title and episode services, against public titles rather
 * than the user's library: Game of Thrones, Fight Club, their TVDB and IMDb ids, and Firefly's
 * DVD episode group. The change feeds
 * are recorded one page each, because a day runs to dozens of pages and the client's paging is
 * unit-tested on scripted answers. A refused read token and a request with no key differ from
 * the 200 only in their headers, so they share its URL and stay in the unit fixtures.
 */
/**
 * The build's TMDB and TheTVDB keys from the key file `TABULARR_PROVIDER_KEYS` names, keyed by
 * product, or none when no such file is named or readable. They stay in memory, and the
 * redaction removes each from every fixture as it removes a connection's own key.
 *
 * @return array<string, string>
 */
function build_provider_keys(): array
{
    $file = trim((string) getenv('TABULARR_PROVIDER_KEYS'));
    if ($file === '' || !is_file($file) || !is_readable($file)) {
        return [];
    }
    $contents = json_decode((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) file_get_contents($file)), true);
    $keys = [];
    foreach (['themoviedb', 'thetvdb'] as $product) {
        $key = is_array($contents) ? ($contents[$product] ?? null) : null;
        if (is_string($key) && trim($key) !== '') {
            $keys[$product] = trim($key);
        }
    }

    return $keys;
}

function record_tmdb(
    CaseRecorder        $recorder,
    RecordingHttpClient $http,
    LoggerInterface     $logger,
    Connection          $connection,
): void {
    $client = new TmdbClient($http, new MetadataProviderRequests(new MetadataProviderRateLimiters(), $logger));
    $titles = new TmdbTitles($client);
    $episodes = new TmdbEpisodes($client);
    $credential = TmdbCredential::forConnectionKey($connection->apiKey);
    $locale = new MetadataProviderLocale('en-US', 'US');
    $recorder->version('3');
    echo "  version 3\n";

    $recorder->direct(
        'authentication',
        'The key check the Test button and the connection monitor send. TMDB answers success true alone.',
        $credential->url('/authentication'),
        $credential->headers(),
    );
    $refused = TmdbCredential::forConnectionKey(str_repeat('0', 32));
    $recorder->direct(
        'authentication-401',
        'A key TMDB does not know answers 401 with status code 7, which ends a pass as a refused key.',
        $refused->url('/authentication'),
        $refused->headers(),
    );
    $recorder->viaClient(
        'title-series',
        'One series request answers external ids, alternate titles under results, content ratings per country, and the episode groups it offers.',
        static fn(): mixed => $titles->titles($connection, [['kind' => MediaKind::Series, 'id' => '1399', 'locale' => $locale]], new MetadataProviderPass()),
    );
    $recorder->viaClient(
        'title-movie',
        'One movie request answers external ids with no TVDB id, alternate titles under titles, and release dates per country.',
        static fn(): mixed => $titles->titles($connection, [['kind' => MediaKind::Movie, 'id' => '550', 'locale' => $locale]], new MetadataProviderPass()),
    );
    $recorder->viaClient(
        'title-series-airing',
        'A series still airing answers its next episode with its air date, season, and number, and its networks, kind, and production state.',
        static fn(): mixed => $titles->titles($connection, [['kind' => MediaKind::Series, 'id' => '456', 'locale' => $locale]], new MetadataProviderPass()),
    );
    $recorder->viaClient(
        'title-movie-collection',
        'A movie in a collection answers the collection with its id, and the budget and revenue in US dollars.',
        static fn(): mixed => $titles->titles($connection, [['kind' => MediaKind::Movie, 'id' => '11', 'locale' => $locale]], new MetadataProviderPass()),
    );
    // A connection that keeps Detailed asks for the keywords as one more append, and its
    // answers are sampled wider, so a rating's descriptors and both company roles are in them.
    $detailed = new Connection(
        $connection->id,
        $connection->name,
        $connection->type,
        $connection->enabled,
        $connection->address,
        $connection->port,
        $connection->ssl,
        $connection->baseUrl,
        $connection->apiKey,
        $connection->webUrl,
        detailsKept: DetailsKept::Detailed,
    );
    $recorder->viaClient(
        'title-series-details',
        'A series request from a connection that keeps Detailed appends keywords, which a series answers under keywords.results, beside its networks, production companies, and content ratings with their descriptors.',
        static fn(): mixed => $titles->titles($detailed, [['kind' => MediaKind::Series, 'id' => '1399', 'locale' => $locale]], new MetadataProviderPass()),
        new FixtureSampler(8, 400, 3),
    );
    $recorder->viaClient(
        'title-movie-details',
        'A movie request from a connection that keeps Detailed appends keywords, which a movie answers under keywords.keywords, beside its production companies and a certification on each release of a country.',
        static fn(): mixed => $titles->titles($detailed, [['kind' => MediaKind::Movie, 'id' => '550', 'locale' => $locale]], new MetadataProviderPass()),
        new FixtureSampler(8, 400, 3),
    );
    $recorder->viaClient(
        'episodes-finales',
        'A season with a mid-season break answers each episode\'s type, mid_season and finale among the standard ones, and the season\'s rating.',
        static fn(): mixed => $episodes->episodes($connection, [[
            'id'      => '1402',
            'order'   => new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'),
            'seasons' => [9],
            'locale'  => $locale,
        ]], new MetadataProviderPass()),
        new FixtureSampler(16, 400, 2),
    );
    $recorder->viaClient(
        'title-series-credits',
        'A series request that asks for credits answers the cast of the latest season in billing order and the crew, each with a profile path.',
        static fn(): mixed => $titles->titles($connection, [['kind' => MediaKind::Series, 'id' => '1399', 'credits' => true, 'locale' => $locale]], new MetadataProviderPass()),
    );
    $recorder->viaClient(
        'title-movie-credits',
        'A movie request that asks for credits answers the cast in billing order and the crew by department and job, each with a profile path.',
        static fn(): mixed => $titles->titles($connection, [['kind' => MediaKind::Movie, 'id' => '550', 'credits' => true, 'locale' => $locale]], new MetadataProviderPass()),
    );
    $recorder->viaClient(
        'episodes-aired',
        'A series\' aired seasons ride one request as season/N appends, each with its episodes, their numbers, air dates and runtimes.',
        static fn(): mixed => $episodes->episodes($connection, [[
            'id'      => '1399',
            'order'   => new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'),
            'seasons' => [1, 2],
            'locale'  => $locale,
        ]], new MetadataProviderPass()),
    );
    $recorder->viaClient(
        'episodes-group',
        'An episode group answers its groups, each with an order and its episodes in their order within it, out of order between groups.',
        static fn(): mixed => $episodes->episodes($connection, [[
            'id'      => '1437',
            'order'   => new MetadataProviderEpisodeOrder(EpisodeOrder::Dvd, 'DVD Order', '6463b4890f3655011907aac2'),
            'seasons' => [],
            'locale'  => $locale,
        ]], new MetadataProviderPass()),
    );
    $recorder->viaClient(
        'find-tvdb-series',
        'A TVDB id converts to a series under tv_results.',
        static fn(): mixed => $titles->convert($connection, MediaKind::Series, ExternalIdScheme::Tvdb, '121361', new MetadataProviderPass()),
    );
    $recorder->viaClient(
        'find-imdb-movie',
        'An IMDb id converts to a movie under movie_results.',
        static fn(): mixed => $titles->convert($connection, MediaKind::Movie, ExternalIdScheme::Imdb, 'tt0137523', new MetadataProviderPass()),
    );
    $recorder->viaClient(
        'find-miss',
        'An id TMDB does not know answers 200 with every result list empty, not 404.',
        static fn(): mixed => $titles->convert($connection, MediaKind::Series, ExternalIdScheme::Imdb, 'tt0000000', new MetadataProviderPass()),
    );
    $recorder->viaClient(
        'search-series',
        'A series search by name and first air year.',
        static fn(): mixed => $titles->searches($connection, [['kind' => MediaKind::Series, 'name' => 'Game of Thrones', 'year' => 2011]], $locale, new MetadataProviderPass())[0],
    );
    // TMDB counts the end date in, so a day is asked with itself as both ends, as TmdbTitles asks.
    $day = gmdate('Y-m-d', time() - 86400);
    $window = ['start_date' => $day, 'end_date' => $day, 'page' => '1'];
    $recorder->direct(
        'changes-series',
        'Page one of a day of series changes: 100 ids a page, with total_pages for the rest.',
        $credential->url('/tv/changes', $window),
        $credential->headers(),
    );
    $recorder->direct(
        'changes-movie',
        'Page one of a day of movie changes, which ran to 55 to 62 pages a day in mid December 2026.',
        $credential->url('/movie/changes', $window),
        $credential->headers(),
    );
    // A movie the day's list names, read outside every case, so its own change list holds that day's changes.
    $listed = $client->get($credential, '/movie/changes', $window, new MetadataProviderPass());
    $changed = $listed->isSuccess() ? (string) (TmdbTitleMapper::changedIds($listed->getValue())[0] ?? '550') : '550';
    $recorder->viaClient(
        'change-movie-title',
        'One movie\'s own change list for a day, which a day too long to list asks of each movie, asked up to the next day because a title\'s list counts its end date out: the changes of that day, each with its key and items.',
        static fn(): mixed => $titles->changedOnDay($connection, MediaKind::Movie, ['1' => $changed], $day, new MetadataProviderPass()),
    );
    $recorder->direct(
        'changes-movie-past-last-page-400',
        'A page past the last page TMDB serves of a day\'s list answers 400 with status_code 22, which makes the day one Tabularr cannot list in full.',
        $credential->url('/movie/changes', ['start_date' => $day, 'end_date' => $day, 'page' => (string) (SettingsRegistry::TMDB_CHANGE_LIST_PAGE_LIMIT + 1)]),
        $credential->headers(),
    );
}

function record_tvdb(
    CaseRecorder        $recorder,
    RecordingHttpClient $http,
    LoggerInterface     $logger,
    Connection          $connection,
    \DI\Container       $container,
): void {
    /** @var MetadataProviderTokenRepository $tokens */
    $tokens = $container->get(MetadataProviderTokenRepository::class);
    /** @var ResultHandler $resultHandler */
    $resultHandler = $container->get(ResultHandler::class);
    /** @var LanguageUtils $languages */
    $languages = $container->get(LanguageUtils::class);
    $client = new TvdbClient($http, new MetadataProviderRequests(new MetadataProviderRateLimiters(), $logger), $tokens, $resultHandler, $logger);
    $locale = new TvdbLocale($languages);
    $titles = new TvdbTitles($client, $locale);
    $episodes = new TvdbEpisodes($client, $locale);
    $credential = TvdbCredential::forConnectionKey($connection->apiKey);
    $english = new MetadataProviderLocale('en-US', 'US');
    $recorder->version('4');
    echo "  version 4\n";

    // The token is blanked by key in the login answer and rewritten wherever else it appears.
    $recorder->extraSensitiveKeys(['token']);
    $token = '';
    $recorder->viaClient(
        'login',
        'POST /login with the key alone answers a token under data.token, a JWT whose exp claim is about a month away.',
        static function () use ($client, $credential, &$token): void {
            $answer = $client->login($credential, new MetadataProviderPass());
            $token = $answer->isSuccess() ? $answer->getValue() : '';
        },
    );
    // A run narrowed to other cases still logs in, unrecorded, because every later case needs the
    // token and the redaction has to know it.
    if (!$recorder->wants('login')) {
        $answer = $client->login($credential, new MetadataProviderPass());
        $token = $answer->isSuccess() ? $answer->getValue() : '';
    }
    // TheTVDB's `url` fields hold a title's slug, which the name substitution does not reach,
    // and a search answer's `overviews` hold every translation's text, which nothing reads.
    $recorder->extraSensitiveKeys(['url', 'overviews']);
    if ($token === '') {
        echo "  login failed, nothing more to record\n";

        return;
    }
    $recorder->substitute($token, '[redacted]');

    $recorder->viaClient(
        'title-series',
        'A series extended record with translations answers remote ids, season types, seasons, genres, the original network and content ratings per alpha-3 country.',
        static fn(): mixed => $titles->titles($connection, [['kind' => MediaKind::Series, 'id' => '121361', 'locale' => $english]], new MetadataProviderPass()),
    );
    $recorder->viaClient(
        'title-series-airing',
        'A series still airing answers its next air date, the days and time it airs, its remote ids with Wikidata and EIDR, and its default season type.',
        static fn(): mixed => $titles->titles($connection, [['kind' => MediaKind::Series, 'id' => '71663', 'locale' => $english]], new MetadataProviderPass()),
        new FixtureSampler(12, 400, 3),
    );
    $recorder->viaClient(
        'season-translation',
        'A season\'s translation answers its name beside its plot in the asked language, which is where a season\'s name in that language comes from.',
        static fn(): mixed => $client->get($credential, '/seasons/364731/translations/eng', [], new MetadataProviderPass()),
    );
    $recorder->viaClient(
        'episodes-specials',
        'A short series in its official order answers each episode\'s finale type, a special\'s airsAfterSeason, and isMovie, and each season\'s translation answers its name beside its plot. The series record comes first, because it names the seasons whose plot is asked.',
        static function () use ($titles, $episodes, $connection, $english): void {
            $title = $titles->titles($connection, [['kind' => MediaKind::Series, 'id' => '78874', 'locale' => $english]], new MetadataProviderPass())[0] ?? null;
            $order = $title !== null && $title->isSuccess() ? ($title->getValue()->episodeOrders[0] ?? null) : null;
            $episodes->episodes($connection, [[
                'id'      => '78874',
                'order'   => $order ?? new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'),
                'seasons' => [],
                'locale'  => $english,
            ]], new MetadataProviderPass());
        },
        new FixtureSampler(20, 400, 2),
    );
    $recorder->viaClient(
        'title-series-people',
        'A series request that wants the people asks the whole record, which adds its characters with photos and every artwork with its type, language and score.',
        static fn(): mixed => $titles->titles($connection, [['kind' => MediaKind::Series, 'id' => '121361', 'credits' => true, 'locale' => $english]], new MetadataProviderPass()),
    );
    $recorder->viaClient(
        'title-movie',
        'A movie extended record with translations answers remote ids, release dates per country, studios, spoken languages, content ratings, and its characters and artwork.',
        static fn(): mixed => $titles->titles($connection, [['kind' => MediaKind::Movie, 'id' => '190', 'locale' => $english]], new MetadataProviderPass()),
    );
    // The crew sits after the actors in the characters list, so the series case keeps all 44.
    $recorder->viaClient(
        'title-series-crew',
        'A series request that wants the people lists the crew of the series among its characters after the actors, here three people of the type Creator and one Showrunner.',
        static fn(): mixed => $titles->titles($connection, [['kind' => MediaKind::Series, 'id' => '83610', 'credits' => true, 'locale' => $english]], new MetadataProviderPass()),
        new FixtureSampler(50, 400, 3),
    );
    $recorder->viaClient(
        'title-movie-crew',
        'A movie record lists its whole crew among its characters, here a Host and two people of the type Executive Producer before the actors and guest stars.',
        static fn(): mixed => $titles->titles($connection, [['kind' => MediaKind::Movie, 'id' => '364064', 'locale' => $english]], new MetadataProviderPass()),
    );
    $recorder->viaClient(
        'episodes-official',
        'A long series in its official order runs past one page of 500 episodes, and links.total_items says how many there are.',
        static fn(): mixed => $episodes->episodes($connection, [[
            'id'      => '71663',
            'order'   => new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'),
            'seasons' => [],
            'locale'  => $english,
        ]], new MetadataProviderPass()),
    );
    $recorder->viaClient(
        'episodes-alternate',
        'A named alternate season type answers its own season and episode numbers for the same episodes.',
        static fn(): mixed => $episodes->episodes($connection, [[
            'id'      => '404602',
            'order'   => new MetadataProviderEpisodeOrder(EpisodeOrder::Alternate, 'Four Episode Split', 'alternate'),
            'seasons' => [],
            'locale'  => $english,
        ]], new MetadataProviderPass()),
    );
    $recorder->viaClient(
        'remoteid-imdb-movie',
        'An IMDb id converts to a movie under data[].movie.',
        static fn(): mixed => $titles->convert($connection, MediaKind::Movie, ExternalIdScheme::Imdb, 'tt0137523', new MetadataProviderPass()),
    );
    $recorder->viaClient(
        'remoteid-tmdb-series',
        'A bare TMDB series id answers whatever any source numbers that way, and the series is the one under data[].series.',
        static fn(): mixed => $titles->convert($connection, MediaKind::Series, ExternalIdScheme::Tmdb, '1399', new MetadataProviderPass()),
    );
    $recorder->viaClient(
        'remoteid-miss',
        'An id TheTVDB does not know answers 200 with an empty data list.',
        static fn(): mixed => $titles->convert($connection, MediaKind::Series, ExternalIdScheme::Imdb, 'tt0000000', new MetadataProviderPass()),
    );
    $recorder->viaClient(
        'search-series',
        'A series search by name and year answers candidates with tvdb_id, year and translations.',
        static fn(): mixed => $titles->searches($connection, [['kind' => MediaKind::Series, 'name' => 'Game of Thrones', 'year' => 2011]], $english, new MetadataProviderPass())[0],
    );
    $since = (string) strtotime('yesterday 00:00 UTC');
    foreach (['series', 'episodes', 'movies'] as $type) {
        $recorder->viaClient(
            'updates-' . $type,
            'Page zero of a day of ' . $type . ' updates: 500 records a page in time order, each with recordId, seriesId for an episode, and timeStamp.',
            static fn(): mixed => $client->get($credential, '/updates', ['since' => $since, 'type' => $type, 'page' => '0'], new MetadataProviderPass()),
        );
    }
}

function record_plex(
    CaseRecorder        $recorder,
    RecordingHttpClient $http,
    LoggerInterface     $logger,
    string              $baseUrl,
    string              $token,
): void {
    $client = new PlexApiClient($logger, $http);

    $identity = probe_container($http, $baseUrl, $token, '/identity');
    $version = Cast::toString($identity['version'] ?? '');
    $recorder->version($version === '' ? 'unknown' : $version);
    echo "  version {$version}\n";

    $recorder->viaClient(
        'identity',
        'The machineIdentifier probe. The value is machine identity and is redacted; what '
        . 'the contract asserts is that the field is there and the client finds it.',
        static fn(): mixed => $client->getIdentity($baseUrl, $token),
    );

    $recorder->viaClient(
        'sections',
        'Library sections. Directory[].Location[] is a list of OBJECTS with a `path` — '
        . 'unlike Jellyfin, whose Locations are bare strings.',
        static fn(): mixed => $client->getSections($baseUrl, $token),
    );

    $sectionKey = '';
    $showSectionKey = '';
    foreach ($recorder->lastList('Directory') as $directory) {
        if (!is_array($directory)) {
            continue;
        }
        $type = Cast::toString($directory['type'] ?? '');
        if ($type === 'movie' && $sectionKey === '') {
            $sectionKey = Cast::toString($directory['key'] ?? '');
        }
        if ($type === 'show' && $showSectionKey === '') {
            $showSectionKey = Cast::toString($directory['key'] ?? '');
        }
    }

    if ($sectionKey === '') {
        echo "  ! no movie section — listing cases skipped\n";
        return;
    }

    // The production page size, not a convenient small one. The request is what the walk
    // really sends, so the recorded URL is the one a replayed PlexSyncService builds; the
    // sampler cuts the item list to something committable afterwards and `trimmed` carries
    // how long the page really was, which is exactly what that field is for.
    $pageSize = SettingsRegistry::PLEX_SYNC_PAGE_SIZE;
    $recorder->viaClient(
        'section-items-page-1',
        'Page one of a section walk, asked for at the production page size. totalSize is '
        . 'the SECTION total, not the page size, and the walk loop condition depends on '
        . 'that and on X-Plex-Container-Start moving.',
        static fn(): mixed => $client->getSectionItems($baseUrl, $token, $sectionKey, 1, 0, $pageSize),
    );
    $recorder->viaClient(
        'section-items-page-2',
        'Page two of the same walk, offset by one page. Recorded so a replayed walk has '
        . 'somewhere to go and cannot pass by re-reading page one.',
        static fn(): mixed => $client->getSectionItems($baseUrl, $token, $sectionKey, 1, $pageSize, $pageSize),
    );

    // The items are chosen by property. The batch route is recorded to show that it carries the
    // Label[], Producer[] and Rating[] the listing omits, so the keys asked for are ones a
    // probe says actually have a Label rather than whichever two the page began with. A
    // library where none does records the first two anyway, and the test skips naming the
    // property it wanted.
    $ratingKeys = plex_keys_with_enrichment($http, $baseUrl, $token, $recorder->lastList('Metadata'));

    if ($ratingKeys !== []) {
        $recorder->viaClient(
            'metadata-batch',
            'The comma-separated metadata route, and the ONLY source of Producer[], the '
            . 'full Role[], Rating[], Label[] and Collection[] — the listing omits all of '
            . 'them. Verified live: 0 of 100 listing items carried Rating/Label/Collection.',
            static fn(): mixed => $client->getMetadataBatch($baseUrl, $token, $ratingKeys, true, true),
        );
    }

    if ($showSectionKey === '') {
        return;
    }

    $recorder->viaClient(
        'show-section-items',
        'One page of a show section, to get a series ratingKey for the leaf walk.',
        static fn(): mixed => $client->getSectionItems($baseUrl, $token, $showSectionKey, 2, 0, $pageSize),
    );

    $showKey = 0;
    foreach ($recorder->lastList('Metadata') as $item) {
        $showKey = is_array($item) ? Cast::toInt($item['ratingKey'] ?? 0) : 0;
        if ($showKey > 0) {
            break;
        }
    }
    if ($showKey <= 0) {
        return;
    }

    $recorder->viaClient(
        'children',
        'A show\'s seasons — the container grain between a series and its episodes.',
        static fn(): mixed => $client->getChildren($baseUrl, $token, $showKey),
    );

    $recorder->viaClient(
        'all-leaves-page-1',
        'A show\'s episodes as flat Metadata, paginated like a section listing and carrying '
        . 'parentRatingKey/grandparentRatingKey so a targeted fetch replaces the member pass.',
        static fn(): mixed => $client->getAllLeaves($baseUrl, $token, $showKey, 0, $pageSize),
    );
}

/**
 * Up to two rating keys whose full metadata carries every child array the asymmetry is
 * asserted on, probed one at a time.
 *
 * The batch case exists to show that `/library/metadata/{keys}` carries `Rating[]`,
 * `Label[]` and `Producer[]` where the listing carries none of them. Which items have all
 * three is a property of the user's library rather than of their position in a page, so it
 * is measured instead of assumed, an earlier version asked only for `Label` and recorded
 * two titles with no `Producer`, which failed the assertion it was meant to satisfy. The
 * probe is a handful of small GETs and is not recorded; the batch request the client makes
 * next is.
 *
 * @param list<mixed> $items
 * @return list<int>
 */
function plex_keys_with_enrichment(HttpClient $http, string $baseUrl, string $token, array $items): array
{
    $candidates = [];
    foreach ($items as $item) {
        $key = is_array($item) ? Cast::toInt($item['ratingKey'] ?? 0) : 0;
        if ($key > 0) {
            $candidates[] = $key;
        }
    }
    if ($candidates === []) {
        return [];
    }

    $enriched = [];
    foreach (array_slice($candidates, 0, 25) as $key) {
        $container = probe_container($http, $baseUrl, $token, '/library/metadata/' . $key . '?includeGuids=1');
        $metadata = $container['Metadata'] ?? null;
        $first = is_array($metadata) ? ($metadata[0] ?? null) : null;
        if (is_array($first) && plex_carries_enrichment($first)) {
            $enriched[] = $key;
        }
        if (count($enriched) >= 2) {
            return $enriched;
        }
    }

    return $enriched !== [] ? $enriched : array_slice($candidates, 0, 2);
}

/**
 * Whether one full Plex metadata item carries every child array the batch contract names.
 *
 * @param array<array-key, mixed> $item
 */
function plex_carries_enrichment(array $item): bool
{
    foreach (['Rating', 'Label', 'Producer'] as $child) {
        $value = $item[$child] ?? null;
        if (!is_array($value) || $value === []) {
            return false;
        }
    }

    return true;
}

/**
 * Jellyfin and Emby, which speak one API and diverge only in what they fill in.
 */
function record_jellyfin_family(
    CaseRecorder        $recorder,
    RecordingHttpClient $http,
    LoggerInterface     $logger,
    string              $baseUrl,
    string              $token,
): void {
    $client = new JellyfinFamilyApiClient($logger, $http);

    $info = probe_json($http, rtrim($baseUrl, '/') . '/System/Info/Public', null);
    $version = Cast::toString($info['Version'] ?? '');
    $recorder->version($version === '' ? 'unknown' : $version);
    echo "  version {$version}\n";

    // Discovery runs before the identity cases, so every user GUID is already a
    // registered rewrite by the time anything carrying one is written.
    //
    // The administrator's id is canonicalized rather than erased. Blanking it left the
    // users fixture saying `Id: [redacted]` for everybody, so the only thing a contract test
    // could assert was that the client found something non-empty, which a client that
    // returned the first user, or a disabled one, or the literal placeholder, would also
    // satisfy. With distinct canonical ids the test can find the enabled administrator in
    // the fixture and demand exactly that id back.
    //
    // The live calls below still send the real id, because the server has to recognize it.
    // The rewrite happens on the way into the file, so the committed URL carries the fake
    // and a replayed client reproduces it by passing the fake in.
    // carries the fake and a replayed client reproduces it by passing the fake in.
    $userId = null;
    $otherUsers = 0;
    foreach (probe_json($http, rtrim($baseUrl, '/') . '/Users', $token, jellyfin: true) as $user) {
        $id = is_array($user) ? trim(Cast::toString($user['Id'] ?? '')) : '';
        if ($id === '') {
            continue;
        }
        $policy = is_array($user) ? ($user['Policy'] ?? null) : null;
        $isAdmin = is_array($policy)
            && Cast::toBool($policy['IsAdministrator'] ?? false)
            && !Cast::toBool($policy['IsDisabled'] ?? false);

        if ($isAdmin && $userId === null) {
            $userId = $id;
            $recorder->substitute($id, ContractFixtureLibrary::FIXTURE_USER_ID);
            continue;
        }
        // Everyone else gets their own canonical fake. Distinct, so a test that asserts
        // the administrator was picked cannot pass by picking anyone.
        $otherUsers++;
        $recorder->substitute($id, ContractFixtureLibrary::FIXTURE_USER_ID_STEM . sprintf('%04d', $otherUsers + 1));
    }

    $recorder->extraSensitiveKeys(['id', 'servername', 'localaddress']);
    $recorder->viaClient(
        'system-info-public',
        'The one route both servers answer identically and without a credential — identity '
        . 'discovery cannot fail on the auth-header divergence JellyfinFamilyAuth papers over.',
        static fn(): mixed => $client->getServerId($baseUrl, $token),
    );
    // `id` is not blanked for this one: every user id has a canonical rewrite, so the
    // fixture keeps a distinct id per user and the contract test can demand the client
    // return the enabled administrator's rather than merely a non-empty string.
    $recorder->extraSensitiveKeys([]);
    $recorder->viaClient(
        'users',
        'The administrator lookup. ChildCount and RecursiveItemCount are absent from an '
        . '/Items response until a full-access UserId is supplied, so this decides whether '
        . 'those two columns can be filled at all.',
        static fn(): mixed => $client->getAdministratorUserId($baseUrl, $token),
    );


    $recorder->viaClient(
        'libraries',
        '/Library/VirtualFolders. Locations is a flat list of path STRINGS, not objects — '
        . 'the divergence from Plex that a shared reader gets wrong first.',
        static fn(): mixed => $client->getLibraries($baseUrl, $token),
    );

    $movieLibrary = '';
    $musicLibrary = '';
    foreach ($recorder->lastList() as $folder) {
        if (!is_array($folder)) {
            continue;
        }
        $type = strtolower(Cast::toString($folder['CollectionType'] ?? ''));
        $id = Cast::toString($folder['ItemId'] ?? '');
        if ($id === '') {
            continue;
        }
        if ($type === 'movies' && $movieLibrary === '') {
            $movieLibrary = $id;
        }
        if ($type === 'music' && $musicLibrary === '') {
            $musicLibrary = $id;
        }
    }

    // The production page size, so the recorded URL is the one a replayed
    // JellyfinFamilySyncService builds. The sampler trims the item list afterwards and
    // `trimmed` keeps the real count.
    $pageSize = SettingsRegistry::JELLYFIN_FAMILY_SYNC_PAGE_SIZE;

    // A wider sample for the two pages the Fields= omission table is measured on.
    // "Delivered" there means "any item on the page carried it", and a field the server
    // fills in for one title in ten is absent from three sampled items by luck rather than
    // by policy - which would put a field in the omission table that the server does send.
    $fieldsSampler = new FixtureSampler(maxListItems: 25, maxNestedListItems: 2);

    if ($movieLibrary !== '') {
        $recorder->viaClient(
            'items-movies-page-1',
            'One page of a video walk at the production page size, with the Fields list '
            . 'VIDEO_FIELDS asks for in the recorded query. The fields the response does '
            . 'not carry are the contract: asking for a field is not being given one. '
            . 'Sampled wider than the rest so the omission table is measured across 25 '
            . 'titles rather than three.',
            static fn(): mixed => $client->getItems($baseUrl, $token, $movieLibrary, ['Movie'], 0, $pageSize, false, null, $userId),
            $fieldsSampler,
        );
        $recorder->viaClient(
            'items-count-probe',
            'Limit=0, the count without paying for an item, plus the server own clock from '
            . 'the HTTP Date header. The watermark has to be in the SERVER clock domain, so '
            . 'the header is part of the contract rather than decoration.',
            static fn(): mixed => $client->probeLibraryTotal($baseUrl, $token, $movieLibrary, ['Movie']),
        );
        $recorder->viaClient(
            'newest-item-created-at',
            'The freshness probe: one sorted-desc Limit=1 request. DateLastSaved is absent '
            . 'as a field on both servers, so DateCreated is the only additions signal.',
            static fn(): mixed => $client->getNewestItemCreatedAt($baseUrl, $token, $movieLibrary, ['Movie']),
        );

        // The items are chosen by property: a movie carrying CriticRating leads, because the
        // mapper contract is about the 0-100 to 0-10 conversion and a page of movies with
        // no critic score cannot exercise it. Ids come from the raw page, so the choice is
        // not limited by what the sampler kept.
        $movieIds = jellyfin_ids_preferring($recorder->listFrom('items-movies-page-1', 'Items'), 'CriticRating', 3);
        if ($movieIds !== []) {
            $recorder->viaClient(
                'items-by-ids-movies',
                'The targeted fetch: an exact-id filter with no recursion to explode, which '
                . 'is why it may omit IncludeItemTypes where every other listing may not. '
                . 'Sampled wider for the same reason as the walk page above.',
                static fn(): mixed => $client->getItemsByIds($baseUrl, $token, $movieIds, false, $userId),
                $fieldsSampler,
            );
        }
    }

    if ($musicLibrary === '') {
        return;
    }

    $recorder->viaClient(
        'items-albums-page-1',
        'One page of the music walk at the production page size, with the narrower '
        . 'MUSIC_FIELDS set. Sampled wider than the rest because the Fields= omission '
        . 'table is measured on it.',
        static fn(): mixed => $client->getItems($baseUrl, $token, $musicLibrary, ['MusicAlbum'], 0, $pageSize, true, null, $userId),
        $fieldsSampler,
    );

    // Three ids, not the whole page: the page is now the production 500 and the targeted
    // route puts every id in the URL, which would record a request nothing sensible makes.
    $albumPage = $recorder->listFrom('items-albums-page-1', 'Items');
    $albumIds = jellyfin_ids_preferring($albumPage, 'Id', 3);
    $albumArtist = '';
    foreach ($albumPage as $item) {
        if (is_array($item) && $albumArtist === '') {
            $albumArtist = Cast::toString($item['AlbumArtist'] ?? '');
        }
    }

    if ($albumIds !== []) {
        $recorder->viaClient(
            'items-by-ids-albums',
            'The Emby MusicAlbum trap. `/Items?Ids=…&UserId=…` returns EVERY id for '
            . 'Series/Season/Movie/Audio and ZERO items for MusicAlbum on Emby — HTTP 200, '
            . 'TotalRecordCount 0, no error. Both requests the client makes are recorded: '
            . 'the one with a user context and the retry without.',
            static fn(): mixed => $client->getItemsByIds($baseUrl, $token, $albumIds, true, $userId),
            $fieldsSampler,
        );
    }

    if ($albumArtist !== '') {
        $recorder->viaClient(
            'find-artists-by-name',
            'Two lookups, because neither alone is correct: NameStartsWith matches the '
            . 'server\'s SORT name, which drops a leading article, so an invented band '
            . 'filed as "Quarry Lights, The" is not found under "The Quarry Lights"; '
            . 'searchTerm finds it and '
            . 'buries an exact match under hundreds of near misses on Emby. Whichever the '
            . 'live name needed, the request(s) the client actually made are here.',
            static fn(): mixed => $client->findArtistsByName($baseUrl, $token, $musicLibrary, $albumArtist, $userId),
        );
    }
}

/**
 * Up to `$limit` item ids, leading with the ones that carry `$property`.
 *
 * A contract test about a field can only be as good as the items recorded for it: a page
 * of movies with no `CriticRating` cannot show the 0-100 to 0-10 conversion whatever the
 * mapper does. Preferring items that have the property, while still filling the list from
 * those that do not, keeps the recording representative AND answerable.
 *
 * @param list<mixed> $items
 * @return list<string>
 */
function jellyfin_ids_preferring(array $items, string $property, int $limit): array
{
    $with = [];
    $without = [];
    foreach ($items as $item) {
        $id = is_array($item) ? Cast::toString($item['Id'] ?? '') : '';
        if ($id === '') {
            continue;
        }
        if (is_array($item) && isset($item[$property])) {
            $with[] = $id;
            continue;
        }
        $without[] = $id;
    }

    return array_slice([...$with, ...$without], 0, $limit);
}

// Helpers

/**
 * The media roots to rewrite, derived from the library registry: the longest common
 * ancestor of every configured library path when there is a real one, else each path.
 *
 * Structure below the root is preserved, because that structure is what the path-matching
 * code under test consumes.
 *
 * @return array<string, string>
 */
function media_roots(LibraryRegistry $libraries): array
{
    $paths = [];
    foreach ($libraries->getLibraries() as $library) {
        foreach ($library->paths as $libraryPath) {
            $normalized = rtrim(str_replace('\\', '/', $libraryPath->path), '/');
            if ($normalized !== '') {
                $paths[] = $normalized;
            }
        }
    }
    if ($paths === []) {
        return [];
    }

    $segments = explode('/', $paths[0]);
    foreach ($paths as $path) {
        $other = explode('/', $path);
        $shared = [];
        foreach ($segments as $index => $segment) {
            if (($other[$index] ?? null) !== $segment) {
                break;
            }
            $shared[] = $segment;
        }
        $segments = $shared;
    }

    $common = implode('/', $segments);
    if (substr_count($common, '/') >= 2) {
        return [$common => ContractFixtureLibrary::MEDIA_ROOT];
    }

    $roots = [];
    foreach ($paths as $path) {
        $roots[$path] = ContractFixtureLibrary::MEDIA_ROOT . '/' . strtolower(basename($path));
    }

    return $roots;
}

/**
 * A one-off JSON GET used only for discovery (versions, the admin user). Not
 * recorded: these are the two payloads richest in machine identity, and the ones the cases
 * above record go through the real clients instead.
 *
 * @return array<array-key, mixed>
 */
function probe_json(HttpClient $http, string $url, ?string $apiKey, bool $jellyfin = false): array
{
    $headers = ['Accept: application/json'];
    if ($apiKey !== null && $apiKey !== '') {
        // JellyfinFamilyAuth is the single authority for that family's credential headers;
        // a second hand-rolled copy here is the drift it exists to prevent.
        $headers = $jellyfin
            ? [...$headers, ...JellyfinFamilyAuth::headers($apiKey)]
            : [...$headers, 'X-Api-Key: ' . $apiKey];
    }

    $response = $http->get($url, $headers);
    if (!$response['ok']) {
        return [];
    }
    /** @var mixed $decoded */
    $decoded = json_decode($response['body'], true);

    return is_array($decoded) ? $decoded : [];
}

/**
 * A Plex probe, unwrapped from its MediaContainer.
 *
 * @return array<array-key, mixed>
 */
function probe_container(HttpClient $http, string $baseUrl, string $token, string $path): array
{
    $response = $http->get(rtrim($baseUrl, '/') . $path, ['Accept: application/json', 'X-Plex-Token: ' . $token]);
    if (!$response['ok']) {
        return [];
    }
    /** @var mixed $decoded */
    $decoded = json_decode($response['body'], true);
    $container = is_array($decoded) ? ($decoded['MediaContainer'] ?? null) : null;

    return is_array($container) ? $container : [];
}
