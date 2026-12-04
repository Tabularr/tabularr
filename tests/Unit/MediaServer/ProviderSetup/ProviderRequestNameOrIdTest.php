<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\ProviderSetup;

use App\Core\Database\Schema\RuntimeSchema;
use App\MediaServer\ProviderSetup\ProviderRequest;
use App\MediaServer\ProviderSetup\ProviderRequestLog;
use App\MediaServer\ProviderSetup\ProviderRequestOutcome;
use App\MediaServer\ProviderSetup\ProviderRequestRow;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The Name or ID column of Recent Requests shows the name Plex asked for, and where Plex gave no
 * name, the ID it asked by, so a person sees what Tabularr could not find even when the item is
 * not in Tabularr.
 */
final class ProviderRequestNameOrIdTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        foreach ([...RuntimeSchema::plexProviderRequestStatements(), ...RuntimeSchema::plexProviderCallerStatements()] as $sql) {
            self::assertTrue($this->db->exec($sql));
        }
    }

    public function testTheListShowsTheNamePlexGaveOrElseTheIdItAskedBy(): void
    {
        $this->keep(static function (ProviderRequest $request): void {
            $request->kind = ProviderRequest::KIND_MATCH_SHOW;
            $request->named('Firefly');
            $request->askedBy('tvdb://78874');
        });
        $this->keep(static function (ProviderRequest $request): void {
            $request->kind = ProviderRequest::KIND_ITEM;
            $request->askedBy('episode-4242-2-5');
        });
        $this->keep(static function (ProviderRequest $request): void {
            $request->kind = ProviderRequest::KIND_MATCH_MOVIE;
            $request->askedBy("plex://movie/5d77\x07ab");
        });
        $this->keep(static function (ProviderRequest $request): void {
            $request->kind = ProviderRequest::KIND_PROVIDER;
        });

        $rows = $this->log()->page('', null, 1, 10)->getValue()['rows'];

        self::assertSame(
            ['', 'plex://movie/5d77 ab', 'Show 4242, Season 2, Episode 5', 'Firefly'],
            array_map(static fn(ProviderRequestRow $row): string => $row->nameOrId(), $rows),
        );
    }

    public function testAnItemIdReadsAsTheKindOfItemAndItsNumbers(): void
    {
        $row = static fn(?string $id): string => (new ProviderRequestRow(0, 'Attic', ProviderRequest::KIND_ITEM, null, null, null, null, ProviderRequestOutcome::NotFound, 0, askedId: $id))->nameOrId();

        self::assertSame(
            ['Movie 12', 'Show 12', 'Show 12, Season 3', 'Show 12, Season 3, Episode 4', 'show-not-a-key', ''],
            [$row('movie-12'), $row('show-12'), $row('season-12-3'), $row('episode-12-3-4'), $row('show-not-a-key'), $row(null)],
        );
    }

    private function log(): ProviderRequestLog
    {
        return new ProviderRequestLog($this->main, $this->factory, $this->logger, fn(): int => 1_800_000_000);
    }

    /** @param callable(ProviderRequest): void $fill */
    private function keep(callable $fill): void
    {
        $request = new ProviderRequest('attic', 'Attic');
        $fill($request);
        self::assertTrue($this->log()->record($request)->isSuccess());
    }
}
