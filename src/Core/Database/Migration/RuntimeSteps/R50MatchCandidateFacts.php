<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Keeps the provider's side of each match candidate's signals, so Metadata Matches can show why a
 * candidate scored as it did. A candidate stored before holds `{}` until its title is searched
 * again, and a runtime.db with no candidate table is left to the schema sweep.
 */
final class R50MatchCandidateFacts implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 50;
    }

    public function describe(): string
    {
        return 'Keeping what each match candidate was scored on';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ((int) $main->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE type = 'table' AND name = 'metadataprovider_match_candidates'") === 0) {
            return Result::success('No match candidate table to extend.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if (!$ddl->addColumnIfMissing($main, 'metadataprovider_match_candidates', 'facts_json', "TEXT NOT NULL DEFAULT '{}'")) {
            return Result::databaseFailure('Could not add runtime.metadataprovider_match_candidates.facts_json: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Match candidates keep what they were scored on.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
