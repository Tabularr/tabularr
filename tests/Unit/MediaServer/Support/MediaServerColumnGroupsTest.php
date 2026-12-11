<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Support;

use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Notifications\ChatNotificationFacts;
use App\Web\Config\Feature;
use PHPUnit\Framework\TestCase;

/**
 * The generated media-server group set.
 *
 * Every assertion here enumerates the LIVE registry ({@see MediaServerService::cases()},
 * {@see MediaServerColumnGroups::allGroups()}) rather than a copied list of group names.
 * A test that loops its own constant cannot see a new entry, so it would pass
 * vacuously the day a fourth service is added, which is exactly the moment these
 * invariants matter.
 */
final class MediaServerColumnGroupsTest extends TestCase
{
    public function testEveryServiceAndGrainGetsAGroup(): void
    {
        $keys = array_column(MediaServerColumnGroups::allGroups(), 'key');

        $expected = count(MediaServerColumnGroups::grains()) * count(MediaServerService::cases());
        self::assertCount($expected, $keys, 'one group per grain per service');
        self::assertSame($keys, array_unique($keys), 'group keys must be unique');

        foreach (MediaServerColumnGroups::grains() as $grain) {
            foreach (MediaServerService::cases() as $service) {
                self::assertContains($service->value . '_' . $grain, $keys);
            }
        }

        // No cross-service group: the unified `mediaserver_*` set was removed because a
        // whole-row winner across services is neither the merged truth (`title`, which
        // coalesces per field) nor what one server says. See the class docblock.
        foreach ($keys as $key) {
            self::assertStringStartsNotWith('mediaserver_', $key);
        }
    }

    /**
     * Aliases must be unique across the generated set AND must not collide with the
     * aliases the query builder already joins under. A collision is not a loud failure:
     * SQLite happily resolves the duplicate to whichever table it bound last, so the
     * column renders someone else's data.
     */
    public function testEveryGeneratedAliasIsUnique(): void
    {
        // Aliases MediaTableJoins::buildJoinSql() emits for non-media-server rows.
        $existing = ['mf', 'mi', 'mt', 'mvo', 'me', 'mei_primary', 'mg', 'mv', 'ma', 'mx', 'mm', 'mtp', 'sat', 'svo', 'se', 'sf', 'l'];

        $aliases = [];
        foreach (MediaServerColumnGroups::allGroups() as $group) {
            $alias = MediaServerColumnGroups::alias($group['service'], $group['grain']);
            self::assertNotSame('', $alias, "group {$group['key']} must have an alias");
            $aliases[] = $alias;
        }

        self::assertSame($aliases, array_unique($aliases), 'generated aliases collide with each other');
        self::assertSame([], array_intersect($aliases, $existing), 'generated aliases collide with existing joins');
    }

    /** Only the title and file grains have a library, so only they offer the Library column. */
    public function testOnlyTitleAndFileGrainsOfferALibraryColumn(): void
    {
        foreach (MediaServerColumnGroups::grains() as $grain) {
            self::assertSame(
                $grain === 'title' || $grain === 'file',
                in_array('library_title', MediaServerColumnGroups::columnsFor($grain), true),
                "{$grain} grain",
            );
        }
    }

    public function testParseRoundTripsEveryGroupKey(): void
    {
        foreach (MediaServerColumnGroups::allGroups() as $group) {
            $parsed = MediaServerColumnGroups::parse($group['key']);
            self::assertNotNull($parsed, "{$group['key']} must parse");
            self::assertSame($group['service'], $parsed['service']);
            self::assertSame($group['grain'], $parsed['grain']);
        }
    }

    public function testParseRejectsNonMediaServerGroups(): void
    {
        foreach (['title', 'file', 'mediamanager_title', 'mediamanager_file', 'general', 'video', 'people', 'music', 'calc_title', '', 'plex', 'plex_bogus', 'bogus_title'] as $key) {
            self::assertNull(MediaServerColumnGroups::parse($key), "'$key' is not a media-server group");
        }
    }

    /**
     * Plex keeps the aliases `pt`/`pvo`/`pe`/`pf`, which are generated and not spelled out.
     */
    public function testPlexKeepsItsPhaseOneAliases(): void
    {
        self::assertSame('pt', MediaServerColumnGroups::alias(MediaServerService::from('plex'), 'title'));
        self::assertSame('pvo', MediaServerColumnGroups::alias(MediaServerService::from('plex'), 'volume'));
        self::assertSame('pe', MediaServerColumnGroups::alias(MediaServerService::from('plex'), 'entry'));
        self::assertSame('pf', MediaServerColumnGroups::alias(MediaServerService::from('plex'), 'file'));
    }

    /**
     * Every service's group is a view over one physical table and therefore exposes the same
     * columns, which a per-service column would break, as MEDIA_SERVERS.md "The satellite tables"
     * says. The one exception is a field that reads no satellite column, such as Plex's Not Sent by
     * Tabularr, which the service's descriptor adds after the shared columns.
     */
    public function testEveryGroupOfAGrainExposesTheSameColumns(): void
    {
        $catalogColumns = MediaColumnReferenceCatalog::groupColumns();
        $catalogTables = MediaColumnReferenceCatalog::groupTables();

        foreach (MediaServerColumnGroups::allGroups() as $group) {
            self::assertArrayHasKey($group['key'], $catalogColumns, "{$group['key']} missing from the catalog");
            self::assertSame(
                [...MediaServerColumnGroups::columnsFor($group['grain']), ...MediaServerColumnGroups::serviceColumnsOf($group['service'], $group['grain'])],
                $catalogColumns[$group['key']],
                "{$group['key']} must expose its grain's columns",
            );
            foreach (MediaServerColumnGroups::serviceColumnsOf($group['service'], $group['grain']) as $own) {
                self::assertNotContains($own, MediaServerColumnGroups::columnsFor($group['grain']), "{$group['key']}.{$own} must read no satellite column");
            }
            self::assertSame(
                MediaServerColumnGroups::tableFor($group['grain']),
                $catalogTables[$group['key']],
                "{$group['key']} must read its grain's table",
            );
        }
    }

    /**
     * The column builder and the filter builder must agree on every heading. The
     * existing consistency rule, extended to the generated groups. Both now read
     * {@see MediaServerColumnGroups::label()}, which is what makes this hold by
     * construction rather than by vigilance.
     */
    public function testBothBuildersLabelEveryMediaServerGroupIdentically(): void
    {
        // The filter builder is a LIST of group objects naming their group in `group`.
        $filterLabels = [];
        foreach (MediaTableMetadata::filterBuilderCatalog() as $entry) {
            $groupKey = $entry['group'] ?? null;
            if (is_string($groupKey)) {
                $filterLabels[$groupKey] = $entry['label'] ?? null;
            }
        }

        foreach (MediaServerColumnGroups::allGroups() as $group) {
            $expected = MediaServerColumnGroups::label($group['service'], $group['grain']);
            self::assertNotSame('', $expected);
            self::assertSame($expected, MediaColumnReferenceCatalog::groupLabel($group['key']));

            self::assertArrayHasKey($group['key'], $filterLabels, "{$group['key']} missing from the filter builder");
            self::assertSame($expected, $filterLabels[$group['key']]);
        }
    }

    /** Every heading names its service. */
    public function testLabelsAreServiceSpecific(): void
    {
        self::assertSame('Plex Title', MediaServerColumnGroups::label(MediaServerService::from('plex'), 'title'));
        self::assertSame('Jellyfin Season / Disc', MediaServerColumnGroups::label(MediaServerService::from('jellyfin'), 'volume'));
        self::assertSame('Emby Episode / Track', MediaServerColumnGroups::label(MediaServerService::from('emby'), 'entry'));
        self::assertSame('Emby File', MediaServerColumnGroups::label(MediaServerService::from('emby'), 'file'));
    }

    /**
     * The Episode Match column's values are Shows Another Episode and Not Matched, which differ
     * from the name of the page Media Server: No Match that lists both kinds, so a person never reads
     * one kind's name as the page's. The stored values stay `another` and `unmatched`, so no saved
     * filter or rule changes.
     */
    public function testTheShownEpisodeValuesAreShowsAnotherEpisodeAndNotMatched(): void
    {
        self::assertSame(['another' => 'Shows Another Episode', 'unmatched' => 'Not Matched'], MediaServerColumnGroups::shownEpisodeLabels());
        self::assertSame('Shows Another Episode', ShownEpisodeKind::Another->label());
    }

    /**
     * Every place that names a kind, the Metadata page's switch and Setup's Features step, the
     * filter value, and a notification's fact, names it with the same words.
     */
    public function testEveryPlaceNamesEachKindAlike(): void
    {
        foreach (ShownEpisodeKind::cases() as $kind) {
            self::assertSame($kind->label(), Feature::WrongEpisodes->setting($kind->setting())->label ?? null, $kind->value);
        }
        self::assertSame(ShownEpisodeKind::Another->label(), ChatNotificationFacts::FACTS['episode.mismatch']['another']);
        self::assertSame(ShownEpisodeKind::Unmatched->label(), ChatNotificationFacts::FACTS['episode.mismatch']['not_matched']);
    }

    /**
     * The column that holds those values is named Episode Match on every media server, so a rule
     * reads `Episode Match = "Shows Another Episode"` and never names the episode twice. The field key
     * stays `shown_episode`, so no saved filter, style, or rule changes.
     */
    public function testTheShownEpisodeColumnIsNamedEpisodeMatch(): void
    {
        $fields = MediaTableMetadata::filterFields();
        foreach (['plex', 'jellyfin', 'emby'] as $service) {
            self::assertSame('Episode Match', $fields[$service . '_entry.shown_episode']['label'] ?? null, $service);
        }
        self::assertNotContains('Episode Match', MediaServerColumnGroups::shownEpisodeLabels());
    }

    /**
     * `orderFromPrecedence()` projects the mixed `metadata.source_precedence` list onto
     * media servers. Unranked services must be appended, never dropped, or a precedence
     * list saved before a service existed would leave that service unordered.
     */
    public function testPrecedenceProjectionRanksThenAppends(): void
    {
        // A media server type beyond the three follows them in catalog order.
        $others = array_values(array_filter(
            MediaServerService::cases(),
            static fn(MediaServerService $service): bool => !in_array($service->value, ['plex', 'jellyfin', 'emby'], true),
        ));
        self::assertSame(
            [MediaServerService::from('jellyfin'), MediaServerService::from('plex'), MediaServerService::from('emby'), ...$others],
            MediaServerService::orderFromPrecedence(['servarr', 'jellyfin', 'mediainfo', 'plex']),
        );

        // The shipped default names exactly one media server; the rest follow in catalog order.
        self::assertSame(
            [MediaServerService::from('plex'), MediaServerService::from('jellyfin'), MediaServerService::from('emby'), ...$others],
            MediaServerService::orderFromPrecedence(['servarr', 'plex', 'mediainfo']),
        );

        // An empty or entirely non-media-server list still yields every service.
        self::assertSame(MediaServerService::cases(), MediaServerService::orderFromPrecedence([]));
        self::assertSame(MediaServerService::cases(), MediaServerService::orderFromPrecedence(['servarr', 'mediainfo']));
    }

    /** Known grains expose their fields while unknown grains produce no query aliases. */
    public function testKnownAndUnknownGrainsHaveUsableCatalogAnswers(): void
    {
        self::assertNotEmpty(MediaServerColumnGroups::columnsFor('title'));
        self::assertSame('mediaserver_titles', MediaServerColumnGroups::tableFor('title'));
        self::assertSame('', MediaServerColumnGroups::alias(MediaServerService::from('plex'), 'unknown'));
        self::assertSame('', MediaServerColumnGroups::tableFor('unknown'));
        self::assertSame([], MediaServerColumnGroups::columnsFor('unknown'));
        self::assertSame('plex_title', MediaServerColumnGroups::groupKey(MediaServerService::from('plex'), 'title'));
    }
}
