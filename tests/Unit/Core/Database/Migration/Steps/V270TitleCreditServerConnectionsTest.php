<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V270TitleCreditServerConnections;
use App\Core\Database\Schema\SchemaDdlOperations;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * V270 gives each Plex credit of a title one Plex connection holds that connection, and leaves
 * empty a credit of a title two Plex connections hold, a metadata provider's credit, an NFO file's
 * credit, a music tag's performer credit, and a credit of a title no Plex holds. A second run
 * changes nothing.
 */
final class V270TitleCreditServerConnectionsTest extends LibraryMutationDatabaseTest
{
    public function testItNamesThePlexOfEachCreditOnlyWhereOnePlexHoldsTheTitle(): void
    {
        $now = '2026-11-30 00:00:00';
        // A database before v270 has neither the column nor the index of step 272 that names it.
        $this->exec('DROP INDEX idx_media_title_people_server_credit');
        $this->exec('ALTER TABLE media_title_people DROP COLUMN server_connection_id');
        foreach ([1, 2, 3, 4] as $title) {
            $this->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES ({$title}, '/lib/T{$title}', '{$now}', '{$now}')");
        }
        // Title 1 is held by Plex 6 twice, title 2 by Plex 7 and Plex 8, title 3 by Plex 6, and title 4 only by Jellyfin 9.
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES
            (1, 6, 'plex', '11', '{$now}', '{$now}'), (1, 6, 'plex', '12', '{$now}', '{$now}'),
            (2, 7, 'plex', '21', '{$now}', '{$now}'), (2, 8, 'plex', '22', '{$now}', '{$now}'),
            (3, 6, 'plex', '31', '{$now}', '{$now}'), (4, 9, 'jellyfin', '41', '{$now}', '{$now}')");
        $people = [];
        foreach (range(1, 8) as $person) {
            $people[] = "({$person}, 'Person {$person}', '{$now}', '{$now}')";
        }
        $this->exec('INSERT INTO people (id, name, created_at, updated_at) VALUES ' . implode(', ', $people));
        $this->exec("INSERT INTO media_title_people (id, media_title_id, person_id, role_kind, sort_order, created_at, updated_at, provider_connection_id) VALUES
            (1, 1, 1, 'actor', 0, '{$now}', '{$now}', NULL),
            (2, 1, 2, 'director', 0, '{$now}', '{$now}', NULL),
            (3, 2, 3, 'actor', 0, '{$now}', '{$now}', NULL),
            (4, 3, 4, 'actor', 0, '{$now}', '{$now}', 5),
            (5, 3, 5, 'writer', 0, '{$now}', '{$now}', 0),
            (6, 3, 6, 'performer', 0, '{$now}', '{$now}', NULL),
            (7, 3, 7, 'producer', 0, '{$now}', '{$now}', NULL),
            (8, 4, 8, 'actor', 0, '{$now}', '{$now}', NULL)");
        $step = new V270TitleCreditServerConnections();

        self::assertSame([270, true], [$step->targetVersion(), $step->describe() !== '']);
        foreach (['3 title credits name the Plex connection that gave them.', '0 title credits name the Plex connection that gave them.'] as $message) {
            $applied = $step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
            self::assertTrue($applied->isSuccess(), $applied->getMessage());
            self::assertSame($message, $applied->getMessage());
        }

        self::assertSame(
            [
                ['id' => 1, 'server_connection_id' => 6],
                ['id' => 2, 'server_connection_id' => 6],
                ['id' => 3, 'server_connection_id' => null],
                ['id' => 4, 'server_connection_id' => null],
                ['id' => 5, 'server_connection_id' => null],
                ['id' => 6, 'server_connection_id' => null],
                ['id' => 7, 'server_connection_id' => 6],
                ['id' => 8, 'server_connection_id' => null],
            ],
            $this->rows('SELECT id, server_connection_id FROM media_title_people ORDER BY id'),
        );
    }
}
