<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Identity;

use App\Core\Utils\Cast;
use App\Library\Identity\PeopleRepository;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use Tests\Support\MediaServerSatelliteDatabase;

/** Verifies MusicBrainz identity resolution against SQLite. */
final class PeopleIdentityProbeTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
    }

    public function testDifferentMusicBrainzIdsKeepCaseVariantArtistsSeparate(): void
    {
        $people = $this->people();
        $first = $people->findOrCreateByMusicBrainzIdOrName('NIGHTMARE', '11111111-1111-1111-1111-111111111111', '2026-10-06 12:00:00');
        $second = $people->findOrCreateByMusicBrainzIdOrName('Nightmare', '22222222-2222-2222-2222-222222222222', '2026-10-06 12:00:00');

        self::assertNotSame($first, $second);
    }

    public function testDifferentMusicBrainzIdsKeepSameSpellingArtistsSeparate(): void
    {
        $people = $this->people();
        $first = $people->findOrCreateByMusicBrainzIdOrName('Nightmare', '11111111-1111-1111-1111-111111111111', '2026-10-06 12:00:00');
        $second = $people->findOrCreateByMusicBrainzIdOrName('Nightmare', '22222222-2222-2222-2222-222222222222', '2026-10-06 12:00:00');

        self::assertGreaterThan(0, $first);
        self::assertGreaterThan(0, $second);
        self::assertNotSame($first, $second);
        self::assertSame('11111111-1111-1111-1111-111111111111', $this->scalar('SELECT musicbrainz_artist_id FROM people WHERE id = ' . $first));
        self::assertSame('22222222-2222-2222-2222-222222222222', $this->scalar('SELECT musicbrainz_artist_id FROM people WHERE id = ' . $second));
        self::assertSame($first, $people->findOrCreateByMusicBrainzIdOrName('Renamed Artist', '11111111-1111-1111-1111-111111111111', '2026-10-06 13:00:00'));
        self::assertSame($second, $people->findOrCreateByMusicBrainzIdOrName('Renamed Artist', '22222222-2222-2222-2222-222222222222', '2026-10-06 13:00:00'));
        self::assertSame(2, $this->rowCount('SELECT COUNT(*) FROM people'));
    }

    public function testAnUnclaimedCaseVariantIsAdoptedDespiteAClaimedExactSpelling(): void
    {
        $this->db()->exec("INSERT INTO people (id, name, musicbrainz_artist_id, created_at, updated_at) VALUES
            (1, 'Nightmare', 'mb-first', '2026-10-06 12:00:00', '2026-10-06 12:00:00'),
            (2, 'NIGHTMARE', NULL, '2026-10-06 12:00:00', '2026-10-06 12:00:00')");

        self::assertSame(2, $this->people()->findOrCreateByMusicBrainzIdOrName('Nightmare', 'mb-second', '2026-10-06 13:00:00'));
        self::assertSame('mb-first', $this->scalar('SELECT musicbrainz_artist_id FROM people WHERE id = 1'));
        self::assertSame('2026-10-06 12:00:00', $this->scalar('SELECT updated_at FROM people WHERE id = 1'));
        self::assertSame('mb-second', $this->scalar('SELECT musicbrainz_artist_id FROM people WHERE id = 2'));
        self::assertSame('2026-10-06 13:00:00', $this->scalar('SELECT updated_at FROM people WHERE id = 2'));
        self::assertSame(2, $this->rowCount('SELECT COUNT(*) FROM people'));
    }

    public function testTheMusicBrainzNameLookupSeeksTheCaseInsensitiveIndex(): void
    {
        $sql = (new ReflectionClassConstant(PeopleRepository::class, 'MBIDLESS_NAME_LOOKUP_SQL'))->getValue();
        self::assertIsString($sql);

        $plan = [];
        $result = $this->db()->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $plan[] = Cast::toString($row['detail'] ?? '');
        }
        $result->finalize();

        self::assertContains('SEARCH people USING INDEX idx_people_name_nocase (name=?)', $plan, implode(' | ', $plan));
    }
}
