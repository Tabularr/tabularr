<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Core\Utils\Cast;
use App\MediaServer\Support\MediaServerColumnGroups;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Presets\AdditionalFiles;
use App\MetadataProvider\Support\MetadataProviderColumnGroups;
use App\Web\Http\Request;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FilterMembership;
use App\Web\Query\FlatSortPlanBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Pins the source grain and empty key contract for every catalog sort. */
final class FlatSortPlanBuilderTest extends TestCase
{
    /** @param array{string, bool, bool}|null $expected */
    #[DataProvider('sortProvider')]
    public function testCatalogSortContract(string $sort, string $direction, ?array $expected): void
    {
        $plan = FlatSortPlanBuilder::buildFlatSortPlan(self::state($sort, $direction));
        self::assertSame($expected, $plan === null ? null : [$plan->grain, $plan->emptyLast, $plan->materialize]);
    }

    /** @return iterable<string, array{string, string, array{string, bool, bool}|null}> */
    public static function sortProvider(): iterable
    {
        $seen = [];
        foreach (MediaColumnReferenceCatalog::columns() as $meta) {
            $sort = Cast::toString($meta['sort_key'] ?? '');
            if ($sort === '' || isset($seen[$sort])) {
                continue;
            }
            $seen[$sort] = true;
            $group = Cast::toString($meta['group'] ?? '');
            $type = Cast::toString(((array) ($meta['display'] ?? []))['type'] ?? 'text');
            $expected = self::contract($sort, $group, $type);
            foreach (['asc', 'desc'] as $direction) {
                yield $sort . ' ' . $direction => [$sort, $direction, $expected];
            }
        }
        yield 'unknown' => ['not_a_column', 'asc', null];
        yield 'empty' => ['', 'desc', null];
    }

    /**
     * The grain a sort pages by, whether its empty values come last in both directions, and
     * whether its keys are written to a table first, or null for a sort no source plan serves.
     *
     * @return array{string, bool, bool}|null
     */
    public static function contract(string $sort, string $group, string $type): ?array
    {
        $grain = match ($group) {
            'title', 'mediamanager_title', 'plex_title', 'jellyfin_title', 'emby_title', 'nfo_title', 'calc_title' => 'title',
            'volume', 'mediamanager_volume', 'plex_volume', 'jellyfin_volume', 'emby_volume', 'nfo_volume', 'calc_volume' => 'volume',
            'entry', 'mediamanager_entry', 'plex_entry', 'jellyfin_entry', 'emby_entry', 'nfo_entry' => 'entry',
            'calc_entry' => 'item',
            'general', 'music', 'release', 'mediamanager_file' => 'file',
            default => self::mediaServerGrain($group),
        };
        if ($grain === null || in_array($sort, ['duration', 'calc_title.file_size_deviation_pct', 'calc_volume.file_size_deviation_pct'], true)) {
            return null;
        }
        return [$grain, $sort !== 'title', $grain !== 'file'];
    }

    /** Whether a column of the display type `$type` sorts as a number. */
    public static function sortsAsNumber(string $type): bool
    {
        return in_array($type, [
            'bytes', 'seconds', 'fps', 'unix_timestamp', 'ratio', 'bitrate', 'decimal',
            'boolean', 'integer', 'volume_plus_entry',
        ], true);
    }

    /**
     * The grain of a media server or metadata provider group the match above does not name,
     * which is how a type beyond Plex, Jellyfin and Emby sorts. A file grain sorts in the
     * ordinary plan, as theirs does.
     */
    private static function mediaServerGrain(string $group): ?string
    {
        $grain = MediaServerColumnGroups::parse($group)['grain'] ?? MetadataProviderColumnGroups::parse($group)['grain'] ?? null;

        return match ($grain) {
            'title', 'volume', 'entry' => $grain,
            // A provider's Details group reads the title's row.
            'details' => 'title',
            'match' => 'entry',
            default => null,
        };
    }

    /** Scoped or unbounded requests use the ordinary query plan. */
    #[DataProvider('ineligibleProvider')]
    public function testIneligibleRequests(string $property, mixed $value): void
    {
        $state = self::state('title', 'asc');
        $state->$property = $value;
        self::assertNull(FlatSortPlanBuilder::buildFlatSortPlan($state));
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function ineligibleProvider(): iterable
    {
        yield 'folder' => ['view', 'folder'];
        yield 'unbounded' => ['perPage', null];
        yield 'search' => ['q', 'movie'];
        yield 'path' => ['path', '/Movies'];
        yield 'type' => ['type', 'movie'];
        yield 'library' => ['activeLibraryIds', [1]];
        yield 'work folder' => ['workFolderId', 1];
        yield 'job' => ['taskResultJobId', 1];
        yield 'filter' => ['filterRules', [['source' => 'title', 'field' => 'title', 'operator' => 'eq', 'values' => ['Movie']]]];
        yield 'materialized filter' => ['materializedFilterSets', ['filter' => 'mb_filter']];
        yield 'additional files membership' => ['filterMembership', new FilterMembership(AdditionalFiles::WholeTitle, 'tbr_additional_files_groups')];
        yield 'title extent' => ['titleExtentPath', '/Shows/Show'];
        foreach (['created_at', 'filename', 'size', 'duration', 'file.file_path', 'file.file_extension', 'file.created_at', 'file.file_mtime'] as $sort) {
            yield $sort => ['sort', $sort];
        }
    }

    /** Builds a bounded flat request without modifying request globals. */
    public static function state(string $sort, string $direction): MediaQueryState
    {
        $state = MediaQueryState::fromRequest(new Request('GET', '/', ['sort' => $sort, 'dir' => $direction, 'view' => 'flat', 'per_page' => '2']));
        $state->sort = $sort;
        return $state;
    }
}
