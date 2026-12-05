<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\Remote\HeldTagLink;
use App\Library\TitleTags\Remote\TitleTagOwedPushRepository;
use App\Library\TitleTags\TagSets\IncludedTagSets;
use App\Library\TitleTags\TitleTagConfigurationTransfer;
use App\Library\TitleTags\TitleTagFileScope;
use App\Library\TitleTags\TitleTagImportSwitchedOff;
use App\Library\TitleTags\TitleTagIntegrationService;
use App\Library\TitleTags\TitleTagRuleService;
use App\Tasks\System\SyncTitleTagsSystemTask;
use App\Web\Repositories\StarterRuleRepository;
use App\Web\Services\RetiredStarterRuleForms;
use App\Web\Services\StarterRuleCopyUpgrade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\RemoteTagPushFixture;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\TitleTagConfigurationTransferFixture;

/**
 * The configuration file round trip between two installations.
 *
 * Each installation is its own in-memory database. The target numbers its connections
 * differently from the source, so a link that traveled by row id would land on the wrong
 * instance. Tag id 5 names `dont-encode` on one Sonarr and `kids` on the other.
 */
final class TitleTagConfigurationTransferTest extends TestCase
{
    private const string SOURCE_CONNECTIONS = "(1, 'sonarr_main', 'Sonarr Main', 'sonarr', 1),
        (2, 'sonarr_anime', 'Sonarr Anime', 'sonarr', 1),
        (3, 'plex_main', 'Plex Main', 'plex', 1),
        (4, 'radarr_main', 'Radarr Main', 'radarr', 1)";

    /** The same config keys under other ids, and `sonarr_anime` arrives disabled as a bundle brings it. */
    private const string TARGET_CONNECTIONS = "(10, 'radarr_main', 'Radarr Main', 'radarr', 1),
        (20, 'sonarr_anime', 'Sonarr Anime', 'sonarr', 0),
        (30, 'sonarr_main', 'Sonarr Main', 'sonarr', 1),
        (40, 'plex_main', 'Plex Main', 'plex', 1)";

    private const string NOW = '2026-09-27 10:00:00';

    private const string RULE_CONFIG = '{"assignment_mode":"maintain","file_match_mode":"any_file","conditions":[{"source":"title","field":"kind","operator":"eq","values":["movie"],"connector":"and","enabled":true}]}';

    /** @var list<SqliteConnection> */
    private array $databases = [];

    protected function tearDown(): void
    {
        foreach ($this->databases as $db) {
            $db->close();
        }
    }

    public function testTheWholeExportNamesEachConnectionByKeyAndType(): void
    {
        [$db, $transfer] = $this->installation(self::SOURCE_CONNECTIONS);
        $this->seedSource($db);

        $export = $transfer->export();
        self::assertTrue($export->isSuccess(), $export->getMessage());
        $payload = $export->getValue();

        self::assertSame(TitleTagConfigurationTransfer::FORMAT_VERSION, $payload['version']);
        $links = self::section($payload, 'tag_mappings');
        self::assertSame(
            [['sonarr_main', 'sonarr', '5'], ['sonarr_anime', 'sonarr', '5'], ['plex_main', 'plex', 'Netflix']],
            array_map(
                static fn(array $row): array => [$row['connection_key'], $row['connection_type'], Cast::toString($row['remote_key'])],
                $links,
            ),
        );
        self::assertArrayNotHasKey('connection_id', $links[0]);
        $settings = self::section($payload, 'tag_sync_connections');
        self::assertSame(['sonarr_main'], array_column($settings, 'connection_key'));
        self::assertArrayNotHasKey('last_run_at', $settings[0]);
        self::assertArrayNotHasKey('connection_id', $settings[0]);
        // The own schedule's interval comes from its schedule row, which does not travel itself.
        self::assertSame(90, $settings[0]['interval_minutes']);
        self::assertIsArray($payload['tag_remote_skips']);
        self::assertSame(['sonarr_anime'], array_column($payload['tag_remote_skips'], 'connection_key'));
        self::assertIsArray($payload['tag_groups']);
        self::assertSame(['Release groups', 'Streaming'], array_column($payload['tag_groups'], 'name'));
    }

    public function testAScopedExportCarriesThePickedTagsTheirGroupAndWhatPointsAtThem(): void
    {
        [$db, $transfer] = $this->installation(self::SOURCE_CONNECTIONS);
        $this->seedSource($db);
        self::assertTrue($db->exec(
            "INSERT INTO tag_definitions (id, kind, name, name_normalized, enabled, config_json, stats_json,
                                          created_at, updated_at)
             VALUES (1, 'policy', 'Guard', 'guard', 1, '{}', '{}', '" . self::NOW . "', '" . self::NOW . "')",
        ));
        self::assertTrue($db->exec('INSERT INTO tag_definition_tags (definition_id, tag_id) VALUES (1, 1), (1, 2)'));

        $export = $transfer->export([1]);
        self::assertTrue($export->isSuccess(), $export->getMessage());
        $payload = $export->getValue();

        self::assertIsArray($payload['tags']);
        self::assertSame(['dont-encode'], array_column($payload['tags'], 'tag_key'));
        self::assertIsArray($payload['tag_groups']);
        self::assertSame(['Release groups'], array_column($payload['tag_groups'], 'name'));
        self::assertIsArray($payload['tag_definitions']);
        self::assertCount(1, $payload['tag_definitions']);
        self::assertIsArray($payload['tag_definition_tags']);
        self::assertSame([1], array_column($payload['tag_definition_tags'], 'tag_id'));
        self::assertIsArray($payload['tag_mappings']);
        self::assertSame(['sonarr_main'], array_column($payload['tag_mappings'], 'connection_key'));
        self::assertSame([], $payload['tag_sync_connections']);
        self::assertSame([], $payload['tag_remote_skips']);
    }

    public function testSpecificSyncAppearanceSurvivesExportAndImport(): void
    {
        [$source, $sourceTransfer] = $this->installation(self::SOURCE_CONNECTIONS);
        $this->seedSource($source);
        self::assertTrue($source->exec("UPDATE tag_sync_connections SET random_colors = 0, random_icons = 0, color = '#12ab34', icon = 'fa-star'"));
        $export = $sourceTransfer->export();
        self::assertTrue($export->isSuccess(), $export->getMessage());
        [$target, $targetTransfer] = $this->installation(self::TARGET_CONNECTIONS);
        $import = $targetTransfer->import($export->getValue());
        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame([['#12ab34', 'fa-star']], $this->rows($target, 'SELECT color, icon FROM tag_sync_connections'));
    }

    public function testAnExportRestoresOntoAnInstallationWhoseConnectionIdsDiffer(): void
    {
        [$source, $sourceTransfer] = $this->installation(self::SOURCE_CONNECTIONS);
        $this->seedSource($source);
        $export = $sourceTransfer->export();
        self::assertTrue($export->isSuccess(), $export->getMessage());

        [$target, $targetTransfer] = $this->installation(self::TARGET_CONNECTIONS);
        $import = $targetTransfer->import($export->getValue());
        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame(
            'Imported 3 tags, 2 groups, 3 links, the sync settings of 1 connection, and 1 skipped connection tag.'
            . ' Anything already here was left as it is.',
            $import->getMessage(),
        );
        self::assertSame(10, $import->getValue());

        // Tag 5 on each Sonarr reaches the tag its own instance means.
        self::assertSame(
            [[30, '5', 'dont-encode', 'Dont Encode'], [20, '5', 'kids', 'Kids'], [40, 'Netflix', 'Netflix', 'Netflix']],
            $this->rows($target, 'SELECT m.connection_id, m.remote_key, m.remote_name, t.label
                                    FROM tag_mappings m JOIN tags t ON t.id = m.tag_id ORDER BY t.id'),
        );
        self::assertSame(
            [['Dont Encode', 'Release groups'], ['Kids', null], ['Netflix', 'Streaming']],
            $this->rows($target, 'SELECT t.label, g.name FROM tags t LEFT JOIN tag_groups g ON g.id = t.group_id ORDER BY t.id'),
        );
        self::assertSame(
            [['Release groups', 'style-teal', '[{"field":"name","operator":"starts_with","value":"-"}]'],
                ['Streaming', null, '[]']],
            $this->rows($target, 'SELECT name, color, join_filters_json FROM tag_groups ORDER BY sort_order'),
        );
        self::assertSame(
            [[30, 'automatic', 'own', 'except', '[{"field":"name","operator":"is","value":"kids"}]', 1, 1]],
            $this->rows($target, 'SELECT connection_id, sync_kind, schedule_kind, scope_kind,
                                         filters_json, smart_case, keep_short_upper
                                    FROM tag_sync_connections'),
        );
        // The own schedule is a row of its own here, keyed by this installation's connection id.
        self::assertSame(
            [['title-tag-sync:30', 90, 'minutes', '{"connection_ids":[30]}']],
            $this->rows($target, "SELECT system_key, interval_value, interval_unit, options_json FROM schedules
                                   WHERE system_key LIKE 'title-tag-sync:%'"),
        );
        // The skip lands on the disabled Sonarr, which a bundle brings in until its key is entered.
        self::assertSame(
            [[20, '9', 'unlinked']],
            $this->rows($target, 'SELECT connection_id, remote_key, skip_kind FROM tag_remote_skips'),
        );
    }

    public function testGroupAppearanceAndFollowingChoicesTravelInAnExport(): void
    {
        [$source, $sourceTransfer] = $this->installation(self::SOURCE_CONNECTIONS);
        $this->seedSource($source);
        self::assertTrue($source->exec("UPDATE tag_groups SET icon = 'fa-star' WHERE name = 'Release groups'"));
        self::assertTrue($source->exec("UPDATE tags SET follow_group_color = 1, follow_group_icon = 1 WHERE label = 'Dont Encode'"));
        $export = $sourceTransfer->export();
        self::assertTrue($export->isSuccess(), $export->getMessage());

        [$target, $targetTransfer] = $this->installation(self::TARGET_CONNECTIONS);
        $import = $targetTransfer->import($export->getValue());
        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame([['fa-star']], $this->rows(
            $target,
            "SELECT icon FROM tag_groups WHERE name = 'Release groups'",
        ));
        self::assertSame([[1, 1, 'style-teal', 'fa-star']], $this->rows(
            $target,
            "SELECT follow_group_color, follow_group_icon, color, icon FROM tags WHERE label = 'Dont Encode'",
        ));
    }

    /**
     * The archive reason travels with an archived tag: a tag Radarr deleted names the Radarr here
     * with the same config key, and a tag archived by hand stays the user's.
     */
    public function testAnArchivedTagKeepsWhyAndWhenAcrossInstallations(): void
    {
        [$source, $sourceTransfer] = $this->installation(self::SOURCE_CONNECTIONS);
        $now = self::NOW;
        self::assertTrue($source->exec("INSERT INTO tags (id, tag_key, label, label_normalized, is_archived, archived_at, archive_kind, archive_connection_id, created_at, updated_at) VALUES
            (1, 'gone', 'Gone', 'gone', 1, '2026-09-22 08:00:00', 'remote_deleted', 4, '{$now}', '{$now}'),
            (2, 'retired', 'Retired', 'retired', 1, '2026-09-21 08:00:00', 'user', NULL, '{$now}', '{$now}'),
            (3, 'orphan', 'Orphan', 'orphan', 1, NULL, 'remote_deleted', 2, '{$now}', '{$now}')"));
        $export = $sourceTransfer->export();
        self::assertTrue($export->isSuccess(), $export->getMessage());

        [$target, $targetTransfer] = $this->installation("(10, 'radarr_main', 'Radarr Main', 'radarr', 1)");
        $import = $targetTransfer->import($export->getValue());

        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame(
            [['Gone', 1, '2026-09-22 08:00:00', 'remote_deleted', 10],
                ['Retired', 1, '2026-09-21 08:00:00', 'user', null],
                ['Orphan', 1, null, 'remote_deleted', null]],
            $this->rows($target, 'SELECT label, is_archived, archived_at, archive_kind, archive_connection_id FROM tags ORDER BY id'),
        );
    }

    /**
     * A former link names the tag a removed link held, so a remote tag recreated after a
     * restore returns to the tag the user joined it to. It travels by config key as a link does.
     */
    public function testFormerLinksTravelByConnectionKeyAndLandOnTheImportedTags(): void
    {
        [$source, $sourceTransfer] = $this->installation(self::SOURCE_CONNECTIONS);
        $this->seedSource($source);
        $this->seedFormerLinks($source);

        $export = $sourceTransfer->export();
        self::assertTrue($export->isSuccess(), $export->getMessage());
        $formerLinks = self::section($export->getValue(), 'tag_former_links');
        self::assertSame(
            [['sonarr_main', 'sonarr', 'dont_encode', 1], ['sonarr_anime', 'sonarr', 'waiting-for-subs', 1],
                ['plex_main', 'plex', 'Kids Shows', 2]],
            array_map(
                static fn(array $row): array => [$row['connection_key'], $row['connection_type'], $row['remote_name'], $row['tag_id']],
                $formerLinks,
            ),
        );
        self::assertArrayNotHasKey('connection_id', $formerLinks[0]);

        [$target, $targetTransfer] = $this->installation(self::TARGET_CONNECTIONS);
        $import = $targetTransfer->import($export->getValue());

        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame(
            'Imported 3 tags, 2 groups, 3 links, the earlier tags of 3 connection tags, the sync settings of 1'
            . ' connection, and 1 skipped connection tag. Anything already here was left as it is.',
            $import->getMessage(),
        );
        self::assertSame(
            [[20, 'waiting-for-subs', 'Dont Encode', self::NOW], [30, 'dont_encode', 'Dont Encode', self::NOW],
                [40, 'Kids Shows', 'Kids', self::NOW]],
            $this->rows($target, 'SELECT f.connection_id, f.remote_name, t.label, f.created_at
                                    FROM tag_former_links f JOIN tags t ON t.id = f.tag_id
                                   ORDER BY f.connection_id'),
        );

        $second = $targetTransfer->import($export->getValue());
        self::assertTrue($second->isSuccess(), $second->getMessage());
        self::assertSame('Everything in the file is already here.', $second->getMessage());
    }

    public function testAScopedExportCarriesOnlyThePickedTagsFormerLinks(): void
    {
        [$source, $sourceTransfer] = $this->installation(self::SOURCE_CONNECTIONS);
        $this->seedSource($source);
        $this->seedFormerLinks($source);

        $export = $sourceTransfer->export([2]);

        self::assertTrue($export->isSuccess(), $export->getMessage());
        self::assertSame(
            ['Kids Shows'],
            array_column(self::section($export->getValue(), 'tag_former_links'), 'remote_name'),
        );
    }

    /**
     * A former link here was written by this installation's own unlink or deletion, so the
     * file's former link under the same name leaves it alone. One whose connection is missing
     * is left out and named, and one with no name refuses the file.
     */
    public function testAFormerLinkHereKeepsItsTagAndAMissingConnectionIsNamed(): void
    {
        [$target, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        self::assertTrue($target->exec(
            "INSERT INTO tags (id, tag_key, label, label_normalized, description, created_at, updated_at)
             VALUES (1, 'mine', 'Mine', 'mine', '', '" . self::NOW . "', '" . self::NOW . "')",
        ));
        self::assertTrue($target->exec(
            "INSERT INTO tag_former_links (connection_id, remote_name, tag_id, created_at)
             VALUES (30, 'Waiting', 1, '" . self::NOW . "')",
        ));
        $formerLink = static fn(string $key, string $name): array => ['connection_key' => $key,
            'connection_type' => 'sonarr', 'remote_name' => $name, 'tag_id' => 8, 'created_at' => self::NOW];

        $import = $transfer->import($this->file([
            'tags' => [self::tagRow(8, 'theirs', 'Theirs')],
            'tag_former_links' => [$formerLink('sonarr_main', 'waiting'), $formerLink('sonarr_4k', 'waiting')],
        ]));

        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame(
            'Imported 1 tag. Anything already here was left as it is. Left out the earlier tag of 1 connection tag'
            . ' for sonarr_4k, because no connection here of the same kind has the same ID.',
            $import->getMessage(),
        );
        self::assertSame([[30, 'Waiting', 1]], $this->rows($target, 'SELECT connection_id, remote_name, tag_id FROM tag_former_links'));

        $refused = $transfer->import($this->file([
            'tags' => [self::tagRow(8, 'theirs', 'Theirs')],
            'tag_former_links' => [$formerLink('sonarr_main', ' ')],
        ]));
        self::assertTrue($refused->isFailure());
        self::assertSame('The export contains an earlier tag with no connection tag name.', $refused->getMessage());
    }

    /** Unicode former links keep the first spelling and tag on each connection. */
    public function testUnicodeFormerLinksKeepTheFirstNameAndTagPerConnection(): void
    {
        [$db, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        $formerLink = static fn(string $key, string $name, int $tagId): array => [
            'connection_key' => $key, 'connection_type' => 'sonarr',
            'remote_name' => $name, 'tag_id' => $tagId, 'created_at' => self::NOW,
        ];
        $payload = $this->file([
            'tags' => [self::tagRow(1, 'first', 'First'), self::tagRow(2, 'second', 'Second')],
            'tag_former_links' => [
                $formerLink('sonarr_main', 'Été', 1),
                $formerLink('sonarr_main', 'ÉTÉ', 2),
                $formerLink('sonarr_anime', 'ÉTÉ', 2),
            ],
        ]);

        $imported = $transfer->import($payload);
        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertStringContainsString('earlier tags of 2 connection tags', $imported->getMessage());
        $expected = [[20, 'ÉTÉ', 'second'], [30, 'Été', 'first']];
        $sql = 'SELECT f.connection_id, f.remote_name, t.tag_key FROM tag_former_links f
                JOIN tags t ON t.id = f.tag_id ORDER BY f.connection_id';
        self::assertSame($expected, $this->rows($db, $sql));

        $payload['tag_former_links'] = [$formerLink('sonarr_main', 'été', 2)];
        $again = $transfer->import($payload);
        self::assertTrue($again->isSuccess(), $again->getMessage());
        self::assertSame('Everything in the file is already here.', $again->getMessage());
        self::assertSame($expected, $this->rows($db, $sql));
    }

    public function testASecondImportOfTheSameFileAddsNothing(): void
    {
        [$source, $sourceTransfer] = $this->installation(self::SOURCE_CONNECTIONS);
        $this->seedSource($source);
        $payload = $sourceTransfer->export()->getValue();

        [$target, $targetTransfer] = $this->installation(self::TARGET_CONNECTIONS);
        self::assertTrue($targetTransfer->import($payload)->isSuccess());
        $second = $targetTransfer->import($payload);

        self::assertTrue($second->isSuccess(), $second->getMessage());
        self::assertSame(0, $second->getValue());
        self::assertSame('Everything in the file is already here.', $second->getMessage());
        self::assertSame(3, $this->scalar($target, 'SELECT COUNT(*) FROM tag_mappings'));
        self::assertSame(2, $this->scalar($target, 'SELECT COUNT(*) FROM tag_groups'));
    }

    /**
     * A reconcile over a linked connection records its run on a row of the defaults. That row
     * is not the user's choice, so the file's settings still land on it.
     */
    public function testSettingsLandOnAConnectionWhoseRowOnlyRecordsARun(): void
    {
        [$source, $sourceTransfer] = $this->installation(self::SOURCE_CONNECTIONS);
        $this->seedSource($source);
        $payload = $sourceTransfer->export()->getValue();

        [$target, $targetTransfer] = $this->installation(self::TARGET_CONNECTIONS);
        self::assertTrue($target->exec(
            "INSERT INTO tag_sync_connections
                (connection_id, sync_kind, direction_kind, schedule_kind, scope_kind, filters_json,
                 clean_separators, smart_case, keep_short_upper, random_colors, random_icons, link_same_names,
                 remote_delete_kind, last_run_at, created_at, updated_at)
             VALUES (30, 'off', 'pull', 'with_app', 'all', '[]', 0, 0, 1, 0, 0, 1, 'archive',
                     '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')",
        ));

        $import = $targetTransfer->import($payload);

        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame(
            [['automatic', 'own', self::NOW]],
            $this->rows($target, 'SELECT sync_kind, schedule_kind, last_run_at FROM tag_sync_connections WHERE connection_id = 30'),
        );
    }

    public function testRowsAlreadyHereKeepTheirOwnValues(): void
    {
        [$source, $sourceTransfer] = $this->installation(self::SOURCE_CONNECTIONS);
        $this->seedSource($source);
        $payload = $sourceTransfer->export()->getValue();

        [$target, $targetTransfer] = $this->installation(self::TARGET_CONNECTIONS);
        self::assertTrue($target->exec(
            "INSERT INTO tag_groups (id, name, name_normalized, color, sort_order, join_filters_json, created_at, updated_at)
             VALUES (7, 'RELEASE GROUPS', 'release groups', 'style-red', 0, '[]', '" . self::NOW . "', '" . self::NOW . "')",
        ));
        self::assertTrue($target->exec(
            "INSERT INTO tags (id, tag_key, label, label_normalized, description, group_id, created_at, updated_at)
             VALUES (1, 'dont-encode', 'Dont Encode', 'dont encode', '', NULL, '" . self::NOW . "', '" . self::NOW . "')",
        ));
        self::assertTrue($target->exec(
            "INSERT INTO tag_sync_connections
                (connection_id, sync_kind, direction_kind, schedule_kind, scope_kind, filters_json,
                 clean_separators, smart_case, keep_short_upper, random_colors, random_icons, link_same_names,
                 remote_delete_kind, created_at, updated_at)
             VALUES (30, 'review', 'pull', 'with_app', 'all', '[]', 0, 0, 0, 0, 0, 1, 'archive',
                     '" . self::NOW . "', '" . self::NOW . "')",
        ));

        $import = $targetTransfer->import($payload);

        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame(
            [['RELEASE GROUPS', 'style-red', '[]'], ['Streaming', null, '[]']],
            $this->rows($target, 'SELECT name, color, join_filters_json FROM tag_groups ORDER BY sort_order'),
        );
        self::assertNull($this->rows($target, "SELECT group_id FROM tags WHERE tag_key = 'dont-encode'")[0][0]);
        self::assertSame('review', $this->rows($target, 'SELECT sync_kind FROM tag_sync_connections')[0][0]);
        // A new tag of the file's Release Groups joins the group of that name already here.
        self::assertTrue($source->exec("UPDATE tags SET group_id = 1 WHERE tag_key = 'kids'"));
        $kids = $sourceTransfer->export([2])->getValue();
        self::assertTrue($target->exec("DELETE FROM tag_mappings WHERE tag_id = (SELECT id FROM tags WHERE tag_key = 'kids')"));
        self::assertTrue($target->exec("DELETE FROM tags WHERE tag_key = 'kids'"));
        self::assertTrue($targetTransfer->import($kids)->isSuccess());
        self::assertSame(7, $this->scalar($target, "SELECT group_id FROM tags WHERE tag_key = 'kids'"));
    }

    public function testRowsOfAConnectionThisInstallationLacksAreLeftOutAndNamed(): void
    {
        [$source, $sourceTransfer] = $this->installation(self::SOURCE_CONNECTIONS);
        $this->seedSource($source);
        $payload = $sourceTransfer->export()->getValue();

        // sonarr_anime is missing, and plex_main is a Jellyfin here, where Plex's keys mean nothing.
        [$target, $targetTransfer] = $this->installation(
            "(10, 'sonarr_main', 'Sonarr Main', 'sonarr', 1), (11, 'plex_main', 'Jellyfin', 'jellyfin', 1)",
        );
        $import = $targetTransfer->import($payload);

        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame(
            'Imported 3 tags, 2 groups, 1 link, and the sync settings of 1 connection.'
            . ' Anything already here was left as it is.'
            . ' Left out 2 links and 1 skipped connection tag for plex_main and sonarr_anime,'
            . ' because no connection here of the same kind has the same ID.',
            $import->getMessage(),
        );
        self::assertSame([[10, '5']], $this->rows($target, 'SELECT connection_id, remote_key FROM tag_mappings'));
        self::assertSame(0, $this->scalar($target, 'SELECT COUNT(*) FROM tag_remote_skips'));
    }

    public function testASkipIsLeftOutWhereTheAppTagIsLinkedHere(): void
    {
        [$target, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        self::assertTrue($target->exec(
            "INSERT INTO tags (id, tag_key, label, label_normalized, description, created_at, updated_at)
             VALUES (1, 'mine', 'Mine', 'mine', '', '" . self::NOW . "', '" . self::NOW . "')",
        ));
        self::assertTrue($target->exec(
            "INSERT INTO tag_mappings (id, connection_id, remote_key, remote_name, direction, tag_id, enabled,
                                       created_at, updated_at)
             VALUES (1, 20, '9', 'waiting', 'inbound', 1, 1, '" . self::NOW . "', '" . self::NOW . "')",
        ));

        $import = $transfer->import($this->file([
            'tag_remote_skips' => [
                ['connection_key' => 'sonarr_anime', 'connection_type' => 'sonarr', 'remote_key' => '9',
                    'skip_kind' => 'unlinked', 'created_at' => self::NOW],
            ],
        ]));

        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame(0, $this->scalar($target, 'SELECT COUNT(*) FROM tag_remote_skips'));
    }

    /**
     * An imported link keeps the name the file gives it, so a catalog that shows another name for
     * the number holds the link until a person chooses Keep New Name or Link Another Tag, rather
     * than pull and send the tag that holds the number here. A link with no name in the file
     * takes the catalog's.
     */
    public function testAnImportedLinkKeepsTheFilesNameAndArrivesHeldWhenTheCatalogNamesTheNumberOtherwise(): void
    {
        [$target, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        self::assertTrue($target->exec(
            "INSERT INTO mediamanager_tags (remote_tag_id, service, name, connection_id)
             VALUES (5, 'sonarr', 'decoy', 30), (6, 'radarr', 'old-name', 10)",
        ));

        $import = $transfer->import($this->file([
            'tags' => [self::tagRow(1, 'remux', 'Remux'), self::tagRow(2, 'old', 'Old')],
            'tag_mappings' => [
                self::linkRow('sonarr_main', 'sonarr', '5', 'remux', 1),
                self::linkRow('sonarr_anime', 'sonarr', '5', 'kids', 1),
                self::linkRow('radarr_main', 'radarr', '6', '', 2),
            ],
        ]));

        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame(
            [[10, 'old-name', 0], [20, 'kids', 0], [30, 'remux', 1]],
            $this->rows($target, 'SELECT connection_id, remote_name, ' . HeldTagLink::isHeldSql('m') . ' FROM tag_mappings m ORDER BY connection_id'),
        );
    }

    /** A tag renamed in Tabularr keeps its link unheld, because the app still names the number as the file does. */
    public function testATagRenamedHereArrivesWithItsLinkUnheld(): void
    {
        [$target, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        self::assertTrue($target->exec(
            "INSERT INTO mediamanager_tags (remote_tag_id, service, name, connection_id) VALUES (5, 'sonarr', 'dont-encode', 30)",
        ));

        $import = $transfer->import($this->file([
            'tags' => [self::tagRow(1, 'dont-encode', 'Keep Encoded As Is')],
            'tag_mappings' => [self::linkRow('sonarr_main', 'sonarr', '5', 'dont-encode', 1)],
        ]));

        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame(
            [['Keep Encoded As Is', 'dont-encode', 0]],
            $this->rows($target, 'SELECT t.label, m.remote_name, ' . HeldTagLink::isHeldSql('m') . ' FROM tag_mappings m JOIN tags t ON t.id = m.tag_id'),
        );
    }

    public function testAnInvalidGroupFilterRefusesTheWholeFile(): void
    {
        [$target, $transfer] = $this->installation(self::TARGET_CONNECTIONS);

        $import = $transfer->import($this->file([
            'tag_groups' => [
                ['id' => 1, 'name' => 'Broken', 'color' => null, 'sort_order' => 0,
                    'join_filters_json' => '[{"field":"name","operator":"matches","value":"(unclosed"}]'],
            ],
            'tags' => [self::tagRow(1, 'fresh', 'Fresh')],
        ]));

        self::assertTrue($import->isFailure());
        self::assertSame(ResultSubtype::InvalidArgumentFailure, $import->getSubtype());
        self::assertSame(
            'The group "Broken" cannot be imported. Filter 1 has an invalid regular expression.',
            $import->getMessage(),
        );
        self::assertSame(0, $this->scalar($target, 'SELECT COUNT(*) FROM tags'));
        self::assertSame(0, $this->scalar($target, 'SELECT COUNT(*) FROM tag_groups'));
    }

    public function testInvalidSyncSettingsRefuseTheFileAndNameTheConnection(): void
    {
        [$target, $transfer] = $this->installation(self::TARGET_CONNECTIONS);

        $import = $transfer->import($this->file([
            'tags' => [self::tagRow(1, 'fresh', 'Fresh')],
            'tag_sync_connections' => [
                self::settingsRow('sonarr_main', 'sonarr', ['sync_kind' => 'sometimes']),
            ],
        ]));

        self::assertTrue($import->isFailure());
        self::assertSame(
            'The sync settings of the connection sonarr_main cannot be imported. Choose Off, Review, or Automatic for the mode.',
            $import->getMessage(),
        );
        self::assertSame(0, $this->scalar($target, 'SELECT COUNT(*) FROM tags'));
    }

    public function testSyncFiltersThatAreNotAListRefuseTheFile(): void
    {
        [, $transfer] = $this->installation(self::TARGET_CONNECTIONS);

        $import = $transfer->import($this->file([
            'tag_sync_connections' => [
                self::settingsRow('sonarr_main', 'sonarr', ['filters_json' => 'not json']),
            ],
        ]));

        self::assertTrue($import->isFailure());
        self::assertSame('The sync filters of the connection sonarr_main are not a list.', $import->getMessage());
    }

    /** Version 4 is the format whose rules on any track still shared one track. */
    public function testAnOlderFormatIsRefused(): void
    {
        [$target, $transfer] = $this->installation(self::TARGET_CONNECTIONS);

        $import = $transfer->import(['version' => 4, 'tags' => [self::tagRow(1, 'fresh', 'Fresh')]]);

        self::assertTrue($import->isFailure());
        self::assertSame(
            'Choose a version 7 title tag export. Export again from the installation that wrote this file.',
            $import->getMessage(),
        );
        self::assertSame(0, $this->scalar($target, 'SELECT COUNT(*) FROM tags'));
    }

    /** A file written before a track count of none was 0 asks for it as an empty one. */
    public function testAVersionFiveFileHasItsRulesOnAnEmptyTrackCountConverted(): void
    {
        [$target, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        $condition = ['id' => '', 'source' => 'general', 'field' => 'text_count', 'operator' => 'is_null', 'values' => [], 'connector' => 'and'];
        $rows = [];
        foreach (['any_file', 'no_file'] as $id => $mode) {
            $rows[] = ['id' => $id + 1, 'kind' => 'rule', 'name' => $mode, 'name_normalized' => $mode, 'enabled' => 1,
                'config_json' => json_encode(['assignment_mode' => 'maintain', 'file_match_mode' => $mode, 'conditions' => [$condition]], JSON_THROW_ON_ERROR)];
        }

        self::assertTrue($transfer->import(['version' => 5] + $this->file(['tag_definitions' => $rows]))->isSuccess());

        $operators = static fn(string $name): string => "SELECT group_concat(json_extract(value, '$.operator')) FROM tag_definitions, json_each(config_json, '$.conditions') WHERE name = '{$name}'";
        self::assertSame(['eq', 'eq,is_null'], [$target->querySingle($operators('any_file')), $target->querySingle($operators('no_file'))]);
    }

    public function testAnApiEnvelopeIsNotAnExport(): void
    {
        [, $transfer] = $this->installation(self::TARGET_CONNECTIONS);

        $import = $transfer->import(['ok' => true, 'data' => $this->file([])]);

        self::assertTrue($import->isFailure());
    }

    public function testImportUsesTheSameFontAwesomeIconValidationAsTagSave(): void
    {
        [$target, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        $row = self::tagRow(1, 'fresh', 'Fresh');
        $row['icon'] = 'solar-star-bold';

        $import = $transfer->import($this->file(['tags' => [$row]]));

        self::assertTrue($import->isFailure());
        self::assertStringContainsString('Font Awesome solid', $import->getMessage());
        self::assertSame(0, $this->scalar($target, 'SELECT COUNT(*) FROM tags'));
    }

    /** An unknown kind of connection would steer the sync's SQL at no satellite, so the file is refused and rolled back. */
    public function testALinkForAnUnknownAppRefusesTheFile(): void
    {
        [$target, $transfer] = $this->installation(self::TARGET_CONNECTIONS);

        $import = $transfer->import($this->file([
            'tags' => [self::tagRow(1, 'fresh', 'Fresh')],
            'tag_mappings' => [self::linkRow('whatnot_main', 'whatnot', 'x', 'x', 1)],
        ]));

        self::assertTrue($import->isFailure());
        self::assertSame('The export contains a link for an unknown kind of connection, "whatnot".', $import->getMessage());
        self::assertSame(0, $this->scalar($target, 'SELECT COUNT(*) FROM tags'));
    }

    public function testAnExistingRuleOfTheSameNameKeepsItsOwnConditions(): void
    {
        [$target, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        self::assertTrue($target->exec(
            "INSERT INTO tag_definitions (id, kind, name, name_normalized, enabled, config_json, stats_json,
                                          created_at, updated_at)
             VALUES (1, 'rule', 'Anime', 'anime', 1, '{\"mine\":true}', '{}', '" . self::NOW . "', '" . self::NOW . "')",
        ));

        $import = $transfer->import($this->file([
            'tag_definitions' => [
                ['id' => 4, 'kind' => 'rule', 'name' => 'Anime', 'name_normalized' => 'anime',
                    'enabled' => 0, 'config_json' => '{"theirs":true}', 'stats_json' => '{"runs":9}'],
            ],
        ]));

        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame('{"mine":true}', Cast::toString($target->querySingle('SELECT config_json FROM tag_definitions')));
    }

    #[DataProvider('unreadableRules')]
    public function testARuleWhoseConditionsCannotBeReadIsLeftOutAndNamed(string $kind, string $config, string $tail): void
    {
        [$target, $transfer] = $this->installation(self::TARGET_CONNECTIONS);

        $import = $transfer->import($this->file([
            'tags' => [self::tagRow(1, 'fresh', 'Fresh')],
            'tag_definitions' => [
                ['id' => 1, 'kind' => $kind, 'name' => 'Broken', 'enabled' => 1, 'config_json' => $config],
                ['id' => 2, 'kind' => 'rule', 'name' => 'Movies', 'enabled' => 1, 'config_json' => self::RULE_CONFIG],
            ],
            'tag_definition_tags' => [['definition_id' => 1, 'tag_id' => 1], ['definition_id' => 2, 'tag_id' => 1]],
        ]));

        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame(2, $import->getValue());
        self::assertStringEndsWith('The ' . $kind . ' "Broken" was left out, because ' . $tail, $import->getMessage());
        self::assertSame([['Movies']], $this->rows($target, 'SELECT name FROM tag_definitions'));
        self::assertSame([['Movies', 'Fresh']], $this->rows($target, 'SELECT d.name, t.label FROM tag_definition_tags dt
            JOIN tag_definitions d ON d.id = dt.definition_id JOIN tags t ON t.id = dt.tag_id'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function unreadableRules(): iterable
    {
        $conditions = static fn(string $rows): string => '{"assignment_mode":"maintain","file_match_mode":"any_file","conditions":' . $rows . '}';
        $good = '{"source":"title","field":"kind","operator":"eq","values":["movie"]}';
        yield 'broken JSON' => ['rule', '{bad', 'its conditions cannot be read.'];
        yield 'not an object' => ['rule', '7', 'its conditions cannot be read.'];
        yield 'no modes' => ['rule', '{"conditions":[' . $good . ']}', 'it does not say which files it matches or what it does with them.'];
        yield 'no conditions' => ['rule', $conditions('[]'), 'its conditions cannot be read. The rule has no conditions.'];
        yield 'conditions of another shape' => ['rule', $conditions('[[[1]],{"a":null}]'), 'its conditions cannot be read. Condition row 1 is not complete.'];
        yield 'one condition of two' => ['rule', $conditions('[' . $good . ',{"source":"title"}]'), 'its conditions cannot be read. Condition row 2 is not complete.'];
        yield 'values that are no list of text' => ['rule', $conditions('[{"source":"title","field":"kind","operator":"eq","values":[["movie"]]}]'), 'its conditions cannot be read. Condition row 1 is not complete.'];
        yield 'an unknown field' => ['rule', $conditions('[{"source":"title","field":"nope","operator":"eq"}]'), 'its conditions cannot be read. Condition row 1 has invalid field "title.nope" for operator "eq".'];
        yield 'a comparison of nothing' => ['rule', $conditions('[{"source":"file","field":"file_size","operator":"gt","compare_to":[]}]'), 'its conditions cannot be read. Condition row 1 compares two fields, which only a filter can do.'];
        yield 'a comparison of two fields' => ['rule', $conditions('[' . $good . ',{"source":"general","field":"file_size","operator":"gt","compare_to":{"source":"general","field":"file_size"}}]'), 'its conditions cannot be read. Condition row 2 compares two fields, which only a filter can do.'];
        yield 'a policy' => ['policy', '{bad', 'its settings cannot be read.'];
    }

    /** A file with nothing readable says why nothing was added. */
    public function testAFileOfOnlyUnreadableRulesImportsNothing(): void
    {
        [, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        $import = $transfer->import($this->file(['tag_definitions' => [['id' => 1, 'kind' => 'rule', 'name' => 'Broken', 'config_json' => '{bad']]]));

        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame(0, $import->getValue());
        self::assertSame('Nothing was imported. The rule "Broken" was left out, because its conditions cannot be read.', $import->getMessage());
    }

    public function testAConnectionsOwnScheduleArrivesOffUnlessTheCallerKeepsTheSwitches(): void
    {
        $settings = $this->file(['tag_sync_connections' => [
            self::settingsRow('sonarr_main', 'sonarr', ['sync_kind' => 'automatic', 'schedule_kind' => 'own', 'interval_minutes' => 90]),
            self::settingsRow('radarr_main', 'radarr', ['sync_kind' => 'automatic']),
        ]]);
        $enabled = 'SELECT system_key, enabled FROM schedules';

        [$target, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        $off = new TitleTagImportSwitchedOff();
        $import = $transfer->import($settings, switchedOff: $off);
        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame([[['title-tag-sync:30', 0]], [30 => 'Sonarr Main']], [$this->rows($target, $enabled), $off->ownSchedules()]);

        [$target, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        $import = $transfer->import($settings, true, $off);
        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame([[['title-tag-sync:30', 1]], []], [$this->rows($target, $enabled), $off->ownSchedules()]);
    }

    /** A rule is work, so it arrives off, and nothing of it waits for a run. A policy protects files. */
    public function testARuleArrivesOffUnlessTheCallerKeepsTheSwitches(): void
    {
        $file = $this->file([
            'tags' => [self::tagRow(1, 'fresh', 'Fresh')],
            'tag_definitions' => [
                ['id' => 1, 'kind' => 'rule', 'name' => 'On', 'enabled' => 1, 'config_json' => self::RULE_CONFIG],
                ['id' => 2, 'kind' => 'rule', 'name' => 'Off', 'enabled' => 0, 'config_json' => self::RULE_CONFIG],
                ['id' => 3, 'kind' => 'policy', 'name' => 'Guard', 'enabled' => 1, 'config_json' => '{"policy_type":"block_mutation"}'],
                ['id' => 4, 'kind' => 'policy', 'name' => 'Idle', 'enabled' => 0, 'config_json' => '{"policy_type":"block_mutation"}'],
            ],
            'tag_definition_tags' => [['definition_id' => 1, 'tag_id' => 1], ['definition_id' => 2, 'tag_id' => 1]],
            'tag_mappings' => [self::linkRow('radarr_main', 'radarr', '91', 'first', 1)],
        ]);
        $enabled = 'SELECT name, enabled FROM tag_definitions ORDER BY id';

        [$target, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        $off = new TitleTagImportSwitchedOff();
        $import = $transfer->import($file, switchedOff: $off);
        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame([['On', 0], ['Off', 0], ['Guard', 1], ['Idle', 0]], $this->rows($target, $enabled));
        self::assertSame(['On'], array_values($off->rules()));
        self::assertSame(1, $this->scalar($target, 'SELECT enabled FROM tag_mappings'));
        self::assertSame(0, $this->scalar($target, 'SELECT COUNT(*) FROM tag_definition_titles'));

        // The second import finds each rule here.
        $again = $transfer->import($file, switchedOff: $off);
        self::assertTrue($again->isSuccess(), $again->getMessage());
        self::assertSame([], $off->rules());

        [$target, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        $import = $transfer->import($file, true, $off);
        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame([['On', 1], ['Off', 0], ['Guard', 1], ['Idle', 0]], $this->rows($target, $enabled));
        self::assertSame([], $off->rules());
        $queued = "SELECT d.name, q.kind, q.media_title_id FROM tag_definition_titles q JOIN tag_definitions d ON d.id = q.definition_id";
        self::assertSame([['On', 'queued', null]], $this->rows($target, $queued), 'The rule that arrives on waits for a run over every title.');

        // A rule already here keeps its own switch and queue.
        self::assertTrue($target->exec('DELETE FROM tag_definition_titles'));
        self::assertTrue($transfer->import($file, true)->isSuccess());
        self::assertSame([], $this->rows($target, $queued));
    }

    /**
     * A file written before a Starter Rules upgrade brings an unchanged copy of an earlier form of a
     * starter, and the copy arrives in the starter's present form, because this installation has
     * already upgraded its own copies and no later start upgrades it. A rule a person changed
     * arrives as the file holds it.
     */
    public function testAnUnchangedCopyOfAnEarlierStarterArrivesInThePresentForm(): void
    {
        [$first] = RetiredStarterRuleForms::forms()['no-english-subtitles'];
        $conditions = TitleTagRuleService::normalizeConditions($first['conditions']);
        $conditions[0]['values'] = ['fr'];
        $changed = ['conditions' => $conditions] + self::formConfig($first);
        $file = $this->file([
            'tags' => [self::tagRow(1, 'needs-subs', 'Needs Subs')],
            'tag_definitions' => [
                ['id' => 1, 'kind' => 'rule', 'name' => 'No English Subtitles', 'enabled' => 1, 'config_json' => Json::encodeValue(self::formConfig($first))],
                ['id' => 2, 'kind' => 'rule', 'name' => 'No French Subtitles', 'enabled' => 0, 'config_json' => Json::encodeValue($changed)],
            ],
            'tag_definition_tags' => [['definition_id' => 1, 'tag_id' => 1], ['definition_id' => 2, 'tag_id' => 1]],
        ]);
        [$target, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        self::assertTrue($target->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('" . StarterRuleCopyUpgrade::SETTING_KEY . "', '" . StarterRuleCopyUpgrade::VERSION . "')"));

        $import = $transfer->import($file);

        self::assertTrue($import->isSuccess(), $import->getMessage());
        $starter = $this->starter('no-english-subtitles');
        $present = Json::decodeArrayOrEmpty(Cast::toString($target->querySingle("SELECT config_json FROM tag_definitions WHERE name = 'No English Subtitles'")));
        self::assertSame(
            [$starter['assignment_mode'], $starter['file_match_mode'], TitleTagFileScope::normalize($starter['file_extensions']), TitleTagRuleService::normalizeConditions($starter['conditions']), $starter['description']],
            [$present['assignment_mode'] ?? null, $present['file_match_mode'] ?? null, $present['file_extensions'] ?? null, $present['conditions'] ?? null, $present['description'] ?? null],
        );
        self::assertSame(Json::encodeValue($changed), $target->querySingle("SELECT config_json FROM tag_definitions WHERE name = 'No French Subtitles'"));
        self::assertSame([['No English Subtitles', 0], ['No French Subtitles', 0]], $this->rows($target, 'SELECT name, enabled FROM tag_definitions ORDER BY id'));
    }

    /**
     * An export says how far its installation upgraded its copies, so a rule in it that reads as a
     * form retired by then is one a person changed, and it arrives as the file holds it.
     */
    public function testAFileFromAnUpgradedInstallationKeepsARuleThatReadsAsAnOlderForm(): void
    {
        [$db, $source] = $this->installation(self::SOURCE_CONNECTIONS);
        self::assertTrue($db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('" . StarterRuleCopyUpgrade::SETTING_KEY . "', '1')"));
        [$first] = RetiredStarterRuleForms::forms()['no-english-subtitles'];
        self::assertTrue($db->exec("INSERT INTO tag_definitions (id, kind, name, name_normalized, enabled, config_json, stats_json, created_at, updated_at)
            VALUES (1, 'rule', 'No English Subtitles', 'no english subtitles', 0, '" . SQLite3::escapeString(Cast::toString(Json::encodeValue(self::formConfig($first)))) . "', '{}', '" . self::NOW . "', '" . self::NOW . "')"));
        $export = $source->export();
        self::assertTrue($export->isSuccess(), $export->getMessage());
        self::assertSame(1, $export->getValue()['starter_copies_version'] ?? null);

        [$target, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        $import = $transfer->import($export->getValue());

        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame(Json::encodeValue(self::formConfig($first)), $target->querySingle('SELECT config_json FROM tag_definitions'));
    }

    /**
     * A retired form's settings as a rule saved then stored them.
     *
     * @param array{description: string, assignment_mode: string, file_match_mode: string, file_extensions?: string, conditions: list<array<string, mixed>>} $form
     * @return array<string, mixed>
     */
    private static function formConfig(array $form): array
    {
        return [
            'assignment_mode' => $form['assignment_mode'],
            'file_match_mode' => $form['file_match_mode'],
            'file_extensions' => TitleTagFileScope::normalize($form['file_extensions'] ?? TitleTagFileScope::EVERY_FILE),
            'conditions' => TitleTagRuleService::normalizeConditions($form['conditions']),
            'description' => $form['description'],
        ];
    }

    /** @return array{name: string, description: string, assignment_mode: string, file_match_mode: string, file_extensions: string, conditions: list<array<string, mixed>>} */
    private function starter(string $id): array
    {
        $config = self::createStub(Config::class);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 4));
        $starter = (new StarterRuleRepository(new IncludedTagSets($config, self::createStub(LoggerInterface::class))))->find($id);
        self::assertTrue($starter->isSuccess(), $starter->getMessage());
        self::assertNotNull($starter->getValue());

        return $starter->getValue();
    }

    /** A refused file wrote nothing, so nothing arrived off. */
    public function testARefusedFileNamesNothingThatArrivedOff(): void
    {
        [$target, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        $off = new TitleTagImportSwitchedOff();
        $import = $transfer->import($this->file([
            'tag_definitions' => [['id' => 1, 'kind' => 'rule', 'name' => 'On', 'enabled' => 1, 'config_json' => self::RULE_CONFIG]],
            'tag_remote_skips' => [['skip_kind' => 'nope']],
        ]), switchedOff: $off);

        self::assertTrue($import->isFailure());
        self::assertSame([0, []], [$this->scalar($target, 'SELECT COUNT(*) FROM tag_definitions'), $off->rules()]);
    }

    /** Conflicting tags and rules preserve local appearance, conditions and membership. */
    public function testConflictingKeysAndLabelsKeepLocalColorsAndRuleTags(): void
    {
        [$db, $transfer] = $this->installation(self::SOURCE_CONNECTIONS);
        $this->seedSource($db);
        $this->execute($db, "UPDATE tags SET color = 'style-red', description = 'Local choice' WHERE id = 1");
        $this->execute($db, "INSERT INTO tag_definitions (id, kind, name, name_normalized, config_json, created_at, updated_at)
            VALUES (7, 'rule', 'Anime', 'anime', '{\"local\":true}', '" . self::NOW . "', '" . self::NOW . "')");
        $this->execute($db, 'INSERT INTO tag_definition_tags (definition_id, tag_id) VALUES (7, 2)');
        $keyConflict = self::tagRow(91, 'dont-encode', 'Different label');
        $keyConflict['color'] = 'style-blue';
        $labelConflict = self::tagRow(92, 'other-key', 'Dont Encode');
        $labelConflict['color'] = 'style-green';

        $import = $transfer->import($this->file([
            'tags' => [$keyConflict, $labelConflict],
            'tag_definitions' => [['id' => 9, 'kind' => 'rule', 'name' => 'ANIME',
                'config_json' => '{"imported":true}', 'enabled' => 0]],
            'tag_definition_tags' => [['definition_id' => 9, 'tag_id' => 91]],
            'tag_mappings' => [self::linkRow('radarr_main', 'radarr', '91', 'first', 91),
                self::linkRow('radarr_main', 'radarr', '92', 'second', 92)],
        ]));

        $expectedTags = [['dont-encode', 'Dont Encode', 'style-red', 'Local choice', 1],
            ['kids', 'Kids', null, '', null], ['netflix', 'Netflix', null, '', 2]];
        self::assertSame(
            [true, 2, $expectedTags, [['Anime', 1, '{"local":true}', 2]], [['91', 1], ['92', 1]]],
            [$import->isSuccess(), $import->getValue(),
                $this->rows($db, 'SELECT tag_key, label, color, description, group_id FROM tags ORDER BY id'),
                $this->rows($db, 'SELECT d.name, d.enabled, d.config_json, t.tag_id FROM tag_definitions d
                    JOIN tag_definition_tags t ON t.definition_id = d.id'),
                $this->rows($db, 'SELECT remote_key, tag_id FROM tag_mappings WHERE connection_id = 4 ORDER BY remote_key')],
        );
    }

    /** A failed final skip write rolls back imported rows and preserves the existing configuration. */
    public function testALateDatabaseFailureRollsBackEveryImportedSection(): void
    {
        [$source, $sourceTransfer] = $this->installation(self::SOURCE_CONNECTIONS);
        $this->seedSource($source);
        $this->seedFormerLinks($source);
        $this->execute($source, "INSERT INTO tag_definitions (id, kind, name, name_normalized, created_at, updated_at)
            VALUES (1, 'rule', 'Anime', 'anime', '" . self::NOW . "', '" . self::NOW . "')");
        $this->execute($source, 'INSERT INTO tag_definition_tags (definition_id, tag_id) VALUES (1, 2)');
        $payload = $sourceTransfer->export()->getValue();
        [$target, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        $this->execute($target, "INSERT INTO tags (tag_key, label, label_normalized, color, created_at, updated_at)
            VALUES ('local', 'Local', 'local', 'style-red', '" . self::NOW . "', '" . self::NOW . "')");
        $before = $transfer->export()->getValue();
        $this->execute($target, "CREATE TRIGGER fail_skip BEFORE INSERT ON tag_remote_skips
            BEGIN SELECT RAISE(ABORT, 'skip write refused'); END");

        $import = $transfer->import($payload);

        $after = $transfer->export()->getValue();
        unset($before['exported_at'], $after['exported_at']);
        self::assertSame([true, ResultSubtype::DatabaseFailure, $before, 0], [$import->isFailure(), $import->getSubtype(), $after,
            $this->scalar($target, "SELECT COUNT(*) FROM schedules WHERE system_key LIKE 'title-tag-sync:%'")]);
    }

    /** A complete round trip preserves configuration and resets installation-specific rule statistics. */
    public function testTheCompleteConfigurationSurvivesExportImportExport(): void
    {
        [$source, $sourceTransfer] = $this->installation(self::SOURCE_CONNECTIONS);
        $this->seedSource($source);
        $this->seedFormerLinks($source);
        $this->execute($source, "UPDATE tags SET color = 'style-teal', icon = NULL, follow_group_color = 1,
            follow_group_icon = 1, show_in_media_panel = 0 WHERE id = 1");
        $this->execute($source, "UPDATE tags SET color = 'style-blue', icon = 'fa-star' WHERE id = 2");
        $this->execute($source, "INSERT INTO tag_definitions (id, kind, name, name_normalized, enabled, config_json,
            stats_json, created_at, updated_at) VALUES
            (1, 'rule', 'Anime', 'anime', 0, '" . self::RULE_CONFIG . "', '{\"runs\":9}', '" . self::NOW . "', '" . self::NOW . "'),
            (2, 'policy', 'Guard', 'guard', 1, '{\"protect\":true}', '{}', '" . self::NOW . "', '" . self::NOW . "')");
        $this->execute($source, 'INSERT INTO tag_definition_tags (definition_id, tag_id) VALUES (1, 2), (2, 1), (2, 3)');
        $payload = $sourceTransfer->export()->getValue();
        [, $targetTransfer] = $this->installation(self::SOURCE_CONNECTIONS);

        $import = $targetTransfer->import($payload);

        $actual = $targetTransfer->export()->getValue();
        unset($payload['exported_at'], $actual['exported_at']);
        foreach (['tags', 'tag_groups', 'tag_definitions'] as $section) {
            $normalized = [];
            foreach ([self::section($payload, $section), self::section($actual, $section)] as $side => $rows) {
                foreach ($rows as $index => $row) {
                    unset($row['updated_at']);
                    if ($section === 'tag_groups') {
                        unset($row['created_at']);
                    }
                    if ($section === 'tag_definitions') {
                        $row['stats_json'] = '{}';
                    }
                    $rows[$index] = $row;
                }
                $normalized[$side] = $rows;
            }
            $payload[$section] = $normalized[0];
            $actual[$section] = $normalized[1];
        }
        self::assertSame([true, 15, $payload, ['{}', '{}']], [$import->isSuccess(), $import->getValue(), $actual,
            array_column(self::section($targetTransfer->export()->getValue(), 'tag_definitions'), 'stats_json')]);
    }

    /** Imported names and nullable appearance fields discard surrounding whitespace. */
    public function testImportedValuesKeepNormalizedNamesAndAppearance(): void
    {
        [$db, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        $tag = self::tagRow(1, ' padded ', ' Éclair ');
        $tag['label_normalized'] = '';
        $tag['description'] = 'Imported description';
        $tag['color'] = ' #12AB34 ';
        $tag['icon'] = ' fa-star ';
        $tag['is_archived'] = 1;
        $tag['archive_kind'] = 'remote_deleted';
        $tag['archive_connection_key'] = ' sonarr_main ';
        $tag['archive_connection_type'] = ' SONARR ';
        $definition = ['id' => 1, 'kind' => 'rule', 'name' => ' Éclair rule ', 'name_normalized' => '', 'enabled' => 0, 'config_json' => self::RULE_CONFIG];
        $link = self::linkRow(' sonarr_anime ', ' SONARR ', ' 9 ', ' Imported remote ', 1);
        $link['direction'] = ' OUTBOUND ';
        $link['enabled'] = 0;
        $import = $transfer->import($this->file([
            'tags' => [$tag],
            'tag_definitions' => [$definition],
            'tag_mappings' => [$link],
        ]));

        self::assertTrue($import->isSuccess(), $import->getMessage());
        self::assertSame(3, $import->getValue());
        self::assertSame(
            [['padded', 'Éclair', 'éclair', 'Imported description', '#12AB34', 'fa-star', 'remote_deleted', 30]],
            $this->rows($db, 'SELECT tag_key, label, label_normalized, description, color, icon, archive_kind, archive_connection_id FROM tags'),
        );
        self::assertSame(
            [['Éclair rule', 'éclair rule', 0, self::RULE_CONFIG]],
            $this->rows($db, 'SELECT name, name_normalized, enabled, config_json FROM tag_definitions'),
        );
        self::assertSame(
            [[20, '9', 'Imported remote', 'outbound', 0]],
            $this->rows($db, 'SELECT connection_id, remote_key, remote_name, direction, enabled FROM tag_mappings'),
        );
    }

    /** A tag color becomes CSS, so an imported one the picker does not offer is left out. */
    #[DataProvider('importedColors')]
    public function testAnImportedTagKeepsOnlyAColorThePickerOffers(string $color, ?string $stored): void
    {
        [$db, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        $tag = self::tagRow(1, 'tag', 'Display');
        $tag['color'] = $color;

        $result = $transfer->import($this->file(['tags' => [$tag]]));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([[$stored]], $this->rows($db, 'SELECT color FROM tags'));
    }

    /** @return array<string, array{string, ?string}> */
    public static function importedColors(): array
    {
        return [
            'a palette color'         => ['style-violet', 'style-violet'],
            'a hex'                   => ['#7c3aed', '#7c3aed'],
            'a CSS name'              => ['aquamarine', 'aquamarine'],
            'a hex with declarations' => ['#fff;position:fixed;inset:0', null],
            'a name with declarations' => ['style-violet);position:fixed', null],
            'a function'              => ['url(//elsewhere.example/x)', null],
        ];
    }

    /** Supplied normalized names remain portable rather than being recomputed from labels. */
    public function testExplicitNormalizedNamesKeepTheirTrimmedValues(): void
    {
        [$db, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        $tag = self::tagRow(1, 'tag', 'Display');
        $tag['label_normalized'] = ' stored label ';
        $definition = ['id' => 1, 'kind' => 'policy', 'name' => 'Display policy', 'name_normalized' => ' stored policy '];
        $result = $transfer->import($this->file(['tags' => [$tag], 'tag_definitions' => [$definition]]));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([['stored label']], $this->rows($db, 'SELECT label_normalized FROM tags'));
        self::assertSame([['stored policy']], $this->rows($db, 'SELECT name_normalized FROM tag_definitions'));
    }

    /** @return iterable<string, array{string, string, mixed}> */
    public static function invalidImportRows(): iterable
    {
        yield 'tag key' => ['tags', 'tag_key', ''];
        yield 'tag label' => ['tags', 'label', ''];
        yield 'definition kind' => ['tag_definitions', 'kind', 'unknown'];
        yield 'definition name' => ['tag_definitions', 'name', ''];
        yield 'link direction' => ['tag_mappings', 'direction', 'sideways'];
        yield 'link key' => ['tag_mappings', 'remote_key', ''];
        yield 'link connection' => ['tag_mappings', 'connection_key', ''];
        yield 'former name' => ['tag_former_links', 'remote_name', ''];
        yield 'skip reason' => ['tag_remote_skips', 'skip_kind', 'unknown'];
        yield 'skip key' => ['tag_remote_skips', 'remote_key', ''];
    }

    /** An invalid row refuses the file and rolls back an earlier valid tag. */
    #[DataProvider('invalidImportRows')]
    public function testInvalidRowsRollBackEarlierSections(string $section, string $field, mixed $value): void
    {
        [$db, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        $rows = [
            'tags' => self::tagRow(2, 'invalid', 'Invalid'),
            'tag_definitions' => ['id' => 1, 'kind' => 'rule', 'name' => 'Rule'],
            'tag_mappings' => self::linkRow('sonarr_main', 'sonarr', '9', 'Remote', 1),
            'tag_former_links' => ['connection_key' => 'sonarr_main', 'connection_type' => 'sonarr', 'tag_id' => 1, 'remote_name' => 'Former'],
            'tag_remote_skips' => ['connection_key' => 'sonarr_main', 'connection_type' => 'sonarr', 'remote_key' => '9', 'skip_kind' => 'skipped'],
        ];
        $row = $rows[$section];
        $row[$field] = $value;
        $payload = $this->file(['tags' => [self::tagRow(1, 'valid', 'Valid')]]);
        $payload[$section] = $section === 'tags' ? [self::tagRow(1, 'valid', 'Valid'), $row] : [$row];

        $result = $transfer->import($payload);

        self::assertSame([true, ResultSubtype::InvalidArgumentFailure], [$result->isFailure(), $result->getSubtype()]);
        self::assertSame(0, $this->scalar($db, 'SELECT COUNT(*) FROM tags'));
        self::assertSame(0, $this->scalar($db, 'SELECT COUNT(*) FROM tag_mappings'));
    }

    /** An existing definition or an unrelated junction does not stop later rows from importing. */
    public function testExistingDefinitionsAndUnresolvedJunctionsDoNotStopLaterRows(): void
    {
        [$db, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        $this->execute($db, "INSERT INTO tag_definitions (id, kind, name, name_normalized, created_at, updated_at)
            VALUES (8, 'rule', 'Existing', 'existing', '2026-01-01', '2026-01-01')");
        $result = $transfer->import($this->file([
            'tags' => [self::tagRow(1, 'fresh', 'Fresh')],
            'tag_definitions' => [
                ['id' => 1, 'kind' => 'rule', 'name' => 'Existing'],
                ['id' => 2, 'kind' => 'policy', 'name' => 'New policy'],
            ],
            'tag_definition_tags' => [
                ['definition_id' => 1, 'tag_id' => 1],
                ['definition_id' => 2, 'tag_id' => 999],
                ['definition_id' => 2, 'tag_id' => 1],
            ],
        ]));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(2, $result->getValue());
        self::assertSame([['New policy', 'Fresh']], $this->rows($db, 'SELECT d.name, t.label FROM tag_definition_tags dt
            JOIN tag_definitions d ON d.id = dt.definition_id JOIN tags t ON t.id = dt.tag_id'));
    }

    /** Unavailable connections and existing links leave later valid rows eligible for import. */
    public function testSkippedRowsDoNotStopLaterLinksSettingsOrSkips(): void
    {
        [$db, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        $this->execute($db, "UPDATE connections SET deleted_at = '2026-10-01' WHERE id = 10");
        $first = $transfer->import($this->file([
            'tags' => [self::tagRow(1, 'fresh', 'Fresh')],
            'tag_mappings' => [self::linkRow('sonarr_main', 'sonarr', '1', 'Existing', 1)],
            'tag_sync_connections' => [self::settingsRow('sonarr_main', 'sonarr', ['sync_kind' => 'automatic'])],
        ]));
        self::assertTrue($first->isSuccess(), $first->getMessage());
        $result = $transfer->import($this->file([
            'tags' => [self::tagRow(1, 'fresh', 'Fresh')],
            'tag_mappings' => [
                self::linkRow('radarr_main', 'radarr', '3', 'Deleted', 1),
                self::linkRow('sonarr_main', 'sonarr', '1', 'Existing', 1),
                self::linkRow('sonarr_anime', 'sonarr', '2', 'Later', 1),
            ],
            'tag_sync_connections' => [
                self::settingsRow('sonarr_main', 'sonarr', ['sync_kind' => 'off']),
                self::settingsRow('sonarr_anime', 'sonarr', ['sync_kind' => 'automatic']),
            ],
            'tag_remote_skips' => [
                ['connection_key' => 'missing', 'connection_type' => 'sonarr', 'remote_key' => '4', 'skip_kind' => 'skipped'],
                ['connection_key' => 'sonarr_main', 'connection_type' => 'sonarr', 'remote_key' => '1', 'skip_kind' => 'skipped'],
                ['connection_key' => ' sonarr_anime ', 'connection_type' => ' SONARR ', 'remote_key' => ' 5 ', 'skip_kind' => 'skipped'],
            ],
        ]));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(3, $result->getValue());
        self::assertSame([[20, '2'], [30, '1']], $this->rows($db, 'SELECT connection_id, remote_key FROM tag_mappings ORDER BY connection_id'));
        self::assertSame([[20, 'automatic'], [30, 'automatic']], $this->rows($db, 'SELECT connection_id, sync_kind FROM tag_sync_connections ORDER BY connection_id'));
        self::assertSame([[20, '5']], $this->rows($db, 'SELECT connection_id, remote_key FROM tag_remote_skips'));
    }

    /** Disabled connections retain portable settings and their schedule intervals. */
    public function testDisabledConnectionSettingsExportAndImport(): void
    {
        [$db, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        $result = $transfer->import($this->file(['tag_sync_connections' => [
            self::settingsRow('sonarr_anime', 'sonarr', ['schedule_kind' => 'own', 'interval_minutes' => 45]),
        ]]));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $export = $transfer->export();
        self::assertTrue($export->isSuccess(), $export->getMessage());
        $rows = self::section($export->getValue(), 'tag_sync_connections');
        self::assertSame([['sonarr_anime', 45]], array_map(static fn(array $row): array => [$row['connection_key'], $row['interval_minutes']], $rows));
        self::assertArrayNotHasKey('connection_id', $rows[0]);
        self::assertSame(0, $this->scalar($db, 'SELECT enabled FROM connections WHERE id = 20'));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function filterValues(): iterable
    {
        yield 'whitespace' => ['   ', true];
        yield 'empty list' => [' [] ', true];
        yield 'empty object' => ['{}', true];
        yield 'scalar' => ['true', false];
        yield 'broken JSON' => ['[', false];
    }

    /** Group filters accept empty values and refuse malformed or scalar JSON. */
    #[DataProvider('filterValues')]
    public function testGroupFilterImportPinsEmptyAndInvalidJson(string $filters, bool $accepted): void
    {
        [$db, $transfer] = $this->installation(self::TARGET_CONNECTIONS);
        $result = $transfer->import($this->file(['tag_groups' => [
            ['id' => 1, 'name' => ' Group ', 'join_filters_json' => $filters],
        ]]));
        self::assertSame($accepted, $result->isSuccess(), $result->getMessage());
        if (!$accepted) {
            self::assertSame(ResultSubtype::InvalidArgumentFailure, $result->getSubtype());
            self::assertSame([], $this->rows($db, 'SELECT name FROM tag_groups'));
            return;
        }
        self::assertSame([['Group', '[]']], $this->rows($db, 'SELECT name, join_filters_json FROM tag_groups'));
    }

    /** @return array{0: SqliteConnection, 1: TitleTagConfigurationTransfer} */
    private function installation(string $connections): array
    {
        $db = new SqliteConnection(':memory:');
        (new \App\Core\Database\SqliteConnectionFactory())->configure($db, self::createStub(\App\Core\Logging\LoggerInterface::class));
        $this->databases[] = $db;
        self::assertTrue($db->exec('PRAGMA foreign_keys = ON'));
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);
        $mainDatabase->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($mainDatabase, new SchemaDdlOperations($mainDatabase, $logger)))->create();
        self::assertTrue($db->exec(
            'INSERT INTO connections (id, config_key, name, type, enabled) VALUES ' . $connections,
        ));

        $transaction = new MediaWriteTransaction($mainDatabase, $logger, $factory);
        $owedPushes = new TitleTagOwedPushRepository($mainDatabase, $logger, $factory);
        $integrationService = new TitleTagIntegrationService(
            $mainDatabase,
            $logger,
            $factory,
            $transaction,
            $owedPushes,
            RemoteTagPushFixture::registry(),
        );
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturnMap([['schedules.minimum_interval_minutes', 15]]);
        $config->method('getAppDir')->willReturn(dirname(__DIR__, 4));

        return [$db, TitleTagConfigurationTransferFixture::create(
            $mainDatabase,
            $logger,
            $factory,
            $transaction,
            $integrationService,
            $config,
        )];
    }

    /**
     * Two Sonarr instances whose tag 5 means different tags, a Plex label, two groups, saved
     * settings for Sonarr Main, and a skip on Sonarr Anime.
     */
    public function testTagAndImportVisibilitySurviveConfigurationTransfer(): void
    {
        [$source, $sourceTransfer] = $this->installation(self::SOURCE_CONNECTIONS);
        $this->seedSource($source);
        self::assertTrue($source->exec('UPDATE tags SET show_in_media_panel = 0 WHERE id = 2'));
        self::assertTrue($source->exec('UPDATE tag_sync_connections SET show_in_media_panel = 0 WHERE connection_id = 1'));
        $export = $sourceTransfer->export();
        self::assertTrue($export->isSuccess(), $export->getMessage());

        [$target, $targetTransfer] = $this->installation(self::TARGET_CONNECTIONS);
        $imported = $targetTransfer->import($export->getValue());
        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(0, $this->scalar($target, "SELECT show_in_media_panel FROM tags WHERE tag_key = 'kids'"));
        self::assertSame(1, $this->scalar($target, "SELECT show_in_media_panel FROM tags WHERE tag_key = 'netflix'"));
        self::assertSame(1, $this->scalar($target, 'SELECT COUNT(*) FROM tag_sync_connections WHERE show_in_media_panel = 0'));
    }

    public function testOlderExportsWithoutVisibilityImportTagsAsShown(): void
    {
        [$source, $sourceTransfer] = $this->installation(self::SOURCE_CONNECTIONS);
        $this->seedSource($source);
        $payload = $sourceTransfer->export()->getValue();
        foreach (['tags', 'tag_sync_connections'] as $section) {
            $rows = self::section($payload, $section);
            foreach ($rows as &$row) {
                unset($row['show_in_media_panel']);
            }
            unset($row);
            $payload[$section] = $rows;
        }

        [$target, $targetTransfer] = $this->installation(self::TARGET_CONNECTIONS);
        $imported = $targetTransfer->import($payload);
        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(0, $this->scalar($target, 'SELECT COUNT(*) FROM tags WHERE show_in_media_panel = 0'));
        self::assertSame(0, $this->scalar($target, 'SELECT COUNT(*) FROM tag_sync_connections WHERE show_in_media_panel = 0'));
    }

    /** Seeds tags, groups, links, and sync settings for transfer tests. */
    private function seedSource(SqliteConnection $db): void
    {
        $now = self::NOW;
        self::assertTrue($db->exec(
            "INSERT INTO tag_groups (id, name, name_normalized, color, sort_order, join_filters_json, created_at, updated_at)
             VALUES (1, 'Release groups', 'release groups', 'style-teal', 0,
                     '[{\"field\":\"name\",\"operator\":\"starts_with\",\"value\":\"-\"}]', '{$now}', '{$now}'),
                    (2, 'Streaming', 'streaming', NULL, 1, '[]', '{$now}', '{$now}')",
        ));
        self::assertTrue($db->exec(
            "INSERT INTO tags (id, tag_key, label, label_normalized, description, group_id, created_at, updated_at)
             VALUES (1, 'dont-encode', 'Dont Encode', 'dont encode', '', 1, '{$now}', '{$now}'),
                    (2, 'kids', 'Kids', 'kids', '', NULL, '{$now}', '{$now}'),
                    (3, 'netflix', 'Netflix', 'netflix', '', 2, '{$now}', '{$now}')",
        ));
        self::assertTrue($db->exec(
            "INSERT INTO mediamanager_tags (remote_tag_id, service, name, connection_id)
             VALUES (5, 'sonarr', 'dont-encode', 1), (5, 'sonarr', 'kids', 2)",
        ));
        self::assertTrue($db->exec(
            "INSERT INTO tag_mappings (id, connection_id, remote_key, remote_name, direction, tag_id, enabled,
                                       created_at, updated_at)
             VALUES (1, 1, '5', 'dont-encode', 'inbound', 1, 1, '{$now}', '{$now}'),
                    (2, 2, '5', 'kids', 'bidirectional', 2, 1, '{$now}', '{$now}'),
                    (3, 3, 'Netflix', 'Netflix', 'inbound', 3, 1, '{$now}', '{$now}')",
        ));
        self::assertTrue($db->exec(
            "INSERT INTO tag_sync_connections
                (connection_id, sync_kind, direction_kind, schedule_kind, scope_kind, filters_json,
                 clean_separators, smart_case, keep_short_upper, random_colors, random_icons, link_same_names,
                 remote_delete_kind, last_run_at, last_error, created_at, updated_at)
             VALUES (1, 'automatic', 'pull', 'own', 'except',
                     '[{\"field\":\"name\",\"operator\":\"is\",\"value\":\"kids\"}]',
                     1, 1, 1, 0, 0, 1, 'archive', '{$now}', 'Sonarr timed out', '{$now}', '{$now}')",
        ));
        self::assertTrue($db->exec(
            "INSERT INTO schedules (schedule_name, kind, system_key, task_key, options_json, interval_value,
                                    interval_unit, next_due_at)
             VALUES ('Sync Title Tags: Sonarr Main', 'system', 'title-tag-sync:1', '" . TaskKeys::of(SyncTitleTagsSystemTask::class) . "',
                     '{\"connection_ids\":[1]}', 90, 'minutes', '{$now}')",
        ));
        self::assertTrue($db->exec(
            "INSERT INTO tag_remote_skips (connection_id, remote_key, skip_kind, created_at)
             VALUES (2, '9', 'unlinked', '{$now}')",
        ));
    }

    /**
     * Former links of both Sonarr instances and of Plex: Sonarr Anime's `waiting-for-subs`
     * was joined by hand to the tag Sonarr Main links as `dont-encode`.
     */
    private function seedFormerLinks(SqliteConnection $db): void
    {
        $now = self::NOW;
        self::assertTrue($db->exec(
            "INSERT INTO tag_former_links (connection_id, remote_name, tag_id, created_at)
             VALUES (1, 'dont_encode', 1, '{$now}'), (2, 'waiting-for-subs', 1, '{$now}'),
                    (3, 'Kids Shows', 2, '{$now}')",
        ));
    }

    /**
     * A version 5 file with every section empty except those given.
     *
     * @param array<string, list<array<string, mixed>>> $sections
     * @return array<string, mixed>
     */
    private function file(array $sections): array
    {
        return $sections + [
            'version' => TitleTagConfigurationTransfer::FORMAT_VERSION,
            'tags' => [],
            'tag_groups' => [],
            'tag_definitions' => [],
            'tag_definition_tags' => [],
            'tag_mappings' => [],
            'tag_former_links' => [],
            'tag_sync_connections' => [],
            'tag_remote_skips' => [],
        ];
    }

    /** @return array<string, mixed> */
    private static function tagRow(int $id, string $key, string $label): array
    {
        return ['id' => $id, 'tag_key' => $key, 'label' => $label, 'label_normalized' => mb_strtolower($label),
            'description' => '', 'color' => null, 'icon' => null, 'sort_order' => 0, 'is_archived' => 0,
            'group_id' => null];
    }

    /** @return array<string, mixed> */
    private static function linkRow(string $key, string $type, string $remoteKey, string $remoteName, int $tagId): array
    {
        return ['connection_key' => $key, 'connection_type' => $type, 'remote_key' => $remoteKey,
            'remote_name' => $remoteName, 'direction' => 'inbound', 'tag_id' => $tagId, 'enabled' => 1,
            'created_at' => self::NOW];
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function settingsRow(string $key, string $type, array $overrides): array
    {
        return $overrides + [
            'connection_key' => $key, 'connection_type' => $type, 'sync_kind' => 'review',
            'direction_kind' => 'pull', 'schedule_kind' => 'with_app', 'interval_minutes' => 360,
            'scope_kind' => 'all', 'filters_json' => '[]', 'clean_separators' => 0, 'smart_case' => 0,
            'keep_short_upper' => 0, 'random_colors' => 0, 'random_icons' => 0, 'link_same_names' => 1,
            'remote_delete_kind' => 'archive',
        ];
    }

    /**
     * One exported section, checked to be a list of rows.
     *
     * @param array<string, mixed> $payload
     * @return list<array<string, mixed>>
     */
    private static function section(array $payload, string $name): array
    {
        $rows = $payload[$name] ?? null;
        self::assertIsArray($rows);
        self::assertTrue(array_is_list($rows));
        $out = [];
        foreach ($rows as $row) {
            self::assertIsArray($row);
            /** @var array<string, mixed> $row */
            $out[] = $row;
        }

        return $out;
    }

    /** @return list<list<mixed>> */
    private function rows(SqliteConnection $db, string $sql): array
    {
        $result = $db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = array_values($row);
        }

        return $rows;
    }

    /** Stops a fixture setup when its statement fails. */
    private function execute(SqliteConnection $db, string $sql): void
    {
        if (!$db->exec($sql)) {
            self::fail($db->lastErrorMsg());
        }
    }

    private function scalar(SqliteConnection $db, string $sql): int
    {
        return Cast::toInt($db->querySingle($sql));
    }
}
