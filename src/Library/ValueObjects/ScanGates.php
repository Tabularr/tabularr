<?php

declare(strict_types=1);

namespace App\Library\ValueObjects;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\MetadataProvider\Models\MetadataProviderPassKind;

/**
 * The boolean gates that control which phases of a library scan execute.
 *
 * Every gate defaults to false. A named preset flips the relevant gates on, and the
 * constructor takes an ad-hoc combination.
 *
 * A `populate*` gate is a gap-fill scoped to what the run discovered, and a `forcePopulate*`
 * gate is the library-wide pass. That is the difference between Scan Libraries and Scan &
 * Update, and a plain scan that finds nothing new does no remote work. Widening a `populate*`
 * phase back to the scanned directories turns a 1-minute scan into a 50-minute one while
 * still reporting correct results. Read docs/LIBRARY_SCAN_CONTRACT.md.
 *
 * | Gate | What it does |
 * |---|---|
 * | `reconcileFiles` | Walks the filesystem, classifies every file against the database, inserts, updates and soft-deletes rows, and cleans up orphans and missing entries. |
 * | `populateMediaInfo` | Gap-fills mediainfo for files that lack it. The freshness check is on, so source_size and source_mtime must differ before mediainfo is regenerated. |
 * | `forcePopulateMediaInfo` | Regenerates mediainfo for every live file in scope. The freshness check is off and existing data is overwritten. |
 * | `populateServarr` | Gap-fills Servarr data for the titles this scan changed, a quick sync over ScanState's changed-title ledger rather than the scanned directories, which would re-pick every title that has ever failed to sync. The Lidarr artist-folder probe asks only the artists with no answer within the TTL, because a refresh is the force gate's job. |
 * | `forcePopulateServarr` | Force-refreshes Servarr data for every title in scope, comparing every row against the live API and overwriting changed fields. |
 * | `populatePlex` | Gap-fills Plex data for the titles this scan changed, a scoped walk with
 * no stale sweep. A section whose Plex freshness watermark is unchanged since the last
 * complete walk is skipped. See docs/MEDIA_SERVERS.md "How the app reads a server". It is
 * inert when no enabled Plex connection exists. |
 * | `forcedMediaServers` | Force-refreshes the data of each listed media server type for every in-scope, app-overlapping library, and is inert for a type with no enabled connection. |
 * | `fullMediaServerWalk` | Re-reads every item of every walked library of a media server whose descriptor declares `incrementalWalk`, ignoring the incremental watermark. Jellyfin and Emby declare it. |
 * | `metadataProviderPasses` | The pass each listed metadata provider type runs, a {@see MetadataProviderPassKind}. A plain scan runs `Changed` over its changed titles, Scan & Update `Missing`, and Deep Scan & Update `Every`. |
 * | `forceReadNfo` | Reads every NFO file in scope again, in the library paths that read them. A walk reads the ones that are new or changed with no gate. |
 * | `recheck` | Rechecks what Tabularr holds from every source but MediaInfo against the source and writes only what is stale or wrong. Every NFO file in scope is read and compared with what is stored by its content, and every metadata provider fetches every title in scope and writes a title's rows only where the answer differs, leaving every fetch time as it was. The media managers and media servers it rechecks through their own gates, which write a row only when a value differs. |
 * | `leavesMediaInfoUnread` | Leaves out the mediainfo gap-fill, which `populateMediaInfo` asks for, so the files it would read wait for Read Missing MediaInfo or a later scan. {@see \App\Library\Scanner\ScanMediaInfoSwitch} raises it on every scan while Read MediaInfo in Library Scans is off. It never touches `forcePopulateMediaInfo`, which a person asks for. |
 * | `detailedMediaInfoUpTo` | The most files the mediainfo gap-fill may read and still read them in detail rather than fast, or 0. {@see \App\Library\Scanner\ScanMediaInfoSwitch} sets it on every scan from Detailed MediaInfo, which is 100 under Automatic. |
 *
 * `fullMediaServerWalk` rides beside the media server force gates rather than inside
 * them, because the two answer different questions. Refreshing the metadata is what the
 * incremental walk does at a cost proportional to what changed, and this distrusts the
 * baseline and re-reads everything. Scan & Update wants the first, and force-populate-* is
 * where the user asks for the second. See docs/LIBRARY_SCAN_CONTRACT.md "Fetching less is
 * only allowed".
 *
 * When a `forcePopulate*` gate or a forced media server is on, the corresponding `populate*`
 * gate is redundant and is skipped at runtime.
 *
 * | Preset | Gates raised |
 * |---|---|
 * | `scan()` | reconcileFiles, populateMediaInfo, populateServarr, populatePlex, every metadata provider `Changed` |
 * | `scanAndUpdate()` | reconcileFiles, reparseAbsoluteNumbers, populateMediaInfo, forcePopulateServarr, every media server type, every metadata provider `Missing` |
 * | `deepScanAndUpdate()` | scanAndUpdate plus fullMediaServerWalk, recheck, and every metadata provider `Every` |
 * | `forcePopulateMediaInfo()` | forcePopulateMediaInfo |
 * | `reparseAbsoluteNumbers()` | reconcileFiles, populateMediaInfo, reparseAbsoluteNumbers |
 * | `forcePopulateServarr()` | forcePopulateServarr |
 * | `forcePopulateMediaServer($type)` | That type, plus fullMediaServerWalk when its descriptor declares `incrementalWalk` |
 * | `forceReadNfo()` | forceReadNfo |
 * | `forcePopulateAll()` | forcePopulateMediaInfo, forcePopulateServarr, every media server type, fullMediaServerWalk, every metadata provider `Every` |
 * | `forcePopulateMetadataProvider($type)` | That metadata provider type `Every` |
 * | `searchMissingMetadataProvider($type)` | That metadata provider type `Missing` |
 * | `fetchOwedMetadataProvider($type)` | That metadata provider type `Owed` |
 * | `refreshMetadataProviders()` | Every metadata provider type `Refresh` |
 *
 * Every media server type means every type of the media server role in the connection
 * catalog, so a new media server gets Scan & Update coverage and its own force preset with no
 * edit here. `scanAndUpdate()` forces them without `fullMediaServerWalk`, which is what the
 * second flag is for.
 */
final readonly class ScanGates
{
    public bool $reconcileFiles;
    public bool $populateMediaInfo;
    public bool $forcePopulateMediaInfo;
    public bool $populateServarr;
    public bool $forcePopulateServarr;
    public bool $populatePlex;

    /** @var list<string> the media server types this scan force-refreshes, in catalog order */
    public array $forcedMediaServers;

    public bool $fullMediaServerWalk;
    public bool $reparseAbsoluteNumbers;

    /** @var array<string, MetadataProviderPassKind> the pass each metadata provider type runs, in catalog order */
    public array $metadataProviderPasses;

    public bool $forceReadNfo;

    /**
     * Whether the scan rechecks every source but MediaInfo and writes only what differs, which
     * Deep Scan & Update does. It modifies the gates it rides with rather than being a gate of its
     * own: it turns the metadata provider passes into compare-first passes, and adds a read of
     * every NFO file that compares each file's content with what is stored.
     */
    public bool $recheck;

    /**
     * Whether the mediainfo gap-fill is left for Read Missing MediaInfo or a later scan. It
     * modifies `populateMediaInfo` rather than lowering it, so {@see covers()} and
     * {@see presetName()} still see the scan the run is, because a scan the folder watcher
     * queues under the same setting leaves the same files unread.
     */
    public bool $leavesMediaInfoUnread;

    /**
     * The most files the mediainfo gap-fill of this scan may read and still read them in detail,
     * or 0 when it reads every file at the level the Detailed MediaInfo setting gives. A scan
     * that reads more reads them fast, and Read Detailed MediaInfo reads them afterwards. See
     * {@see readsMediaInfoInDetail()}.
     */
    public int $detailedMediaInfoUpTo;

    /**
     * @param list<string> $forcedMediaServers Media server types to force-refresh. A type the catalog does not hold is dropped.
     * @param array<string, MetadataProviderPassKind> $metadataProviderPasses The pass of each metadata provider type. A type the catalog does not hold is dropped.
     */
    public function __construct(
        bool $reconcileFiles = false,
        bool $populateMediaInfo = false,
        bool $forcePopulateMediaInfo = false,
        bool $populateServarr = false,
        bool $forcePopulateServarr = false,
        bool $populatePlex = false,
        array $forcedMediaServers = [],
        bool $fullMediaServerWalk = false,
        bool $reparseAbsoluteNumbers = false,
        array $metadataProviderPasses = [],
        bool $forceReadNfo = false,
        bool $leavesMediaInfoUnread = false,
        int $detailedMediaInfoUpTo = 0,
        bool $recheck = false,
    ) {
        $this->reconcileFiles = $reconcileFiles;
        $this->populateMediaInfo = $populateMediaInfo;
        $this->forcePopulateMediaInfo = $forcePopulateMediaInfo;
        $this->populateServarr = $populateServarr;
        $this->forcePopulateServarr = $forcePopulateServarr;
        $this->populatePlex = $populatePlex;
        $this->forcedMediaServers = array_values(array_filter(
            ConnectionRole::MediaServer->types(),
            static fn(string $type): bool => in_array($type, $forcedMediaServers, true),
        ));
        $this->fullMediaServerWalk = $fullMediaServerWalk;
        $this->reparseAbsoluteNumbers = $reparseAbsoluteNumbers;
        $passes = [];
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            if (isset($metadataProviderPasses[$type])) {
                $passes[$type] = $metadataProviderPasses[$type];
            }
        }
        $this->metadataProviderPasses = $passes;
        $this->forceReadNfo = $forceReadNfo;
        $this->leavesMediaInfoUnread = $leavesMediaInfoUnread;
        $this->detailedMediaInfoUpTo = max(0, $detailedMediaInfoUpTo);
        $this->recheck = $recheck;
    }

    /**
     * These gates with the mediainfo gap-fill left out, which is what a scan runs while Read
     * MediaInfo in Library Scans is off. Every other gate is kept.
     */
    public function leavingMediaInfoUnread(): self
    {
        return new self(
            reconcileFiles        : $this->reconcileFiles,
            populateMediaInfo     : $this->populateMediaInfo,
            forcePopulateMediaInfo: $this->forcePopulateMediaInfo,
            populateServarr       : $this->populateServarr,
            forcePopulateServarr  : $this->forcePopulateServarr,
            populatePlex          : $this->populatePlex,
            forcedMediaServers    : $this->forcedMediaServers,
            fullMediaServerWalk   : $this->fullMediaServerWalk,
            reparseAbsoluteNumbers: $this->reparseAbsoluteNumbers,
            metadataProviderPasses: $this->metadataProviderPasses,
            forceReadNfo          : $this->forceReadNfo,
            leavesMediaInfoUnread : true,
            detailedMediaInfoUpTo : $this->detailedMediaInfoUpTo,
            recheck               : $this->recheck,
        );
    }

    /**
     * These gates with a mediainfo gap-fill of up to `$files` files read in detail, which is what
     * a scan runs with while Detailed MediaInfo is Automatic. Every other gate is kept.
     */
    public function readingMediaInfoInDetailUpTo(int $files): self
    {
        return new self(
            reconcileFiles        : $this->reconcileFiles,
            populateMediaInfo     : $this->populateMediaInfo,
            forcePopulateMediaInfo: $this->forcePopulateMediaInfo,
            populateServarr       : $this->populateServarr,
            forcePopulateServarr  : $this->forcePopulateServarr,
            populatePlex          : $this->populatePlex,
            forcedMediaServers    : $this->forcedMediaServers,
            fullMediaServerWalk   : $this->fullMediaServerWalk,
            reparseAbsoluteNumbers: $this->reparseAbsoluteNumbers,
            metadataProviderPasses: $this->metadataProviderPasses,
            forceReadNfo          : $this->forceReadNfo,
            leavesMediaInfoUnread : $this->leavesMediaInfoUnread,
            detailedMediaInfoUpTo : $files,
            recheck               : $this->recheck,
        );
    }

    /**
     * Whether a mediainfo gap-fill that reads `$files` files in all reads them in detail, which
     * it does while it reads no more than {@see $detailedMediaInfoUpTo}.
     */
    public function readsMediaInfoInDetail(int $files): bool
    {
        return $files > 0 && $files <= $this->detailedMediaInfoUpTo;
    }

    /**
     * Every metadata provider type with the same pass.
     *
     * @return array<string, MetadataProviderPassKind>
     */
    public static function everyMetadataProvider(MetadataProviderPassKind $kind): array
    {
        return array_fill_keys(ConnectionRole::MetadataProvider->types(), $kind);
    }

    // The presets.

    /**
     * Reconciles the filesystem against the database, then gap-fills mediainfo and Servarr
     * data for newly discovered files. An existing unchanged file is skipped.
     */
    public static function scan(): self
    {
        return new self(
            reconcileFiles   : true,
            populateMediaInfo: true,
            populateServarr  : true,
            populatePlex     : true,
            metadataProviderPasses: self::everyMetadataProvider(MetadataProviderPassKind::Changed),
        );
    }

    /**
     * scan(), plus a force-refresh of all Servarr and media-server metadata for every title
     * in scope, comparing every row against the live sources.
     *
     * It does not raise `fullMediaServerWalk`. Comparing every row against the live source is
     * a statement about coverage rather than about how many items cross the wire to achieve
     * it, and the Jellyfin and Emby walk gets the same coverage by asking the server what
     * changed and reconciling the item count, which is what makes this preset a daily schedule
     * rather than a 2 h 39 m one. Servarr and Plex still refresh in full.
     */
    public static function scanAndUpdate(): self
    {
        return new self(
            reconcileFiles      : true,
            populateMediaInfo   : true,
            forcePopulateServarr: true,
            forcedMediaServers  : ConnectionRole::MediaServer->types(),
            reparseAbsoluteNumbers: true,
            metadataProviderPasses: self::everyMetadataProvider(MetadataProviderPassKind::Missing),
        );
    }

    /**
     * The fallback for anything Scan & Update does not catch: it rechecks everything Tabularr
     * holds from every source except MediaInfo, which Re-read MediaInfo covers, and writes only
     * what is stale or wrong, so a run over a library where nothing changed writes nothing.
     *
     * It is Scan & Update with three more things. Jellyfin and Emby are walked in full rather than
     * from what they say changed, every metadata provider fetches every title in scope rather than
     * only the missing ones, which the daily refresh from each provider's list of changes cannot
     * prove current, and every NFO file is read and compared by its content, which a walk reads
     * only when its size or modification time moved. The `recheck` gate makes the provider passes
     * and the NFO read compare before they write. The media managers and Plex are read in full by
     * Scan & Update already. See docs/LIBRARY_SCAN_CONTRACT.md "Deep Scan & Update rechecks
     * every source".
     */
    public static function deepScanAndUpdate(): self
    {
        return new self(
            reconcileFiles       : true,
            populateMediaInfo    : true,
            forcePopulateServarr : true,
            forcedMediaServers   : ConnectionRole::MediaServer->types(),
            fullMediaServerWalk  : true,
            reparseAbsoluteNumbers: true,
            metadataProviderPasses: self::everyMetadataProvider(MetadataProviderPassKind::Every),
            recheck              : true,
        );
    }

    /**
     * Force-regenerates mediainfo for every live file in scope, with no file discovery and no
     * Servarr sync.
     */
    public static function forcePopulateMediaInfo(): self
    {
        return new self(forcePopulateMediaInfo: true);
    }

    /**
     * Re-reads filenames for canonical anime absolute ordinals. The walk also adds new files,
     * so the mediainfo gap fill queues them for the media-info phase, as a plain scan does.
     */
    public static function reparseAbsoluteNumbers(): self
    {
        return new self(
            reconcileFiles        : true,
            populateMediaInfo     : true,
            reparseAbsoluteNumbers: true,
        );
    }

    /**
     * Force-refreshes Servarr data for every title in scope, with no file discovery and no
     * mediainfo.
     */
    public static function forcePopulateServarr(): self
    {
        return new self(forcePopulateServarr: true);
    }

    /**
     * Force-refreshes one media server's data for every in-scope, app-overlapping library,
     * with no file discovery, no mediainfo and no Servarr. A server that walks from an
     * incremental baseline re-reads every item, and a type that is no media server forces
     * nothing.
     */
    public static function forcePopulateMediaServer(string $type): self
    {
        return new self(
            forcedMediaServers : [$type],
            fullMediaServerWalk: ConnectionTypes::find($type)->incrementalWalk ?? false,
        );
    }

    /**
     * Force-regenerates mediainfo, Servarr and every media server for every file and title in
     * scope, with no file discovery.
     */
    public static function forcePopulateAll(): self
    {
        return new self(
            forcePopulateMediaInfo: true,
            forcePopulateServarr  : true,
            forcedMediaServers    : ConnectionRole::MediaServer->types(),
            fullMediaServerWalk   : true,
            metadataProviderPasses: self::everyMetadataProvider(MetadataProviderPassKind::Every),
        );
    }

    /**
     * Fetches one metadata provider's data again for every movie and series in scope, with no
     * file discovery, no mediainfo and no other source. Turning a provider on queues it.
     */
    public static function forcePopulateMetadataProvider(string $type): self
    {
        return new self(metadataProviderPasses: [$type => MetadataProviderPassKind::Every]);
    }

    /**
     * Fetches what one metadata provider lacks for every movie and series in scope, and searches
     * by name for the titles no source names, with no file discovery, no mediainfo and no other
     * source. A Missing view on Metadata Matches queues it.
     */
    public static function searchMissingMetadataProvider(string $type): self
    {
        return new self(metadataProviderPasses: [$type => MetadataProviderPassKind::Missing]);
    }

    /**
     * Fetches the titles one metadata provider owes an answer and nothing else. Saving a library
     * path's language or episode order owes the titles it changes and queues it.
     */
    public static function fetchOwedMetadataProvider(string $type): self
    {
        return new self(metadataProviderPasses: [$type => MetadataProviderPassKind::Owed]);
    }

    /**
     * Refetches the titles each metadata provider's change feed names since its last read,
     * with no file discovery, no mediainfo and no other source. A daily schedule runs it.
     */
    public static function refreshMetadataProviders(): self
    {
        return new self(metadataProviderPasses: self::everyMetadataProvider(MetadataProviderPassKind::Refresh));
    }

    /**
     * Reads every NFO file in scope again, with no reconcile, no mediainfo and no other source.
     */
    public static function forceReadNfo(): self
    {
        return new self(forceReadNfo: true);
    }

    /**
     * Parses a preset name string into a ScanGates instance.
     *
     * The names are the persisted form and appear in schedule options and CLI arguments, so
     * they are spelled out here rather than derived from the method names: `scan`,
     * `scan-and-update`, `deep-scan-and-update`, `force-populate-mediainfo`,
     * `force-absolute-numbers`, `force-populate-servarr`, `force-populate-all`,
     * `get-recent-changes-from-metadata-providers`, `force-read-nfo`, {@see mediaServerPreset()} of each media server and
     * metadata provider type, such as `force-populate-plex`, and {@see searchMissingPreset()} and
     * {@see fetchOwedPreset()} of each metadata provider type.
     *
     * An unknown or empty name falls back to `scan-and-update`.
     */
    public static function fromString(string $name): self
    {
        $gates = match ($name) {
            'scan' => self::scan(),
            'scan-and-update' => self::scanAndUpdate(),
            'deep-scan-and-update' => self::deepScanAndUpdate(),
            'force-populate-mediainfo' => self::forcePopulateMediaInfo(),
            'force-absolute-numbers' => self::reparseAbsoluteNumbers(),
            'force-populate-servarr' => self::forcePopulateServarr(),
            'force-populate-all' => self::forcePopulateAll(),
            self::REFRESH_METADATA_PROVIDERS => self::refreshMetadataProviders(),
            self::FORCE_READ_NFO => self::forceReadNfo(),
            default => null,
        };
        if ($gates !== null) {
            return $gates;
        }

        $type = self::mediaServerOf($name, self::mediaServerPreset(...));
        if ($type !== null) {
            return self::forcePopulateMediaServer($type);
        }
        foreach (ConnectionRole::MetadataProvider->types() as $providerType) {
            if (self::mediaServerPreset($providerType) === $name) {
                return self::forcePopulateMetadataProvider($providerType);
            }
        }
        $missingFrom = self::searchMissingProviderOf($name);
        if ($missingFrom !== null) {
            return self::searchMissingMetadataProvider($missingFrom);
        }
        $owedBy = self::fetchOwedProviderOf($name);
        if ($owedBy !== null) {
            return self::fetchOwedMetadataProvider($owedBy);
        }

        return self::scanAndUpdate();
    }

    /**
     * The inverse of {@see fromString()}, naming the preset a gate set came from, for the
     * `scan_gates` value that goes back into a task payload and for logging.
     *
     * It lives beside the parser it inverts, so one most-specific-first ladder is edited when
     * a preset is added. A second copy drifts, and the failure mode is a launch payload naming
     * the wrong preset, which runs a real scan of the wrong shape and reports success.
     *
     * The order matters, because a combination case is tested before the single gates it also
     * satisfies.
     */
    public function presetName(): string
    {
        if ($this->reconcileFiles && $this->forcePopulateServarr && $this->fullMediaServerWalk) {
            return 'deep-scan-and-update';
        }
        if ($this->forcePopulateMediaInfo && $this->forcePopulateServarr) {
            return 'force-populate-all';
        }
        if ($this->forcePopulateServarr && $this->reconcileFiles) {
            return 'scan-and-update';
        }
        if ($this->reconcileFiles && $this->populateServarr) {
            return 'scan';
        }
        if ($this->forceReadNfo) {
            return self::FORCE_READ_NFO;
        }
        if ($this->reparseAbsoluteNumbers) {
            return 'force-absolute-numbers';
        }
        if ($this->forcePopulateMediaInfo) {
            return 'force-populate-mediainfo';
        }
        if ($this->forcePopulateServarr) {
            return 'force-populate-servarr';
        }
        if ($this->forcedMediaServers !== []) {
            return self::mediaServerPreset($this->forcedMediaServers[0]);
        }
        if (in_array(MetadataProviderPassKind::Refresh, $this->metadataProviderPasses, true)) {
            return self::REFRESH_METADATA_PROVIDERS;
        }
        if (count($this->metadataProviderPasses) === 1 && in_array(MetadataProviderPassKind::Missing, $this->metadataProviderPasses, true)) {
            return self::searchMissingPreset((string) array_key_first($this->metadataProviderPasses));
        }
        if (count($this->metadataProviderPasses) === 1 && in_array(MetadataProviderPassKind::Owed, $this->metadataProviderPasses, true)) {
            return self::fetchOwedPreset((string) array_key_first($this->metadataProviderPasses));
        }
        if ($this->metadataProviderPasses !== []) {
            return self::mediaServerPreset((string) array_key_first($this->metadataProviderPasses));
        }
        return 'scan-and-update';
    }

    // The helpers.

    /** The preset that reads every NFO file in scope again. */
    public const string FORCE_READ_NFO = 'force-read-nfo';

    /** The preset that refreshes every metadata provider from its change feed. */
    public const string REFRESH_METADATA_PROVIDERS = 'refresh-metadata-providers';

    /**
     * The preset that force-refreshes one media server or metadata provider type, such as
     * `force-populate-plex`.
     */
    public static function mediaServerPreset(string $type): string
    {
        return 'force-populate-' . $type;
    }

    /**
     * The preset that fetches what one metadata provider type lacks, such as
     * `search-missing-themoviedb`. It runs under that provider's Get Latest task.
     */
    public static function searchMissingPreset(string $type): string
    {
        return 'search-missing-' . $type;
    }

    /**
     * The preset that fetches what one metadata provider type owes, such as
     * `fetch-owed-themoviedb`. It runs under that provider's Get Latest task too.
     */
    public static function fetchOwedPreset(string $type): string
    {
        return 'fetch-owed-' . $type;
    }

    /**
     * The metadata provider type whose {@see searchMissingPreset()} is `$name`, or null when
     * `$name` is no such preset.
     */
    public static function searchMissingProviderOf(string $name): ?string
    {
        return self::metadataProviderOf($name, self::searchMissingPreset(...));
    }

    /**
     * The metadata provider type whose {@see fetchOwedPreset()} is `$name`, or null when `$name`
     * is no such preset.
     */
    public static function fetchOwedProviderOf(string $name): ?string
    {
        return self::metadataProviderOf($name, self::fetchOwedPreset(...));
    }

    /** @param \Closure(string): string $nameOf */
    private static function metadataProviderOf(string $name, \Closure $nameOf): ?string
    {
        foreach (ConnectionRole::MetadataProvider->types() as $type) {
            if ($nameOf($type) === $name) {
                return $type;
            }
        }

        return null;
    }

    /**
     * The media server type whose name, as `$nameOf` builds it, is `$name`, or null when no
     * media server type has that name.
     *
     * @param \Closure(string): string $nameOf
     */
    private static function mediaServerOf(string $name, \Closure $nameOf): ?string
    {
        foreach (ConnectionRole::MediaServer->types() as $type) {
            if ($nameOf($type) === $name) {
                return $type;
            }
        }

        return null;
    }

    /**
     * `fullMediaServerWalk` is absent, because it modifies the Jellyfin-family gates rather
     * than being a gate of its own, and alone it would schedule a scan with nothing to do.
     */
    public function hasAnyGateEnabled(): bool
    {
        return $this->reconcileFiles
            || $this->populateMediaInfo
            || $this->forcePopulateMediaInfo
            || $this->populateServarr
            || $this->forcePopulateServarr
            || $this->populatePlex
            || $this->reparseAbsoluteNumbers
            || $this->forceReadNfo
            || $this->hasAnyForceMediaServer()
            || $this->metadataProviderPasses !== [];
    }

    /** The pass a metadata provider type runs in this scan, or null when it runs none. */
    public function metadataProviderPass(string $type): ?MetadataProviderPassKind
    {
        return $this->metadataProviderPasses[$type] ?? null;
    }

    /**
     * Whether the scanner runs the mediainfo gap-fill, meaning the populate gate is on, the
     * force gate off, because the force pass subsumes the gap-fill, and the gap-fill not left
     * unread.
     */
    public function shouldPopulateMediaInfo(): bool
    {
        return $this->populateMediaInfo && !$this->forcePopulateMediaInfo && !$this->leavesMediaInfoUnread;
    }

    /**
     * Whether this scan would run the mediainfo gap-fill and leaves it unread instead, so the
     * files its walk found wait for Read Missing MediaInfo or a later scan.
     */
    public function leavesGapFillUnread(): bool
    {
        return $this->populateMediaInfo && !$this->forcePopulateMediaInfo && $this->leavesMediaInfoUnread;
    }

    /**
     * Whether this scan reads once more the files whose MediaInfo reads timed out, which a
     * plain scan skips until they change. Scan & Update and Deep Scan & Update do, because
     * asking again about what an earlier scan settled is a refresh, and a share that stalled on
     * a file may serve it now. A forced MediaInfo read asks every file anyway, and a scan that
     * leaves MediaInfo unread reads none.
     */
    public function readsTimedOutFilesOnceMore(): bool
    {
        return $this->reconcileFiles && $this->forcePopulateServarr && $this->shouldPopulateMediaInfo();
    }

    /**
     * Whether the scanner runs the Servarr gap-fill, meaning the populate gate is on and the
     * force gate off, because the force pass subsumes the gap-fill.
     */
    public function shouldPopulateServarr(): bool
    {
        return $this->populateServarr && !$this->forcePopulateServarr;
    }

    /**
     * Whether the scanner runs the Plex gap-fill, meaning the populate gate is on and the
     * force gate off, because the force pass subsumes the gap-fill.
     */
    public function shouldPopulatePlex(): bool
    {
        return $this->populatePlex && !$this->hasAnyForceMediaServer();
    }

    /**
     * Whether this run raises every gate `$other` raises, so running it does what `$other` does.
     *
     * A force gate raises its gap-fill too, because the force pass subsumes it. Deep Scan &
     * Update covers Scan & Update, and `forcePopulateAll()` covers each single source.
     */
    public function covers(self $other): bool
    {
        $raises = [
            [$other->reconcileFiles, $this->reconcileFiles],
            [$other->populateMediaInfo, $this->populateMediaInfo || $this->forcePopulateMediaInfo],
            [$other->forcePopulateMediaInfo, $this->forcePopulateMediaInfo],
            [$other->populateServarr, $this->populateServarr || $this->forcePopulateServarr],
            [$other->forcePopulateServarr, $this->forcePopulateServarr],
            [$other->populatePlex, $this->populatePlex || $this->hasAnyForceMediaServer()],
            [$other->fullMediaServerWalk, $this->fullMediaServerWalk],
            [$other->reparseAbsoluteNumbers, $this->reparseAbsoluteNumbers],
            [$other->forceReadNfo, $this->forceReadNfo],
            [$other->recheck, $this->recheck],
        ];
        foreach ($raises as [$wanted, $raised]) {
            if ($wanted && !$raised) {
                return false;
            }
        }

        foreach ($other->metadataProviderPasses as $type => $kind) {
            $raised = $this->metadataProviderPasses[$type] ?? null;
            if ($raised === null || !$raised->covers($kind)) {
                return false;
            }
        }

        return array_diff($other->forcedMediaServers, $this->forcedMediaServers) === [];
    }

    /** Whether any explicit media-server force action is enabled. */
    public function hasAnyForceMediaServer(): bool
    {
        return $this->forcedMediaServers !== [];
    }

    /** Whether this scan force-refreshes the given media server type. */
    public function forcesMediaServer(string $type): bool
    {
        return in_array($type, $this->forcedMediaServers, true);
    }
}
