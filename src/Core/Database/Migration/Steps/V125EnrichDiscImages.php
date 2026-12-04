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
use App\Core\Utils\RowCast;

/**
 * v124 to v125: a stored enrichment only-list that holds the previous default names disc images too.
 *
 * The default became `@audio, @video, @disc`, so a disc image a media manager or media server
 * reports gets their data. A stored value of `@audio` and `@video` alone, in any order and
 * spacing, is that previous default, and any other value is the user's own and stays.
 *
 * Where disc images become enriched and the library holds one, the Jellyfin and Emby libraries
 * other than music lose their incremental baseline. Their next walk then reads every item. An
 * incremental walk returns only items the server saved since its watermark, and a disc image
 * indexed before this version maps to an item saved long before, so it would stay undecorated.
 * Music libraries keep theirs, because a disc image is never a track and their full walk is the
 * longest one.
 */
final class V125EnrichDiscImages implements MigrationStep
{
    private const string CATEGORY = self::class;

    public const string SETTING_KEY = 'library.enrich.only_extensions';

    public const string ENRICHED_GROUPS = '@audio, @video, @disc';

    /** The previous default's tokens, sorted, as `ExtensionListParser` splits them. */
    private const array PREVIOUS_TOKENS = ['@audio', '@video'];

    public function targetVersion(): int
    {
        return 125;
    }

    public function describe(): string
    {
        return 'Enriching disc images where the stored enrichment list is the previous default';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->columnExists('app_settings', 'setting_value')) {
            return Result::success('app_settings absent.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $rewritten = $this->rewritePreviousDefault($db, $ddl->columnExists('app_settings', 'deleted_at'));
        if ($rewritten->isFailure()) {
            $db->exec('ROLLBACK');
            return $rewritten;
        }
        if ($rewritten->getValue() === true && $ddl->columnExists('mediaserver_libraries', 'remote_saved_watermark') && $ddl->columnExists('media_files', 'file_extension')) {
            $restarted = $this->restartMediaServerWalks($db);
            if ($restarted->isFailure()) {
                $db->exec('ROLLBACK');
                return $restarted;
            }
        }

        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');
            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Stored enrichment list checked for the previous default.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /** Whether a stored value is the previous default, split as the extension list parser splits it. */
    public static function isPreviousDefault(string $value): bool
    {
        $tokens = preg_split('/[\s,;]+/', strtolower(trim($value)), -1, PREG_SPLIT_NO_EMPTY);
        if ($tokens === false) {
            return false;
        }
        $tokens = array_values(array_unique($tokens));
        sort($tokens);

        return $tokens === self::PREVIOUS_TOKENS;
    }

    /**
     * Rewrites the previous default and answers whether disc images are now enriched, which is
     * when it rewrote a value or no value is stored and the registry default applies.
     *
     * @return Result<bool>
     */
    private function rewritePreviousDefault(SqliteConnection $db, bool $softDeletes): Result
    {
        $select = $db->prepare('SELECT id, setting_value' . ($softDeletes ? ', deleted_at' : '') . ' FROM app_settings WHERE setting_key = :key');
        if ($select === false) {
            return Result::databaseFailure('Could not prepare the read of ' . self::SETTING_KEY . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $select->bindValue(':key', self::SETTING_KEY, SQLITE3_TEXT);
        $rows = $select->execute();
        if ($rows === false) {
            $select->close();
            return Result::databaseFailure('Could not read ' . self::SETTING_KEY . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        $fetched = $rows->fetchAll(SQLITE3_ASSOC);
        $rows->finalize();
        $select->close();

        $ids = [];
        $liveValues = 0;
        $liveRewrites = 0;
        foreach ($fetched === false ? [] : $fetched as $row) {
            if (!is_array($row)) {
                continue;
            }
            $isLive = ($row['deleted_at'] ?? null) === null;
            $liveValues += $isLive ? 1 : 0;
            if (self::isPreviousDefault(RowCast::string($row['setting_value'] ?? null))) {
                $ids[] = RowCast::int($row['id'] ?? null);
                $liveRewrites += $isLive ? 1 : 0;
            }
        }
        $discImagesEnriched = $liveValues === 0 || $liveRewrites > 0;

        if ($ids === []) {
            return Result::successWithBool($discImagesEnriched, 'No stored enrichment list holds the previous default.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        $update = $db->prepare('UPDATE app_settings SET setting_value = :value WHERE id = :id');
        if ($update === false) {
            return Result::databaseFailure('Could not prepare the rewrite of ' . self::SETTING_KEY . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }
        foreach ($ids as $id) {
            $update->reset();
            $update->bindValue(':value', self::ENRICHED_GROUPS, SQLITE3_TEXT);
            $update->bindValue(':id', $id, SQLITE3_INTEGER);
            if ($update->execute() === false) {
                $update->close();
                return Result::databaseFailure('Could not rewrite ' . self::SETTING_KEY . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }
        $update->close();

        return Result::successWithBool($discImagesEnriched, 'Stored enrichment list rewritten.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }

    /**
     * Clears the incremental baseline of every Jellyfin and Emby library other than music, when
     * the library holds a live disc image, so the next walk of each reads every item.
     *
     * @return Result<null>
     */
    private function restartMediaServerWalks(SqliteConnection $db): Result
    {
        $cleared = $db->exec(
            "UPDATE mediaserver_libraries
                SET remote_saved_watermark = NULL, walked_entry_total = NULL
              WHERE service IN ('jellyfin', 'emby')
                AND coalesce(library_type, '') <> 'music'
                AND remote_saved_watermark IS NOT NULL
                AND EXISTS (SELECT 1 FROM media_files
                             WHERE deleted_at IS NULL AND lower(file_extension) IN ('img', 'iso'))",
        );
        if ($cleared === false) {
            return Result::databaseFailure('Could not restart the media server walks: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('Media server libraries walked in full next: ' . $db->changes() . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
