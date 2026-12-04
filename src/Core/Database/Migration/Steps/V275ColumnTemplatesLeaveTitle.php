<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * v274 to v275: a column preset saved from a column template and never changed leaves out the Title
 * column, as the templates now do.
 *
 * Every column template pins the Filename column, which already names the title, so the Title
 * column beside it only repeated the name. Metadata Compare and Tabularr Metadata Provider keep it,
 * because they set Tabularr's title beside the other sources' titles or show what Tabularr sends,
 * so they have no entry here. A template becomes an ordinary column preset when a new install saves
 * it or a person adds it from Templates, so this step rewrites a column preset only when it has a
 * template's name and its columns are the ones an install saved from a version of that template,
 * because any other preset is one a person made or changed, and a person's preset is theirs. The
 * columns are compared with their formats left out, because earlier updates rewrote the format of
 * a saved column, such as `duration` to `auto`, while a person who changes a column's width, label,
 * or place changes what is compared.
 */
final class V275ColumnTemplatesLeaveTitle implements MigrationStep
{
    /** The key of the Title column. */
    public const string TITLE_KEY = 'title.title';

    /**
     * The SHA-256 of {@see canonical()} of every column list an install could hold from a template that
     * showed the Title column, by the template's name. A template is listed under each name it shipped
     * with, and with every version it shipped in, each without the columns whose keys this version no
     * longer knows, because an earlier update dropped those from a saved preset.
     *
     * @var array<string, list<string>>
     */
    public const array SHIPPED_FORMS = [
        'Audio Review' => [
            'e05cf03cdddd3896e1ae94659e0a408d6232b6cedac97ca1b37abffe567b0e6f',
        ],
        'Audio review' => [
            'e05cf03cdddd3896e1ae94659e0a408d6232b6cedac97ca1b37abffe567b0e6f',
        ],
        'Custom Formats and Score' => [
            '2cad636dfc4dd146b70715d32f9f4bab9545d22113b50daca7a2834880faf712',
        ],
        'Encoding Details' => [
            '72b3eaec54c571009fe20525ed41da5179d7f1fa562d1605765b6c7928b66d9f',
        ],
        'Encoding details' => [
            '72b3eaec54c571009fe20525ed41da5179d7f1fa562d1605765b6c7928b66d9f',
        ],
        'Episode Anomalies' => [
            'd5c6eaf57f0139b33c4e789b110822abb9279315e93592dd471bd10b57db08b4',
        ],
        'Episode anomalies' => [
            'd5c6eaf57f0139b33c4e789b110822abb9279315e93592dd471bd10b57db08b4',
        ],
        'External IDs' => [
            '79410a47d48ac33e10a3763dbf03df110f04098fd2615e4daf119aae523b50b7',
        ],
        'External ids' => [
            '79410a47d48ac33e10a3763dbf03df110f04098fd2615e4daf119aae523b50b7',
        ],
        'File Timestamps' => [
            '2e564144392c5192b12b14e62baf2ad623a3f4e50e176af19b02289bccc3c0b0',
        ],
        'HDR and Color' => [
            'c5a326018706798cb764dfad3ad5e7f7c6b3c3409492fcf5d0fca638b5d83b5e',
        ],
        'HDR and color' => [
            'c5a326018706798cb764dfad3ad5e7f7c6b3c3409492fcf5d0fca638b5d83b5e',
        ],
        'Languages Overview' => [
            '66aea4a84d4cc32ca6385c5d7e616990361d65f8c69cb2f48e479b1007837a4c',
        ],
        'Library Links' => [
            '3817332925b32295c95f2ee7327dd01c25d40dd2a57ab262a652db5a9bce4374',
            'c694b02f10c61f5fec0d05664f675c240ef259d9209bc48223951ece0f4f6896',
            'b26c5a44d81f84a4e0b2bce3ca4e33383b833cc692082c6777b2b24455489ba5',
        ],
        'Library links' => [
            'b26c5a44d81f84a4e0b2bce3ca4e33383b833cc692082c6777b2b24455489ba5',
        ],
        'Movie Browser' => [
            '690729d04c3ea79ba5d05f1381b7b6239bb8f5f6c24cc4611f0f6b85e8998b5c',
            '3a19a881b1f70c34739004d0bff65341e31708b59469841302dd8333168cd621',
        ],
        'People and Ratings' => [
            '726238c754d6e552f48fb679283b3fe5cc2bdf376d1c5e268bf37acc92a4a9e3',
            '335647cbecea91fccf23f70c9e2e7850240b9295327038a5abb8331bbeb117fa',
            '3a0173c4c8008af2962aa69efaacc80b28a716461b826ee3f98e2aef76bc80c3',
        ],
        'People and ratings' => [
            '3a0173c4c8008af2962aa69efaacc80b28a716461b826ee3f98e2aef76bc80c3',
        ],
        'Playback Summary' => [
            '1c102f118595595d2acdfaf66f7c2ea5ac87e77c7de4e029c74be31d52928451',
        ],
        'Playback summary' => [
            '1c102f118595595d2acdfaf66f7c2ea5ac87e77c7de4e029c74be31d52928451',
        ],
        'Plex Collections and Labels' => [
            'd0d9790836f6d201f4a959c36e97affae5f6b11eb1c1e49f1dc0fca261502221',
        ],
        'Quality Review' => [
            '6f19426351fa4544818d1f43d1311f3015028b0c714c39381ebef0e3d7beda54',
        ],
        'Quality review' => [
            '6f19426351fa4544818d1f43d1311f3015028b0c714c39381ebef0e3d7beda54',
        ],
        'Release Dates Compare' => [
            '4783d1928f04d320c08b71a6f97af3e7a9bbc94daa1725e0d27e73d53c939540',
        ],
        'Release Details' => [
            '0a5bf06d237d70d1a4d80ae1e3202f4e70d02a50c61e44a36a0142c378613e3e',
            '372a2a877d35360449cc80aaf699838afccc35ca7fa1dbada81b883fb0b9d5a0',
            '3ae2822394225acd41c674066453cb8d39c6aa8d921b52eedc8e2c7af0b0b3d1',
        ],
        'Release details' => [
            '3ae2822394225acd41c674066453cb8d39c6aa8d921b52eedc8e2c7af0b0b3d1',
        ],
        'Season Consistency' => [
            '8cc1ba3bc8d5ec44f9c1916379bd3009c1506b5e81a1504f730e8c147e46d6a9',
        ],
        'Season consistency' => [
            '8cc1ba3bc8d5ec44f9c1916379bd3009c1506b5e81a1504f730e8c147e46d6a9',
        ],
        'Series Completion' => [
            '90712c39ea1a7aa889724871d4681cdda654c0eba031f9949893611aa609e1cf',
        ],
        'Series completion' => [
            '90712c39ea1a7aa889724871d4681cdda654c0eba031f9949893611aa609e1cf',
        ],
        'Subtitle Review' => [
            'dc61100cb49b4bc9510a632806c9a34bb9e34fd3688bb81526fadc9c24a16032',
        ],
        'Subtitle review' => [
            'dc61100cb49b4bc9510a632806c9a34bb9e34fd3688bb81526fadc9c24a16032',
        ],
        'Track Inventory' => [
            '697e2236dfae31fc8f952410ea783deff4d0282c934e01a8df93662022db0859',
        ],
        'Track inventory' => [
            '697e2236dfae31fc8f952410ea783deff4d0282c934e01a8df93662022db0859',
        ],
        'TV Episode Browser' => [
            'ce8b7948583d7d41e6b32d68af5da00cc3d467456793739d6ec3b239026d9cf8',
            '3e794bf5b74dda32510b790864c8a3943473e103360e8b5f119e1ff55fff81fc',
        ],
    ];

    public function targetVersion(): int
    {
        return 275;
    }

    public function describe(): string
    {
        return 'Taking the Title column out of the unchanged column presets saved from a template';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$db->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin taking the Title column out of the column presets: ' . $db->lastErrorMsg())->withCategory($category);
        }
        $changed = $this->rewrite(new SqliteStatementRunner($db, $logger), $category);
        if ($changed->isFailure()) {
            $db->exec('ROLLBACK');

            return $changed;
        }
        if (!$db->exec('COMMIT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit taking the Title column out of the column presets: ' . $error)->withCategory($category);
        }
        if ($changed->getValue() > 0) {
            $count = $changed->getValue();
            $logger->info(($count === 1 ? 'A column preset saved from a template leaves' : $count . ' column presets saved from a template leave') . ' out the Title column, because the Filename column already names the title and the templates now leave it out.', $category);
        }

        return Result::success('The column presets saved from a template hold the columns of their template, or the ones a person chose.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The canonical text of a list of columns: each column without its format and with its settings
     * sorted by name, so two lists that differ only in the order a save wrote the settings in, or in a
     * format an update rewrote, are the same text.
     *
     * @param list<mixed> $columns
     */
    public static function canonical(array $columns): string
    {
        $sorted = array_map(static function (mixed $column): mixed {
            if (is_array($column)) {
                unset($column['format']);
                ksort($column);
            }

            return $column;
        }, $columns);

        return Json::encodeValue($sorted, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?? '';
    }

    /**
     * Rewrites each unchanged column preset saved from a template and returns how many it rewrote.
     *
     * @return Result<int>
     */
    private function rewrite(SqliteStatementRunner $runner, string $category): Result
    {
        $read = $runner->fetchAll(
            "SELECT id, name, config_json FROM ui_presets WHERE kind = 'column' ORDER BY id",
            [],
            'Read the column presets',
            $category,
        );
        if ($read->isFailure()) {
            return Result::databaseFailure($read->getMessage())->withCategory($category);
        }

        $changed = 0;
        foreach ($read->getValue() as $row) {
            $stored = RowCast::string($row['config_json'] ?? null);
            $without = self::withoutTitle(RowCast::string($row['name'] ?? null), $stored);
            if ($without === null) {
                continue;
            }
            $saved = $runner->execute(
                'UPDATE ui_presets SET config_json = :config, updated_at = CURRENT_TIMESTAMP WHERE id = :id AND config_json = :stored',
                [
                    ':config' => [$without, SQLITE3_TEXT],
                    ':id' => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
                    ':stored' => [$stored, SQLITE3_TEXT],
                ],
                'Save a column preset without the Title column',
                $category,
            );
            if ($saved->isFailure()) {
                return Result::databaseFailure($saved->getMessage())->withCategory($category);
            }
            $changed++;
        }

        return Result::successWithInt($changed, 'Rewrote the unchanged column presets saved from a template.', LogLevel::Debug)->withCategory($category);
    }

    /**
     * The stored text without the Title column when it is the columns an install saved from a version
     * of the template of that name, and null for any other text, which a person changed or which this step
     * already rewrote.
     */
    private static function withoutTitle(string $name, string $stored): ?string
    {
        $columns = Json::decodeValue($stored, $problem);
        if (!is_array($columns) || !array_is_list($columns) || !in_array(hash('sha256', self::canonical($columns)), self::SHIPPED_FORMS[$name] ?? [], true)) {
            return null;
        }
        $kept = array_values(array_filter($columns, static fn(mixed $column): bool => !is_array($column) || ($column['key'] ?? null) !== self::TITLE_KEY));

        return Json::encodeValue($kept, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
