<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v90 -> v91: deletes the done-keys of the retired one-time identity repairs and music
 * catch-up passes. Every install at the floor had completed them, so nothing reads the rows.
 */
final class V91RetiredRepairMarkers implements MigrationStep
{
    /** @var list<string> */
    public const array KEYS = [
        'repair.collapsed_loose_titles_v1',
        'repair.companion_minted_entries_v1',
        'repair.episode_item_backfill_v1',
        'repair.music_item_identity_backfill_v1',
        'repair.music_tag_identity_refiner_v1',
        'repair.pathless_titles_v1',
        'repair.people_credit_router_v1',
    ];

    public function targetVersion(): int
    {
        return 91;
    }

    public function describe(): string
    {
        return 'Deleting the done-keys of the retired identity repairs';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $placeholders = [];
        foreach (array_keys(self::KEYS) as $i) {
            $placeholders[] = ':k' . $i;
        }
        $stmt = $db->prepare('DELETE FROM app_settings WHERE setting_key IN (' . implode(', ', $placeholders) . ')');
        if ($stmt === false) {
            return Result::databaseFailure('Could not prepare the repair marker delete: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }
        foreach (self::KEYS as $i => $key) {
            $stmt->bindValue(':k' . $i, $key, SQLITE3_TEXT);
        }
        if ($stmt->execute() === false) {
            return Result::databaseFailure('Could not delete the repair markers: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->close();

        return Result::success('Retired repair markers deleted.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
