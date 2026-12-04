<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V272ProviderCastBesideServerCast;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * V272 rebuilds the title credits so a person in a role is unique once from the sources that are no
 * metadata provider and once from a provider. Every credit keeps its id and its values, the table's
 * indexes are built again, a credit whose title is gone is left behind, and a second run changes
 * nothing.
 */
final class V272ProviderCastBesideServerCastTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-12-01 00:00:00';

    public function testItKeepsEveryCreditAndLetsAProviderCreditAPersonPlexCreditsToo(): void
    {
        $this->asOfVersion271();
        $this->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/T1', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (1, 'Brad Pitt', '" . self::NOW . "', '" . self::NOW . "'), (2, 'Edward Norton', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_title_people (id, media_title_id, person_id, role_kind, character_name, sort_order, created_at, updated_at, credit_detail, provider_connection_id, provider_person_id, provider_photo_path, server_connection_id) VALUES
            (5, 1, 1, 'actor', 'Tyler', 0, '" . self::NOW . "', '" . self::NOW . "', NULL, NULL, NULL, NULL, 4),
            (9, 1, 2, 'director', NULL, 0, '" . self::NOW . "', '" . self::NOW . "', 'Second Unit', 10, '819', '/norton.jpg', NULL)");
        $this->exec('PRAGMA foreign_keys = OFF');
        $this->exec("INSERT INTO media_title_people (id, media_title_id, person_id, role_kind, sort_order, created_at, updated_at) VALUES (12, 99, 1, 'actor', 0, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec('PRAGMA foreign_keys = ON');
        $before = $this->rows('SELECT * FROM media_title_people WHERE id IN (5, 9) ORDER BY id');
        $step = new V272ProviderCastBesideServerCast();

        self::assertSame([272, true], [$step->targetVersion(), $step->describe() !== '']);
        $applied = $step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertSame('2 title credits copied, each unique per kind of source; 1 whose title or person no longer exists were left behind.', $applied->getMessage());

        self::assertSame($before, $this->rows('SELECT * FROM media_title_people ORDER BY id'), 'Each credit keeps its id and every value.');
        self::assertSame(
            ['idx_media_title_people_credit', 'idx_media_title_people_person', 'idx_media_title_people_provider', 'idx_media_title_people_server_credit'],
            array_column($this->rows("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'media_title_people' ORDER BY name"), 'name'),
            'The old unique constraint is gone, and every index is built again.',
        );

        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at, provider_connection_id) VALUES (1, 1, 'actor', 0, '" . self::NOW . "', '" . self::NOW . "', 10)");
        self::assertSame(13, $this->scalarInt('SELECT MAX(id) FROM media_title_people'), "TMDB credits Brad Pitt beside Plex, and the ids go on after the last one the table ever gave.");
        self::assertFalse(@$this->db->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at, provider_connection_id) VALUES (1, 1, 'actor', 0, '" . self::NOW . "', '" . self::NOW . "', 11)"), 'A second provider credit of the person in the role is refused.');
        self::assertFalse(@$this->db->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at, provider_connection_id) VALUES (1, 1, 'actor', 0, '" . self::NOW . "', '" . self::NOW . "', 0)"), 'An NFO credit of a person Plex credits in the role is refused, as before.');

        $again = $step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
        self::assertSame([true, 'Title credits are already unique per kind of source.'], [$again->isSuccess(), $again->getMessage()]);
        self::assertSame(3, $this->scalarInt('SELECT COUNT(*) FROM media_title_people'));
    }

    /** The table as v271 had it, with its unique constraint over a person in a role. */
    private function asOfVersion271(): void
    {
        $this->exec('DROP TABLE media_title_people');
        $this->exec("CREATE TABLE media_title_people (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                media_title_id INTEGER NOT NULL,
                person_id INTEGER NOT NULL,
                role_kind TEXT NOT NULL,
                character_name TEXT,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL, updated_at TEXT NOT NULL, credit_detail TEXT, provider_connection_id INTEGER, provider_person_id TEXT, provider_photo_path TEXT, server_connection_id INTEGER,
                FOREIGN KEY(media_title_id) REFERENCES media_titles(id),
                FOREIGN KEY(person_id) REFERENCES people(id),
                UNIQUE(media_title_id, person_id, role_kind)
            )");
        $this->exec('CREATE INDEX idx_media_title_people_person ON media_title_people(person_id)');
        $this->exec('CREATE INDEX idx_media_title_people_provider ON media_title_people(provider_connection_id, updated_at) WHERE provider_connection_id IS NOT NULL');
    }

    private function scalarInt(string $sql): int
    {
        $value = $this->db->querySingle($sql);

        return is_int($value) ? $value : -1;
    }
}
