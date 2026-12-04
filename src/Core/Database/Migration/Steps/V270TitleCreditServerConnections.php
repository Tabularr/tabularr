<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v269 to v270: gives each title credit the media server connection whose sync wrote it, in
 * `media_title_people.server_connection_id`, so a credit of a Plex that is turned off is left out
 * as the rest of that Plex's values are.
 *
 * Plex is the only media server that writes a title's cast, and its credits are the actor,
 * director, writer, and producer credits that no metadata provider connection wrote. A metadata
 * provider's credit names its connection, an NFO file's names connection 0, and a music tag's is a
 * performer credit. So each Plex credit of a title that one Plex connection holds gets that
 * connection. A title that two Plex connections hold keeps an empty column, because nothing kept
 * says which of them wrote its credits, and its credits count as before until the next sync of a
 * Plex names its own. A credit of a title held only by a Plex connection that is off or deleted is
 * left out from this step on, and comes back when that connection is turned on again. No credit is
 * deleted.
 */
final class V270TitleCreditServerConnections implements MigrationStep
{
    public function targetVersion(): int
    {
        return 270;
    }

    public function describe(): string
    {
        return 'Recording which Plex connection gave each title its cast';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $ddl->addColumnIfMissing('media_title_people', 'server_connection_id', CurrentSchema::TITLE_CREDIT_SERVER_CONNECTION);
        $failures = $ddl->takeFailures();
        if ($failures !== []) {
            return Result::databaseFailure('Could not add the server connection column to the title credits: ' . implode(' ', $failures))->withCategory($category);
        }
        // One statement, so the fill is whole or absent. A second run finds no empty credit of a
        // title one Plex holds that it did not fill already, and writes nothing.
        $filled = $db->exec(
            "UPDATE media_title_people SET server_connection_id = held.connection_id
               FROM (SELECT media_title_id, MIN(connection_id) AS connection_id
                       FROM mediaserver_titles WHERE service = 'plex'
                      GROUP BY media_title_id HAVING COUNT(DISTINCT connection_id) = 1) held
              WHERE media_title_people.media_title_id = held.media_title_id
                AND media_title_people.server_connection_id IS NULL
                AND media_title_people.provider_connection_id IS NULL
                AND media_title_people.role_kind IN ('actor', 'director', 'writer', 'producer')",
        );
        if ($filled === false) {
            return Result::databaseFailure('Could not record the Plex connection of the title credits: ' . $db->lastErrorMsg())->withCategory($category);
        }

        return Result::success(sprintf('%d title credits name the Plex connection that gave them.', $db->changes()), LogLevel::Debug)->withCategory($category);
    }
}
