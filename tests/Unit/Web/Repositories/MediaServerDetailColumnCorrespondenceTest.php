<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\MediaServer\MediaServerService;
use App\Web\Repositories\MediaDetailRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The media-server SELECT column list and the detail array that reads it must agree.
 *
 * `mediaServerTitleSql()` builds an aliased `<service>_<column>` projection from a list of
 * 30 column names; `mediaServerDetailsFromRow()` then reads that row back by the same
 * prefixed names into the `<service>_details` block of the detail payload. The two lists
 * live 50 lines apart in one file and nothing connects them at runtime. Every read is
 * `RowCast::string($row[$prefix. 'x'] ?? null)`, so a column dropped from the projection
 * does not fail, it produces `''` or `null` and the panel shows an empty field.
 *
 * Which is exactly what the mutation report said: `ArrayItemRemoval` on the column list
 * and on the detail array both escaped, as did the whole detail block's shape. A field
 * silently emptying is the least visible failure this panel has. Plex not returning a
 * tagline and the query not asking for one look identical downstream.
 *
 * Both halves are private statics, reached by reflection: the correspondence is the
 * contract, and it is internal to the class by design. Driving it through the public
 * detail query instead would need the whole media-server schema stood up per service to
 * assert something neither the schema nor the query is responsible for.
 */
final class MediaServerDetailColumnCorrespondenceTest extends TestCase
{
    /**
     * Detail keys whose value does not come from a same-named projected column.
     *
     * `service`/`label` are the enum's own; `section_title`/`section_type` rename
     * `library_title`/`library_type`; `added_at`/`updated_at` rename `remote_*`.
     *
     * @var array<string, string>
     */
    private const array RENAMED_OR_SYNTHETIC = [
        'service'       => '',
        'label'         => '',
        'section_title' => 'library_title',
        'section_type'  => 'library_type',
        'added_at'      => 'remote_added_at',
        'updated_at'    => 'remote_updated_at',
    ];

    /** @return array<string, array{MediaServerService}> */
    public static function services(): array
    {
        $cases = [];
        foreach (MediaServerService::cases() as $service) {
            $cases[$service->value] = [$service];
        }

        return $cases;
    }

    /**
     * Every column the detail block reads is a column the projection actually selects.
     *
     * This is the direction that loses data: a read with no matching projected column
     * yields the `?? null` default forever.
     */
    #[DataProvider('services')]
    public function testEveryDetailFieldIsBackedByAProjectedColumn(MediaServerService $service): void
    {
        $selected = $this->projectedColumns($service);
        $prefix = $service->value . '_';

        $missing = [];
        foreach (array_keys($this->detailsFrom($service, [])) as $key) {
            $key = (string) $key;
            $column = self::RENAMED_OR_SYNTHETIC[$key] ?? $key;
            if ($column === '') {
                continue; // supplied by the enum, not by the row
            }

            if (!in_array($prefix . $column, $selected, true)) {
                $missing[] = $key . ' (wants ' . $prefix . $column . ')';
            }
        }

        self::assertSame(
            [],
            $missing,
            "The {$service->value} detail block reads a column the query does not select — "
            . "the field will be empty forever:\n" . implode("\n", $missing),
        );
    }

    /**
     * Every projected column reaches the detail block.
     *
     * The other direction is not a data loss but a silent cost: 29 columns are joined and
     * carried per title row, and one nothing reads is paid for on every detail open.
     */
    #[DataProvider('services')]
    public function testEveryProjectedColumnIsReadByTheDetailBlock(MediaServerService $service): void
    {
        $prefix = $service->value . '_';

        $wanted = [];
        foreach (array_keys($this->detailsFrom($service, [])) as $key) {
            $column = self::RENAMED_OR_SYNTHETIC[(string) $key] ?? (string) $key;
            if ($column !== '') {
                $wanted[] = $prefix . $column;
            }
        }

        $unread = array_values(array_diff($this->projectedColumns($service), $wanted));

        self::assertSame(
            [],
            $unread,
            "The {$service->value} query selects a column no detail field reads:\n"
            . implode("\n", $unread),
        );
    }

    /**
     * Each projected column's value arrives in the detail block under its own key.
     *
     * The correspondence tests above compare *names*; this one drives real values
     * through, so a block that maps two keys to one column. The shape a copy-paste
     * produces, and one the name check cannot see. Fails here.
     */
    #[DataProvider('services')]
    public function testEachColumnsValueArrivesUnderItsOwnKey(MediaServerService $service): void
    {
        $prefix = $service->value . '_';

        $row = [];
        foreach ($this->projectedColumns($service) as $aliased) {
            // Distinct per column, and a string every RowCast::* used here accepts.
            $row[$aliased] = (string) (crc32($aliased) % 97 + 1);
        }

        $details = $this->detailsFrom($service, $row);

        foreach (['guid', 'title', 'studio', 'summary', 'tagline', 'genres', 'labels', 'collections'] as $key) {
            self::assertSame(
                $row[$prefix . $key],
                $details[$key],
                "{$key} did not arrive from {$prefix}{$key}.",
            );
        }

        self::assertSame($row[$prefix . 'library_title'], $details['section_title']);
        self::assertSame((int) $row[$prefix . 'artwork_flags'], $details['artwork_flags']);
        self::assertSame($row[$prefix . 'remote_added_at'], $details['added_at']);
        self::assertSame($row[$prefix . 'remote_updated_at'], $details['updated_at']);
        self::assertSame($service->value, $details['service']);
    }

    /**
     * The `<service>_` aliases the title query projects.
     *
     * @return list<string>
     */
    private function projectedColumns(MediaServerService $service): array
    {
        $method = new ReflectionMethod(MediaDetailRepository::class, 'mediaServerTitleSql');
        $sql = $method->invoke(null, $service, 'mt.id');

        self::assertIsArray($sql);
        self::assertArrayHasKey('select', $sql);
        self::assertIsString($sql['select']);

        $count = preg_match_all(
            '/\bAS\s+(' . preg_quote($service->value, '/') . '_[a-z0-9_]+)/i',
            $sql['select'],
            $matches,
        );

        self::assertGreaterThan(
            20,
            $count,
            'The alias scan found almost nothing — the projection or this pattern is wrong.',
        );

        return array_values(array_unique($matches[1]));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function detailsFrom(MediaServerService $service, array $row): array
    {
        $method = new ReflectionMethod(MediaDetailRepository::class, 'mediaServerDetailsFromRow');
        $details = $method->invoke(null, $row, $service);

        self::assertIsArray($details);

        // Re-key rather than annotate: reflection hands back `mixed`, and the point of
        // the test is that these keys are strings.
        $typed = [];
        foreach ($details as $key => $value) {
            $typed[(string) $key] = $value;
        }

        return $typed;
    }
}
