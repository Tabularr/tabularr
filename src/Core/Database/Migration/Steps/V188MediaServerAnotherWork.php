<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v187 to v188: a media server title row records whether the item matched another work.
 *
 * Every row starts at 0. The next merge of a title judges its rows, and the next read of an
 * item judges that item, see `MediaServerAnotherWork`.
 */
final class V188MediaServerAnotherWork implements MigrationStep
{
    public function targetVersion(): int
    {
        return 188;
    }

    public function describe(): string
    {
        return 'Recording which media server items matched another work';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('mediaserver_titles', 'matched_another_work', CurrentSchema::MEDIASERVER_MATCHED_ANOTHER_WORK);

        return Result::success('Media server items can record another work.', LogLevel::Debug);
    }
}
