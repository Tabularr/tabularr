<?php

declare(strict_types=1);

namespace App\Library\ValueObjects;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionScanWeights;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Files\FileTypeService;

/**
 * The work phases a library scan can run, in execution order.
 *
 * A scan is a sequence of gated passes: reconcile the filesystem, match companion files, read
 * the NFO files, generate mediainfo, sync each media manager, sync each media server, check the changed files
 * those did not list, fetch from each metadata provider, which reads the ids the others wrote,
 * and merge. {@see ScanGates} and connected-provider availability decide which run. Progress
 * is reported per phase rather than only while the reconcile walk moves the bar, which would
 * leave every later phase looking frozen.
 *
 * Every stretch of a scan belongs to a phase, so the phase times add up to the run's. The
 * companion pass, the unlisted-file check and the final merge ran for 7 hours of a large library's
 * first scan under no phase at all, and the monitor showed nothing moving.
 *
 * Reconcile, companions, nfo, mediainfo, unlisted and merge are fixed. Every other phase is one
 * connection type of the media manager, media server or metadata provider role, read from
 * {@see ConnectionTypes}, and its `value` is the type string. The values are persisted, riding
 * in the `scan_phase` progress payloads and in the stage lists of running jobs, so a phase's
 * value never changes.
 *
 * There is one instance per value, so `===` compares two phases. The instances hold only their
 * value and read the catalog when asked, so they carry no state between worker requests.
 *
 * `weight()` is the phase's relative share of a scan's wall-clock cost. The absolute numbers
 * mean nothing on their own, because {@see ScanPlan} normalizes them across only the phases a
 * given scan runs.
 *
 * The order of {@see ordered()} matches the order {@see \App\Library\Scanner\LibraryScanner}
 * and {@see \App\Library\Scanner\ScanEnrichmentRunner} execute the phases in, or the
 * percent moves backwards mid-run.
 */
final class ScanPhase
{
    private const string RECONCILE = 'reconcile';

    private const string MEDIA_INFO = 'mediainfo';

    private const string COMPANIONS = 'companions';

    private const string NFO = 'nfo';

    private const string UNLISTED = 'unlisted';

    private const string MERGE = 'merge';

    /** @var array<string, self> */
    private static array $instances = [];

    private function __construct(public readonly string $value) {}

    /** Walk the filesystem and reconcile every file against the database. */
    public static function reconcile(): self
    {
        return self::$instances[self::RECONCILE] ??= new self(self::RECONCILE);
    }

    /** Generate or refresh mediainfo for the in-scope files. */
    public static function mediaInfo(): self
    {
        return self::$instances[self::MEDIA_INFO] ??= new self(self::MEDIA_INFO);
    }

    /** Move each companion file walked before its media onto the item its media created. */
    public static function companions(): self
    {
        return self::$instances[self::COMPANIONS] ??= new self(self::COMPANIONS);
    }

    /** Read the NFO files that are new or changed, or all of them in a forced read. */
    public static function nfo(): self
    {
        return self::$instances[self::NFO] ??= new self(self::NFO);
    }

    /** Check the changed files a media manager or media server read did not list. */
    public static function unlisted(): self
    {
        return self::$instances[self::UNLISTED] ??= new self(self::UNLISTED);
    }

    /** The one canonical metadata merge after every source has written. */
    public static function merge(): self
    {
        return self::$instances[self::MERGE] ??= new self(self::MERGE);
    }

    /** The phase of a media manager, media server or metadata provider type, or null for any other type. */
    public static function forType(string $type): ?self
    {
        $role = ConnectionTypes::find($type)?->role;
        if ($role !== ConnectionRole::MediaManager && $role !== ConnectionRole::MediaServer && $role !== ConnectionRole::MetadataProvider) {
            return null;
        }

        return self::$instances[$type] ??= new self($type);
    }

    /** The phase a persisted value names, or null for a value no phase has. */
    public static function tryFrom(string $value): ?self
    {
        return match ($value) {
            self::RECONCILE => self::reconcile(),
            self::COMPANIONS => self::companions(),
            self::NFO => self::nfo(),
            self::MEDIA_INFO => self::mediaInfo(),
            self::UNLISTED => self::unlisted(),
            self::MERGE => self::merge(),
            default => self::forType($value),
        };
    }

    /**
     * The phases in execution order, the canonical sequence a plan is built from.
     *
     * @return list<self>
     */
    public static function ordered(): array
    {
        return [
            self::reconcile(),
            self::companions(),
            self::nfo(),
            self::mediaInfo(),
            ...self::mediaManagers(),
            ...self::mediaServers(),
            self::unlisted(),
            ...self::metadataProviders(),
            self::merge(),
        ];
    }

    /**
     * Whether this phase can run as a lane beside media info: a media manager or a media
     * server. See docs/LIBRARY_SCAN_CONTRACT.md "Running phases in parallel".
     */
    public function isLaneable(): bool
    {
        return $this->mediaManagerType() !== null || $this->mediaServerType() !== null;
    }

    /**
     * Whether the stage row shows this phase's unit count.
     *
     * A media server counts libraries, which is the bar's unit and not a reader's. A large library's
     * first scan showed `Emby 20/24` for an hour and `Plex 3/3`, and nobody could say what
     * either meant. Its row says the walk's own count instead, `Music: 30,500 of 59,200
     * tracks`, in the note.
     */
    public function showsUnitCount(): bool
    {
        return $this->mediaServerType() === null;
    }

    /**
     * The metadata provider phases in execution order, one per type, in the catalog's order.
     * They run after every media manager and media server phase, whose ids they read.
     *
     * @return list<self>
     */
    public static function metadataProviders(): array
    {
        return self::forTypes(ConnectionRole::MetadataProvider->types());
    }

    /** The `connections.type` a metadata provider phase fetches from, or null for any other phase. */
    public function metadataProviderType(): ?string
    {
        return $this->descriptor()?->role === ConnectionRole::MetadataProvider ? $this->value : null;
    }

    /**
     * The media manager phases in execution order, one per type, in the catalog's order.
     *
     * @return list<self>
     */
    public static function mediaManagers(): array
    {
        return self::forTypes(ConnectionRole::MediaManager->types());
    }

    /**
     * The media server phases in execution order, one per type, in the catalog's order.
     *
     * @return list<self>
     */
    public static function mediaServers(): array
    {
        return self::forTypes(ConnectionRole::MediaServer->types());
    }

    /** The `connections.type` a media manager phase syncs, or null for any other phase. */
    public function mediaManagerType(): ?string
    {
        return $this->descriptor()?->role === ConnectionRole::MediaManager ? $this->value : null;
    }

    /** The `connections.type` a media server phase syncs, or null for any other phase. */
    public function mediaServerType(): ?string
    {
        return $this->descriptor()?->role === ConnectionRole::MediaServer ? $this->value : null;
    }

    /**
     * Whether this media manager syncs the music albums a scan may hold back until their media
     * info is read. Its artist resolution reads the MusicBrainz ids media info writes.
     */
    public function syncsMusicAlbums(): bool
    {
        return $this->descriptor()?->libraryKind === MediaKind::Music;
    }

    /**
     * The phase name for the dashboard's live log line.
     *
     * "mediainfo" is one word everywhere a user reads it. It names the tool this phase shells
     * out to, MediaArea's `mediainfo`, rather than the two English words, and splitting it
     * reads as a generic noun phrase rather than the thing the phase runs. The same holds in
     * {@see shortLabel()}.
     */
    public function label(): string
    {
        return match ($this->value) {
            self::RECONCILE => 'Scanning files',
            self::COMPANIONS => 'Matching companion files',
            self::NFO => 'Reading NFO files',
            self::MEDIA_INFO => 'Reading MediaInfo',
            self::UNLISTED => 'Checking unlisted files',
            self::MERGE => 'Merging metadata',
            default => 'Updating ' . $this->shortLabel() . ' data',
        };
    }

    /**
     * The phase name as it appears inside a multi-lane line, where every character competes
     * with a number for the roughly 45 visible characters of a dashboard chip.
     *
     * {@see label()} is the sentence form for a line that names one phase and has room. In a
     * group line the sentence around it implies the verb, so "Updating Jellyfin data 3/8"
     * spends 15 characters repeating "updating" and "data", and five lanes of that push the
     * number off the end of the chip.
     */
    public function shortLabel(): string
    {
        return match ($this->value) {
            self::RECONCILE => 'Files',
            self::COMPANIONS => 'Companion files',
            self::NFO => 'NFO files',
            self::MEDIA_INFO => 'MediaInfo',
            self::UNLISTED => 'Unlisted files',
            self::MERGE => 'Metadata merge',
            default => $this->descriptor()->label ?? $this->value,
        };
    }

    /**
     * The phase's name in the scan's task window, where each lane has a row and the group line
     * names every lane. A connection phase goes by its type's short name, so TheTVDB's lane reads
     * TVDB beside TMDB, and every other phase by {@see shortLabel()}.
     */
    public function laneLabel(): string
    {
        return $this->descriptor()?->laneName() ?? $this->shortLabel();
    }

    /** The plural noun for this phase's countable work unit, as in "320 of 4,110 files". */
    public function unit(): string
    {
        return match ($this->value) {
            self::RECONCILE, self::NFO, self::MEDIA_INFO, self::UNLISTED => 'files',
            self::COMPANIONS, self::MERGE => 'titles',
            default => $this->descriptor()->scanUnit ?? 'titles',
        };
    }

    /**
     * The baseline relative cost, used when no scan-specific calibration applies.
     * {@see ScanPlan} owns the calibrated weights, because a delta scan and a force update have
     * different cost shapes.
     */
    public function weight(): int
    {
        return match ($this->value) {
            self::RECONCILE => 45,
            self::MEDIA_INFO => 30,
            self::NFO => 2,
            self::COMPANIONS, self::UNLISTED, self::MERGE => $this->tailPercent() ?? 1,
            default => $this->scanWeights()->baseline,
        };
    }

    /**
     * A tail phase's fixed percent of the scan's band, or null for a phase weighed against
     * the others. See {@see ScanPlan::COMPANIONS_PERCENT}.
     */
    public function tailPercent(): ?int
    {
        return match ($this->value) {
            self::COMPANIONS => ScanPlan::COMPANIONS_PERCENT,
            self::UNLISTED => ScanPlan::UNLISTED_PERCENT,
            self::MERGE => ScanPlan::MERGE_PERCENT,
            default => null,
        };
    }

    /** The kind of media a media manager phase's library holds, or null for any other phase. */
    public function libraryKind(): ?MediaKind
    {
        return $this->mediaManagerType() === null ? null : $this->descriptor()?->libraryKind;
    }

    /**
     * The time in microseconds a media server phase's forced pass takes per file it reads, its
     * type's {@see \App\Connections\Registry\ConnectionScopeCosts::$scanWalkFileMicroseconds},
     * or 0 for any other phase.
     */
    public function forcedFileMicroseconds(): int
    {
        return $this->mediaServerType() === null ? 0 : ($this->descriptor()->scopeCosts->scanWalkFileMicroseconds ?? 0);
    }

    /** A connection phase's weights in every scan shape. Reconcile and mediainfo have the defaults. */
    public function scanWeights(): ConnectionScanWeights
    {
        return $this->descriptor()->scanWeights ?? new ConnectionScanWeights();
    }

    /**
     * The file categories whose new or changed files make a title this phase's connection reads
     * again, or null for every category. See docs/LIBRARY_SCAN_CONTRACT.md "Which files make a
     * title changed for a source".
     *
     * @return list<string>|null
     */
    public function changedFileCategories(): ?array
    {
        return $this->descriptor()?->changedFileCategories;
    }

    /**
     * The category a new or changed file with the extension enters the changed-title ledger
     * with: its `FileTypeService` category when some source names that category, or null when
     * none does. A null category is every source's, so a disc image, a `.strm` file, or a file
     * with no extension changes its title for every source.
     */
    public static function changedFileCategory(string $extension): ?string
    {
        $category = FileTypeService::getCategory($extension);
        foreach (ConnectionTypes::all() as $descriptor) {
            if ($descriptor->changedFileCategories !== null && in_array($category, $descriptor->changedFileCategories, true)) {
                return $category;
            }
        }

        return null;
    }

    /**
     * Whether a new or changed file of the category makes some media manager read its title
     * again. A null category, {@see changedFileCategory()}, does.
     */
    public static function mediaManagersRead(?string $fileCategory): bool
    {
        if ($fileCategory === null) {
            return true;
        }
        foreach (self::mediaManagers() as $phase) {
            $categories = $phase->changedFileCategories();
            if ($categories === null || in_array($fileCategory, $categories, true)) {
                return true;
            }
        }

        return false;
    }

    private function descriptor(): ?ConnectionTypeDescriptor
    {
        return ConnectionTypes::find($this->value);
    }

    /**
     * @param list<string> $types
     * @return list<self>
     */
    private static function forTypes(array $types): array
    {
        $phases = [];
        foreach ($types as $type) {
            $phase = self::forType($type);
            if ($phase !== null) {
                $phases[] = $phase;
            }
        }

        return $phases;
    }
}
