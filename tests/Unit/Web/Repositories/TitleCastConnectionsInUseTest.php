<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Web\Repositories\TitleCast;
use App\Web\Repositories\TitleCastMember;
use App\Web\Repositories\TitleCastRepository;
use Tests\Support\ConnectionsInUseFixture;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * A title's cast leaves out the credits of a metadata provider connection that is off, as the rest of
 * Tabularr does, and the credits come back when the connection is turned on again, because they stay
 * stored.
 */
final class TitleCastConnectionsInUseTest extends LibraryMutationDatabaseTest
{
    use ConnectionsInUseFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedConnectionsInUse();
    }

    public function testTheCastLeavesOutCreditsOfAConnectionThatIsOffUntilItIsOn(): void
    {
        self::assertSame([[], 0], $this->cast(1), 'Only the TMDB connection that is off credits Off Actor.');
        self::assertSame([['Actor'], 1], $this->cast(2));

        $this->exec('UPDATE connections SET enabled = 1 WHERE id = 3');

        self::assertSame([['Off Actor'], 1], $this->cast(1));
    }

    /**
     * A Plex credit leaves the cast while the Plex that wrote it is off, and a credit with no server
     * stays. Either outranks the provider's credit of the title, as another source does for every
     * field, so the provider's Actor shows only while neither credits the title.
     */
    public function testTheCastLeavesOutCreditsOfAMediaServerThatIsOffUntilItIsOn(): void
    {
        $now = '2026-11-30 00:00:00';
        $this->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (4, 'Plex Actor', '{$now}', '{$now}'), (5, 'Tag Actor', '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at, server_connection_id)
            VALUES (2, 4, 'actor', 1, '{$now}', '{$now}', 6)");

        self::assertSame([['Actor'], 1], $this->cast(2), 'Plex connection 6 is off, so the provider credit shows.');

        $this->exec('UPDATE connections SET enabled = 1 WHERE id = 6');

        self::assertSame([['Plex Actor'], 1], $this->cast(2), 'Plex outranks the provider.');

        $this->exec("UPDATE connections SET deleted_at = '{$now}' WHERE id = 6");

        self::assertSame([['Actor'], 1], $this->cast(2), 'A deleted connection is not in use either.');

        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at, server_connection_id)
            VALUES (2, 5, 'actor', 2, '{$now}', '{$now}', NULL)");

        self::assertSame([['Tag Actor'], 1], $this->cast(2), 'A credit that names no server, from an NFO file or a tag, outranks the provider too.');
    }

    /**
     * A cast member's photo comes from a provider connection in use, although one that is off credits
     * the person with a newer photo, and from the one that is off only when no connection in use has one.
     * The photos come from the person's credits of another title, because a title shows the cast of one
     * provider, and the photo is the person's wherever a provider credits them.
     */
    public function testAPhotoComesFromAProviderConnectionInUse(): void
    {
        $now = '2026-11-30 00:00:00';
        $this->exec("INSERT INTO connections (id, config_key, name, type, enabled) VALUES (8, 'tvdb-8', 'TheTVDB', 'thetvdb', 1)");
        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at, provider_connection_id, provider_photo_path)
            VALUES (1, 1, 'writer', 0, '{$now}', '2026-11-01 00:00:00', 8, '/older.jpg'), (1, 1, 'writer', 1, '{$now}', '2026-11-29 00:00:00', 3, '/newer.jpg')");
        $this->exec("UPDATE media_title_people SET provider_connection_id = 5 WHERE media_title_id = 2 AND person_id = 2");
        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at, provider_connection_id)
            VALUES (2, 1, 'actor', 1, '{$now}', '{$now}', 5)");

        self::assertSame('thetvdb', $this->photoProvider(2, 'Off Actor'));

        $this->exec('UPDATE connections SET enabled = 0 WHERE id = 8');

        self::assertSame('themoviedb', $this->photoProvider(2, 'Off Actor'), 'No connection in use has a photo, so the one that is off names what Tabularr holds.');
    }

    private function photoProvider(int $titleId, string $name): string
    {
        $cast = (new TitleCastRepository($this->main, $this->factory, $this->logger))->fetchCast($titleId, 10);
        self::assertTrue($cast->isSuccess(), $cast->getMessage());
        $value = $cast->getValue();
        self::assertInstanceOf(TitleCast::class, $value);
        foreach ($value->members as $member) {
            if ($member->name === $name) {
                return $member->photoProvider;
            }
        }
        self::fail($name . ' is not in the cast.');
    }

    /** @return array{0: list<string>, 1: int} The names, and the count the tab shows. */
    private function cast(int $titleId): array
    {
        $cast = (new TitleCastRepository($this->main, $this->factory, $this->logger))->fetchCast($titleId, 10);
        self::assertTrue($cast->isSuccess(), $cast->getMessage());
        $value = $cast->getValue();
        self::assertInstanceOf(TitleCast::class, $value);

        return [array_map(static fn(TitleCastMember $member): string => $member->name, $value->members), $value->total];
    }
}
