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
 * v205 to v206: a metadata provider row keeps its plot, tagline, and episode crew, the language and
 * country it was asked in, and whether the connection's own key answered.
 *
 * The columns arrive empty. A row with no asked language reads as asked in another one, so the next
 * daily refresh fetches it again and fills them. It changes no stored value and no fetch time.
 */
final class V206MetadataProviderPlots implements MigrationStep
{
    public function targetVersion(): int
    {
        return 206;
    }

    public function describe(): string
    {
        return 'Keeping the plots and episode crew a metadata provider answers, and what it was asked with';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (CurrentSchema::METADATA_PROVIDER_PLOT_COLUMNS as $table => $columns) {
            foreach ($columns as $column => $definition) {
                $ddl->addColumnIfMissing($table, $column, $definition);
            }
        }

        return Result::success('Metadata provider plot columns ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
