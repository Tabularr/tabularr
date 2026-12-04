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
 * v168 to v169: deletes the stored rows of Rows Per Page and the Rendering Diagnostics
 * settings.
 *
 * The media table draws its rows on a canvas and pages in a fixed block, so nothing reads
 * these keys. See docs/VIRTUAL_SCROLL.md "Blocks".
 */
final class V169RetiredMediaTableSettings implements MigrationStep
{
    /** The retired keys, frozen as literals because nothing else spells them any more. */
    public const array SETTING_KEYS = [
        'ui.default_rows_per_page',
        'ui.table_cell_wrapper',
        'ui.table_ellipsis_tooltips',
        'ui.table_sticky_header',
        'ui.table_row_hover_highlight',
        'ui.table_transitions',
        'ui.table_virtual_page_span',
    ];

    public function targetVersion(): int
    {
        return 169;
    }

    public function describe(): string
    {
        return 'Deleting the stored rows of the retired Media Table rendering settings';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->columnExists('app_settings', 'setting_key')) {
            return Result::success('app_settings absent.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $placeholders = [];
        foreach (array_keys(self::SETTING_KEYS) as $index) {
            $placeholders[] = ':key_' . $index;
        }
        /* sql-identifier: a run of named placeholders, one per bound setting key */
        $stmt = $db->prepare('DELETE FROM app_settings WHERE setting_key IN (' . implode(', ', $placeholders) . ')');
        if ($stmt === false) {
            return Result::databaseFailure('Could not prepare the delete of the retired Media Table settings: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }
        foreach (self::SETTING_KEYS as $index => $key) {
            $stmt->bindValue(':key_' . $index, $key, SQLITE3_TEXT);
        }
        if ($stmt->execute() === false) {
            $error = $db->lastErrorMsg();
            $stmt->close();
            return Result::databaseFailure('Could not delete the retired Media Table settings: ' . $error)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $stmt->close();

        return Result::success('Retired Media Table settings deleted.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
