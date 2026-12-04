<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V289ProviderCastPerConnection;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * V289 makes a title's credit unique on a person in a role once per metadata provider connection,
 * so TheTVDB and TMDB each credit a person both name. Every credit keeps its id and values, the
 * sources that are no provider still share one credit of a person in a role, and a second run
 * changes nothing.
 */
final class V289ProviderCastPerConnectionTest extends LibraryMutationDatabaseTest
{
    private const string NOW = '2026-12-04 00:00:00';

    public function testTwoProvidersEachCreditAPersonAndTheOtherSourcesStillShareOne(): void
    {
        $this->asOfVersion288();
        $this->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES (1, '/lib/T1', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (1, 'Aaron Paul', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_title_people (id, media_title_id, person_id, role_kind, character_name, sort_order, created_at, updated_at, provider_connection_id, server_connection_id) VALUES
            (5, 1, 1, 'actor', 'Jesse', 0, '" . self::NOW . "', '" . self::NOW . "', NULL, 4),
            (9, 1, 1, 'actor', 'Jesse Pinkman', 1, '" . self::NOW . "', '" . self::NOW . "', 10, NULL)");
        self::assertFalse(@$this->db->exec($this->credit(11)), 'Before the step, a second provider credit of the person in the role is refused.');
        $before = $this->rows('SELECT * FROM media_title_people ORDER BY id');
        $step = new V289ProviderCastPerConnection();

        self::assertSame([289, true], [$step->targetVersion(), $step->describe() !== '']);
        $applied = $step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());

        self::assertSame($before, $this->rows('SELECT * FROM media_title_people ORDER BY id'), 'Each credit keeps its id and every value.');
        self::assertSame(
            ['idx_media_title_people_person', 'idx_media_title_people_provider', 'idx_media_title_people_server_credit', 'idx_media_title_people_source_credit'],
            array_column($this->rows("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'media_title_people' ORDER BY name"), 'name'),
            'The unique index over every provider together is gone.',
        );
        $first = $this->db->exec($this->credit(11));
        $second = @$this->db->exec($this->credit(11));
        $nfo = @$this->db->exec($this->credit(0));
        self::assertSame([true, false, false], [$first, $second, $nfo], 'TheTVDB credits the person TMDB credits, once, and an NFO credit of a person Plex credits in the role is refused, as before.');

        $again = $step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
        self::assertTrue($again->isSuccess(), $again->getMessage());
        self::assertSame(3, $this->scalarInt('SELECT COUNT(*) FROM media_title_people'));
    }

    /** The unique index as v272 to v288 had it, over a person in a role from any provider. */
    private function asOfVersion288(): void
    {
        $this->exec('DROP INDEX idx_media_title_people_source_credit');
        $this->exec('CREATE UNIQUE INDEX idx_media_title_people_credit ON media_title_people(media_title_id, person_id, role_kind, (IFNULL(provider_connection_id, 0) > 0))');
    }

    private function credit(int $connectionId): string
    {
        return "INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at, provider_connection_id)
            VALUES (1, 1, 'actor', 0, '" . self::NOW . "', '" . self::NOW . "', {$connectionId})";
    }

    private function scalarInt(string $sql): int
    {
        $value = $this->db->querySingle($sql);

        return is_int($value) ? $value : -1;
    }
}
