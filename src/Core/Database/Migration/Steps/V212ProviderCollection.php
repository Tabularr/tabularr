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
 * v211 to v212: a metadata provider row keeps the collection TMDB puts a movie in.
 *
 * The column arrives empty. A TMDB movie row asked since v206 forgets its asked language, so the next
 * daily refresh fetches it again, as it does every row from before v206. It deletes nothing.
 */
final class V212ProviderCollection implements MigrationStep
{
    public function targetVersion(): int
    {
        return 212;
    }

    public function describe(): string
    {
        return 'Keeping the collection TMDB puts a movie in';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('metadataprovider_titles', 'collection', CurrentSchema::METADATA_PROVIDER_COLLECTION);
        $due = $db->exec(
            "UPDATE metadataprovider_titles SET asked_language = NULL
              WHERE service = 'themoviedb' AND asked_language IS NOT NULL AND collection IS NULL
                AND media_title_id IN (SELECT id FROM media_titles WHERE kind = 'movie')",
        );
        if ($due === false) {
            return Result::databaseFailure('Could not make the TMDB movies due a fetch: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Provider collection added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
