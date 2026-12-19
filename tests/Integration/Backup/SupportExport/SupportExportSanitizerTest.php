<?php

declare(strict_types=1);

namespace Tests\Integration\Backup\SupportExport;

use App\Backup\SupportExport\SupportExportSanitizer;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Net\AddressRedactor;
use App\Core\Notices\NoticeKind;
use App\Web\Security\LoopbackRelayHealthCheck;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The redaction contract for a database copy that leaves the user's machine.
 *
 * Two halves, and the second is the one that matters in a year:
 *
 * 1. Functional. A database with known secrets in it comes back with none of them,
 * and with everything diagnostic still intact.
 * 2. Coverage. Every column in the real schema whose name looks like a secret is
 * either redacted or explicitly declared not to be one. A sanitizer is only ever
 * wrong by omission, and the omission arrives later, in someone else's migration, as
 * a column nobody thought to tell this class about. {@see testEverySecretLookingColumnIsAccountedFor}
 * is what makes that a failing build rather than a leaked credential.
 */
final class SupportExportSanitizerTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * Columns whose NAME matches the secret pattern but which hold no secret, each with
     * the reason it is safe to ship. Adding to this list is a deliberate act; the guard
     * test fails until a newly-matched column appears either here or in the sanitizer.
     *
     * @var array<string, string>
     */
    private const array NOT_SECRETS = [
        // The connection's id in config.json ("sonarr", "plex-main"). A name, not a key.
        'connections.config_key' => 'A config.json identifier, not a credential.',
        // A per-process nonce (bin2hex(random_bytes(16)), new on every start) that the
        // leader election compares against itself to answer "do I still hold the lease?".
        // It authenticates nothing and is regenerated the moment the process restarts;
        // which process holds the background lease is exactly what you want to see when
        // the background runner is not firing.
        'process_leases.instance_token' => 'A per-process leader-election nonce, not a credential.',
        // The same shape, one table over: TempPathProvider's per-process token, recorded
        // beside a temp file so a log can say which worker made it. It is
        // bin2hex(random_bytes(...)) generated at process start, authenticates nothing,
        // and is worthless the moment the process exits, and it is exactly the column you
        // want to read when two workers are fighting over one file.
        'temp_files.process_token' => 'A per-process scratch-space nonce, not a credential.',
        // A notification sender's claim on a delivery: bin2hex(random_bytes(16)) made when
        // the sender starts, compared only against itself so a lapsed claim cannot overwrite
        // a newer one. It authenticates nothing, and which sender held a row is what a stuck
        // delivery needs read.
        'notification_deliveries.claim_token' => 'A per-process sender nonce, not a credential.',
        // A trigger's reference to the API token it accepts. The id points at an
        // `api_tokens` row, whose token the export rewrites, and is no token itself.
        'triggers.token_id' => 'A row id of api_tokens, not a credential.',
        // The change journal's mark of which database it belongs to: lower(hex(randomblob(16)))
        // made with the journal and again by each restore, which a kept Folder view compares
        // against the copy it keeps, so it authenticates nothing.
        'media_change_marks.token' => 'A random mark of the change journal, not a credential.',
        'cache_folder_views.journal_token' => 'The change journal mark a kept Folder view was built under, not a credential.',
        'cache_flat_orders.journal_token' => 'The change journal mark a kept Flat view order was built under, not a credential.',
        'cache_query_sets.journal_token' => 'The change journal mark a shared Media table set was built under, not a credential.',
        // The FTS5 shadow tables use `key`/`value`-shaped storage internally.
        'fts5_search_entries_config.k' => 'FTS5 internal.',
        'fts5_search_people_config.k'  => 'FTS5 internal.',
        'fts5_search_titles_config.k'  => 'FTS5 internal.',
    ];

    /** Column names that make a column worth a second look. */
    private const string SECRET_PATTERN = '/(token|api_?key|password|secret|credential)/i';

    /**
     * The guard. Walks the real schema and insists that every secret-looking column is
     * either rewritten by the sanitizer, emptied with its table, or named in
     * {@see self::NOT_SECRETS} with a reason.
     */
    public function testEverySecretLookingColumnIsAccountedFor(): void
    {
        $db = $this->freshSchema();

        self::assertSame(
            [],
            $this->unaccountedColumns($db, ''),
            'A column in the library database looks like a secret and the support export does not handle it.',
        );
    }

    /**
     * The same guard over runtime.db, which the export also ships.
     *
     * Only the notification sender's claim nonce matches today. Task log lines are captured after `UrlRedactor` and
     * `CommandRedactor` have run, so they carry no credentials, and `events.message` is
     * the same kind of diagnostic prose as `job_logs` (not a credential column), but
     * "nothing matches today" is exactly the state a future column changes silently.
     * The sanitizer already runs against this file for the same reason.
     */
    public function testEverySecretLookingColumnInTheRuntimeDatabaseIsAccountedFor(): void
    {
        $library = $this->createMainDatabase($this->tempDir());
        $db = $library->getDb();
        (new CurrentSchema($library, new SchemaDdlOperations($library, self::createStub(LoggerInterface::class))))->create();

        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), dirname($library->getDatabasePath()));
        self::assertTrue($runtime->ensureAttached($db)->isSuccess());

        // Prove the walk has something to walk: an ATTACH that quietly did nothing would
        // make this test pass by inspecting an empty schema.
        self::assertContains('job_logs', $this->tableNames($db, 'runtime'));
        self::assertContains('events', $this->tableNames($db, 'runtime'));

        self::assertSame(
            [],
            $this->unaccountedColumns($db, 'runtime'),
            'A column in the runtime database looks like a secret and the support export does not handle it.',
        );
    }

    /**
     * `events.message` is diagnostic text, same as `job_logs` content. The sanitizer
     * enumerates credential tables, not message columns. A walk of runtime.db must
     * leave event messages intact.
     */
    public function testEventsMessageSurvivesSanitizationLikeJobLogs(): void
    {
        $dir = $this->tempDir();
        $path = $dir . '/runtime-copy.db';
        $db = new SqliteConnection($path);
        $db->exec(
            'CREATE TABLE events (
                id INTEGER PRIMARY KEY,
                created_at TEXT NOT NULL,
                level TEXT NOT NULL,
                category TEXT,
                origin TEXT,
                subtype TEXT,
                message TEXT NOT NULL,
                source_tag TEXT NOT NULL,
                pid INTEGER NOT NULL,
                job_id INTEGER
            )',
        );
        $db->exec(
            'CREATE TABLE job_logs (job_id INTEGER PRIMARY KEY, content TEXT NOT NULL)',
        );
        $db->exec("INSERT INTO events (created_at, level, message, source_tag, pid)
                   VALUES ('2026-08-26 12:00:00.000', 'info', 'Scan complete. scanned=4', 'web', 1)");
        $db->exec("INSERT INTO job_logs (job_id, content) VALUES (1, 'Task started.')");
        $db->close();

        $result = (new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()))->apply($path);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        $reopened = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        self::assertSame('Scan complete. scanned=4', $reopened->querySingle('SELECT message FROM events'));
        self::assertSame('Task started.', $reopened->querySingle('SELECT content FROM job_logs'));
        $reopened->close();
    }

    /** A runtime copy loses every metadata provider login token and keeps its task logs. */
    public function testARuntimeCopyLosesItsMetadataProviderTokens(): void
    {
        $path = $this->tempDir() . '/runtime-copy.db';
        $db = new SqliteConnection($path);
        $db->exec(
            'CREATE TABLE metadataprovider_tokens (
                service TEXT NOT NULL, key_hash TEXT NOT NULL, token TEXT NOT NULL,
                issued_at TEXT NOT NULL, expires_at TEXT NOT NULL, PRIMARY KEY (service, key_hash)
            ) WITHOUT ROWID',
        );
        $db->exec('CREATE TABLE job_logs (job_id INTEGER PRIMARY KEY, content TEXT NOT NULL)');
        $db->exec("INSERT INTO metadataprovider_tokens VALUES ('thetvdb', 'hash', 'secret-token', '2026-11-14', '2026-12-14')");
        $db->exec("INSERT INTO job_logs (job_id, content) VALUES (1, 'Task started.')");
        $db->close();

        $result = (new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()))->apply($path);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        $reopened = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        self::assertSame(0, $reopened->querySingle('SELECT COUNT(*) FROM metadataprovider_tokens'));
        self::assertSame('Task started.', $reopened->querySingle('SELECT content FROM job_logs'));
        $reopened->close();
    }

    /** A runtime copy loses the address each trigger last accepted a call from and keeps what it refused. */
    public function testARuntimeCopyLosesTheAddressesOfTriggerCalls(): void
    {
        $path = $this->tempDir() . '/runtime-triggers.db';
        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE trigger_refusals (trigger_id INTEGER PRIMARY KEY, reason TEXT, accepted_address TEXT)');
        $db->exec("INSERT INTO trigger_refusals VALUES (7, 'The request carried no API token.', '203.0.113.9')");
        $db->close();

        $result = (new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()))->apply($path);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        $reopened = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        self::assertNull($reopened->querySingle('SELECT accepted_address FROM trigger_refusals'));
        self::assertSame('The request carried no API token.', $reopened->querySingle('SELECT reason FROM trigger_refusals'));
        $reopened->close();
        self::assertStringNotContainsString('203.0.113.9', (string) file_get_contents($path));
    }

    /**
     * Settings are the blind spot a column walk cannot cover.
     *
     * Every `app_settings` value lives in one column named `setting_value`, so a key
     * called `something.webhook_secret` would ship its value with no column name for the
     * guard above to match on. {@see \App\Config\SettingsRegistry} declares every key, so
     * the key names are what get walked here.
     */
    public function testNoRegisteredSettingKeyLooksLikeASecret(): void
    {
        $allowed = self::notSecretSettings();

        $matched = [];
        foreach (SettingsRegistry::definitions() as $key => $definition) {
            if ($definition['store'] !== SettingsRegistry::STORE_DB) {
                // A config.json key never enters the database, so it cannot leave in one.
                continue;
            }
            if (preg_match(self::SECRET_PATTERN, $key) === 1 && !array_key_exists($key, $allowed)) {
                $matched[] = $key;
            }
        }

        self::assertSame(
            [],
            $matched,
            "These settings are stored in app_settings and their names look like secrets, so\n"
            . "their VALUES would ride along in a support export. Either move the key to the\n"
            . "config.json store, or list it in this test's NOT_SECRET_SETTINGS with the reason:\n  "
            . implode("\n  ", $matched),
        );
    }

    /**
     * Registered setting keys whose NAME matches the secret pattern but whose value is
     * not a credential, each with the reason it is safe to ship.
     *
     * Empty today, and a method rather than a constant so the declared type is the
     * contract: an empty `const` narrows to `array{}`, which makes the lookup above read
     * as dead code to static analysis rather than as the extension point it is. Adding an
     * entry here is a deliberate act, exactly like {@see self::NOT_SECRETS}.
     *
     * @return array<string, string>
     */
    private static function notSecretSettings(): array
    {
        return [];
    }

    /**
     * Secret-looking columns in `$schema` that the sanitizer does not handle.
     *
     * @param string $schema `''` for the main database, or an attached schema name.
     * @return list<string>
     */
    private function unaccountedColumns(SqliteConnection $db, string $schema): array
    {
        $redacted = SupportExportSanitizer::redactedColumns();
        $purged = SupportExportSanitizer::purgedTables();

        $unaccounted = [];
        foreach ($this->tableNames($db, $schema) as $table) {
            if (in_array($table, $purged, true)) {
                continue;
            }
            foreach ($this->columnNames($db, $table, $schema) as $column) {
                if (preg_match(self::SECRET_PATTERN, $column) !== 1) {
                    continue;
                }
                $qualified = $table . '.' . $column;
                if (in_array($qualified, $redacted, true) || isset(self::NOT_SECRETS[$qualified])) {
                    continue;
                }
                $unaccounted[] = $qualified;
            }
        }

        return $unaccounted;
    }

    /** The text a person reads names every table the export clears, and nothing else. */
    public function testTheRemovedNamesCoverEveryTableTheExportClears(): void
    {
        // Its messages are rewritten rather than cleared.
        $cleared = [...SupportExportSanitizer::redactedTables(), ...SupportExportSanitizer::purgedTables(), 'events'];
        $named = array_keys(SupportExportSanitizer::REMOVED_NAMES);
        sort($cleared);
        sort($named);

        self::assertSame($cleared, $named);
    }

    /** Every table the sanitizer names must exist in one of the two databases, or a redaction is silently a no-op. */
    public function testEveryRedactedTableExistsInTheSchema(): void
    {
        $library = $this->createMainDatabase($this->tempDir());
        $db = $library->getDb();
        (new CurrentSchema($library, new SchemaDdlOperations($library, self::createStub(LoggerInterface::class))))->create();
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), dirname($library->getDatabasePath()));
        self::assertTrue($runtime->ensureAttached($db)->isSuccess());
        $tables = [...$this->tableNames($db), ...$this->tableNames($db, 'runtime')];

        foreach ([...SupportExportSanitizer::redactedTables(), ...SupportExportSanitizer::purgedTables()] as $table) {
            self::assertContains($table, $tables, 'The sanitizer names a table the schema does not have: ' . $table);
        }
    }

    public function testItRemovesEveryCredentialAndKeepsTheDiagnosticData(): void
    {
        $path = $this->seededDatabase();

        $result = (new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()))->apply($path);

        self::assertTrue($result->isSuccess(), $result->getMessage());

        $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);

        // Gone.
        self::assertSame('', $db->querySingle("SELECT api_key FROM connections WHERE config_key = 'sonarr'"));
        self::assertSame('', $db->querySingle('SELECT password_hash FROM users'));
        self::assertNull($db->querySingle('SELECT config_json FROM system_backups'));
        self::assertNull($db->querySingle('SELECT config_settings_json FROM system_backups'));
        self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM login_attempts'));
        self::assertSame(
            0,
            $db->querySingle("SELECT COUNT(*) FROM api_tokens WHERE token LIKE 'secret-%'"),
        );

        // Still there. An export nobody can debug with is not worth shipping.
        self::assertSame(2, $db->querySingle('SELECT COUNT(*) FROM connections'));
        self::assertSame('Sonarr Main', $db->querySingle("SELECT name FROM connections WHERE config_key = 'sonarr'"));
        self::assertSame('192.168.1.10', $db->querySingle("SELECT address FROM connections WHERE config_key = 'sonarr'"));
        self::assertSame('admin', $db->querySingle('SELECT username FROM users'));
        self::assertSame(2, $db->querySingle('SELECT COUNT(*) FROM api_tokens'));
        self::assertSame('Bazarr', $db->querySingle("SELECT label FROM api_tokens WHERE label = 'Bazarr'"));
        self::assertSame(1, $db->querySingle('SELECT COUNT(*) FROM system_backups'));

        $db->close();
    }

    /** A public host names its owner, so the copy shows the connection's name in its place. */
    public function testAPublicConnectionHostBecomesTheConnectionName(): void
    {
        $path = $this->seededDatabase();
        $db = new SqliteConnection($path);
        $db->exec(
            "INSERT INTO connections (config_key, name, type, address, port, web_url, api_key, properties_json)
             VALUES ('radarr', 'Radarr', 'radarr', 'media.owner-family.net', 7878,
                     'https://media.owner-family.net:7878', 'radarr-key-abcdef',
                     '{\"uri\":\"https://203-0-113-9.0123456789abcdef0123456789abcdef.plex.direct:32400\"}')",
        );
        $db->close();

        $result = (new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()))->apply($path);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        self::assertSame('[Radarr]', $db->querySingle("SELECT address FROM connections WHERE config_key = 'radarr'"));
        self::assertSame('https://[Radarr]:7878', $db->querySingle("SELECT web_url FROM connections WHERE config_key = 'radarr'"));
        self::assertSame(
            '{"uri":"https://203-*-*-9.[id].plex.direct:32400"}',
            $db->querySingle("SELECT properties_json FROM connections WHERE config_key = 'radarr'"),
        );
        self::assertSame('192.168.1.10', $db->querySingle("SELECT address FROM connections WHERE config_key = 'sonarr'"));
        $db->close();
    }

    /**
     * A password a person wrote into a connection's address leaves the copy, from the connection's own
     * columns whatever its length and from every other text that repeats it, while the address keeps
     * its user name and its host's stand-in so it still reads as the connection's address.
     */
    public function testAPasswordInAConnectionsAddressLeavesTheCopy(): void
    {
        $path = $this->seededDatabase();
        $db = new SqliteConnection($path);
        $db->exec(
            "INSERT INTO connections (config_key, name, type, address, port, web_url, api_key, properties_json)
             VALUES ('radarr', 'Radarr', 'radarr', '192.168.1.12', 7878,
                     'http://admin:stand-in-web-pass1@192.168.1.12:7878/', '',
                     '{\"uri\":\"https://owner:pw7@192.168.1.12:32400\"}')",
        );
        $db->exec("INSERT INTO jobs (task_key, status, error_message) VALUES ('scan', 'failed', 'Radarr said: user admin with stand-in-web-pass1 was refused.')");
        $db->close();

        $result = (new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()))->apply($path);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        self::assertSame('http://admin:[redacted]@192.168.1.12:7878/', $db->querySingle("SELECT web_url FROM connections WHERE config_key = 'radarr'"));
        self::assertSame('{"uri":"https://owner:[redacted]@192.168.1.12:32400"}', $db->querySingle("SELECT properties_json FROM connections WHERE config_key = 'radarr'"));
        self::assertSame('Radarr said: user admin with [redacted] was refused.', $db->querySingle("SELECT error_message FROM jobs WHERE task_key = 'scan'"));
        $db->close();
        $bytes = (string) file_get_contents($path);
        self::assertStringNotContainsString('stand-in-web-pass1', $bytes);
        self::assertStringNotContainsString('owner:pw7@', $bytes);
    }

    /**
     * The token column is NOT NULL UNIQUE, so blanking every row would collide on the
     * second one and abort the statement. Leaving live tokens in a file the user is
     * about to send someone. The replacement has to stay unique per row.
     */
    public function testEveryApiTokenIsReplacedWithADistinctPlaceholder(): void
    {
        $path = $this->seededDatabase();

        self::assertTrue((new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()))->apply($path)->isSuccess());

        $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        self::assertSame(2, $db->querySingle('SELECT COUNT(DISTINCT token) FROM api_tokens'));
        self::assertSame(0, $db->querySingle("SELECT COUNT(*) FROM api_tokens WHERE token LIKE 'secret-%'"));
        $db->close();
    }

    /**
     * A database whose tokens already read `redacted-<id>`, as a copy made for checking has them,
     * holds them as stored secrets, and the pass that replaces stored secrets in text then turned
     * every rewritten token into one placeholder, so the second row broke the column's UNIQUE
     * constraint and the whole export failed. The rewritten tokens keep their distinct values, and
     * a message that repeats a token still loses it.
     */
    public function testTokensThatAlreadyReadRedactedLeaveTheExportFinishing(): void
    {
        $dir = $this->tempDir();
        $library = $this->createMainDatabase($dir);
        $db = $library->getDb();
        (new CurrentSchema($library, new SchemaDdlOperations($library, self::createStub(LoggerInterface::class))))->create();
        $db->exec("INSERT INTO api_tokens (id, label, token) VALUES (1, 'Bazarr', 'redacted-1'), (2, 'Scripts', 'redacted-2')");
        $db->exec("INSERT INTO script_tasks (file_name, probe_error) VALUES ('notify.sh', 'The call with redacted-2 was refused.')");
        self::assertSame(1, $db->querySingle('SELECT COUNT(*) FROM script_tasks'));
        $db->close();
        $path = $dir . '/' . MainDatabase::DEFAULT_FILE_NAME;

        $result = (new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()))->apply($path);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        self::assertSame('redacted-1', $db->querySingle('SELECT token FROM api_tokens WHERE id = 1'));
        self::assertSame('redacted-2', $db->querySingle('SELECT token FROM api_tokens WHERE id = 2'));
        self::assertSame('The call with [redacted] was refused.', $db->querySingle('SELECT probe_error FROM script_tasks'));
        $db->close();
    }

    /**
     * Two stored secrets alike, a token that starts another token and the same value kept as a
     * second token's start and repeated in a message, leave no part of either in the export, because
     * the longer value is replaced whole before the shorter one could cut it in two.
     */
    public function testTwoTokensAlikeLeaveNoPartOfEitherInTheFile(): void
    {
        $dir = $this->tempDir();
        $library = $this->createMainDatabase($dir);
        $db = $library->getDb();
        (new CurrentSchema($library, new SchemaDdlOperations($library, self::createStub(LoggerInterface::class))))->create();
        $short = 'tok9f3a1c77d2e4';
        $long = $short . 'b58e0aa1';
        $db->exec("INSERT INTO api_tokens (id, label, token) VALUES (1, 'Short', '{$short}'), (2, 'Long', '{$long}')");
        $db->exec("INSERT INTO script_tasks (file_name, probe_error) VALUES ('a.sh', 'Refused {$long} and then {$short}; also {$short}{$short}.')");
        $db->close();
        $path = $dir . '/' . MainDatabase::DEFAULT_FILE_NAME;

        $result = (new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()))->apply($path);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        self::assertSame(['redacted-1', 'redacted-2'], [$db->querySingle('SELECT token FROM api_tokens WHERE id = 1'), $db->querySingle('SELECT token FROM api_tokens WHERE id = 2')]);
        self::assertSame('Refused [redacted] and then [redacted]; also [redacted][redacted].', $db->querySingle('SELECT probe_error FROM script_tasks'));
        $db->close();
        $raw = (string) file_get_contents($path);
        self::assertStringNotContainsString($short, $raw, 'No part of the shorter token stays in the file.');
        self::assertStringNotContainsString('b58e0aa1', $raw, 'No tail of the longer token stays in the file.');
    }

    /**
     * Clearing a value does not necessarily overwrite the bytes that held it: a large one
     * lives in overflow pages, and NULLing it frees those pages with the content intact.
     * `PRAGMA secure_delete=ON` is what makes SQLite zero them instead.
     *
     * This is the assertion that fails when someone decides that PRAGMA is a stray line
     * and deletes it. Verified by removing it and watching this test, and only this test,
     * go red. Without a realistically-sized config snapshot in the fixture ({@see
     * seededDatabase()}) it would not: every other secret here is short enough to be
     * overwritten in place, so the whole file would come back clean either way and the
     * test would pass against a sanitizer that leaks.
     */
    public function testTheRawFileNoLongerContainsTheSecrets(): void
    {
        $path = $this->seededDatabase();

        self::assertTrue((new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()))->apply($path)->isSuccess());

        $bytes = (string) file_get_contents($path);
        foreach (['sonarr-api-key-abcdef', 'plex-token-123456', 'secret-token-one', 'secret-token-two', '$2y$10$fakehashvalue'] as $secret) {
            self::assertStringNotContainsString($secret, $bytes, 'A redacted secret survives in the file: ' . $secret);
        }
    }

    /**
     * The counters are the export's own account of what it redacted, and they are what a
     * reader checks before mailing the file. Both were unheld: `$redacted++`/`$purged++`
     * could be decrements, both could start at ±1, and each `continue` past an absent table
     * could be a `break`, which would stop the sweep at the first table an older schema
     * lacks and leave every later table's secrets in the file, while still reporting success.
     *
     * Asserted per table count, over a file that HAS every table, so a break cannot pass.
     */
    public function testTheCountsReportOneRedactionPerTableAndOnePurgePerEmptiedTable(): void
    {
        $path = $this->tempDir() . '/full.db';
        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, api_key TEXT)');
        $db->exec('CREATE TABLE api_tokens (id INTEGER PRIMARY KEY, token TEXT NOT NULL UNIQUE)');
        $db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, password_hash TEXT)');
        $db->exec('CREATE TABLE system_backups (id INTEGER PRIMARY KEY, config_json TEXT, config_settings_json TEXT)');
        $db->exec('CREATE TABLE login_attempts (id INTEGER PRIMARY KEY, ip TEXT)');
        $db->close();

        $result = (new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()))->apply($path);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            ['redacted_tables' => 4, 'purged_tables' => 1],
            $result->getValue(),
            'one per table present, and the two families counted apart',
        );
    }

    /**
     * A break rather than a continue: the LAST redacted table has to be reached even when
     * an earlier one is absent. `system_backups` is the sleeper. Every backup row embeds a
     * config.json snapshot carrying every api_key. So it is the one that must not be
     * skipped because a schema predating `api_tokens` stopped the sweep.
     */
    public function testATableAbsentFromAnOlderSchemaDoesNotStopTheTablesBehindIt(): void
    {
        $path = $this->tempDir() . '/older-mixed.db';
        $db = new SqliteConnection($path);
        // No `api_tokens` and no `users`: an older schema, with the two families' last
        // members present on either side of the gap.
        $db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, api_key TEXT)');
        $db->exec('CREATE TABLE system_backups (id INTEGER PRIMARY KEY, config_json TEXT, config_settings_json TEXT)');
        $db->exec('CREATE TABLE login_attempts (id INTEGER PRIMARY KEY, ip TEXT)');
        $db->exec("INSERT INTO connections (api_key) VALUES ('sonarr-api-key-abcdef')");
        $db->exec("INSERT INTO system_backups (config_json, config_settings_json) VALUES ('mercure_publisher_jwt_key=secret', '{\"api_key\":\"secret\"}')");
        $db->exec("INSERT INTO login_attempts (ip) VALUES ('203.0.113.9')");
        $db->close();

        $result = (new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()))->apply($path);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['redacted_tables' => 2, 'purged_tables' => 1], $result->getValue());

        $reopened = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        self::assertSame('', $reopened->querySingle('SELECT api_key FROM connections'));
        self::assertNull($reopened->querySingle('SELECT config_json FROM system_backups'), 'the backup snapshot must be cleared');
        self::assertNull($reopened->querySingle('SELECT config_settings_json FROM system_backups'));
        self::assertSame(0, $reopened->querySingle('SELECT COUNT(*) FROM login_attempts'));
        $reopened->close();
    }

    /** A file with none of the tables reports honest zeros rather than a count of what it hoped for. */
    public function testAFileWithNoneOfTheTablesReportsZeros(): void
    {
        $path = $this->tempDir() . '/unrelated.db';
        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE something_else (id INTEGER PRIMARY KEY)');
        $db->close();

        $result = (new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()))->apply($path);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['redacted_tables' => 0, 'purged_tables' => 0], $result->getValue());
    }

    /**
     * Every sidecar is swept, not only the journal.
     *
     * `journal_mode=DELETE` removes its own journal on a clean close, but the file this
     * runs against arrives from `VACUUM INTO` and may sit beside a `-wal` left by an
     * earlier mode, and a `-wal` is a copy of pages that were about to change, i.e. the
     * unredacted ones. Shipping it beside the database is shipping the secrets back.
     *
     * All three suffixes are planted here, so dropping any one of them from the sweep list
     * fails rather than passing on the two that remain.
     */
    public function testEverySidecarBesideTheCopyIsRemoved(): void
    {
        $path = $this->tempDir() . '/with-sidecars.db';
        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, api_key TEXT)');
        $db->close();

        foreach (['-wal', '-shm', '-journal'] as $suffix) {
            file_put_contents($path . $suffix, 'pages holding what the redaction was about to overwrite');
        }

        $result = (new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()))->apply($path);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        foreach (['-wal', '-shm', '-journal'] as $suffix) {
            self::assertFileDoesNotExist($path . $suffix, $suffix . ' was left beside the export');
        }
        self::assertFileExists($path, 'the export itself must survive the sweep');
    }

    /** A copy whose schema predates a table must still export, not refuse. */
    public function testAnAbsentTableIsSkippedRatherThanFailing(): void
    {
        $dir = $this->tempDir();
        $path = $dir . '/older.db';
        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT, api_key TEXT)');
        $db->exec("INSERT INTO connections (config_key, api_key) VALUES ('sonarr', 'sonarr-api-key-abcdef')");
        $db->close();

        $result = (new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()))->apply($path);

        self::assertTrue($result->isSuccess(), $result->getMessage());

        $reopened = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        self::assertSame('', $reopened->querySingle('SELECT api_key FROM connections'));
        $reopened->close();
    }

    /**
     * A file that cannot be redacted must fail AND release its handle.
     *
     * The caller deletes the working file on this path, and that file is an unsanitized
     * copy of the live database. On Windows an unlink against a still-open handle fails,
     * so a sanitizer that returned without closing would leave every credential sitting in
     * the directory whose whole promise is that its contents are safe to send.
     */
    public function testAnUnusableCopyFailsAndIsStillDeletable(): void
    {
        $dir = $this->tempDir();
        $path = $dir . '/not-a-database.db';
        file_put_contents($path, str_repeat('not sqlite at all', 100));

        $result = (new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()))->apply($path);

        self::assertTrue($result->isFailure(), 'A file that is not a database must not report a usable export.');
        self::assertTrue(@unlink($path), 'The sanitizer is still holding the file open after failing.');
    }

    public function testDefaultSanitizationKeepsDiagnosticTextAndExplicitRedactionRemovesItsCredentials(): void
    {
        $path = $this->tempDir() . '/diagnostic-text.db';
        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE diagnostic_text (message TEXT)');
        $text = 'Authorization: Bearer diagnostic-secret';
        $db->exec("INSERT INTO diagnostic_text VALUES ('Authorization: Bearer diagnostic-secret')");
        $db->close();
        $sanitizer = new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor());

        self::assertTrue($sanitizer->apply($path)->isSuccess());
        $copy = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        self::assertSame($text, $copy->querySingle('SELECT message FROM diagnostic_text'));
        $copy->close();
        self::assertTrue($sanitizer->apply($path, redactFreeText: true)->isSuccess());
        $copy = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        self::assertSame('Authorization: Bearer [redacted]', $copy->querySingle('SELECT message FROM diagnostic_text'));
        $copy->close();
    }

    public function testAMissingFileIsAFailure(): void
    {
        $result = (new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()))
            ->apply($this->tempDir() . '/not-here.db');

        self::assertTrue($result->isFailure());
    }

    /** A real schema, on disk, ready to be walked. */
    private function freshSchema(): SqliteConnection
    {
        $library = $this->createMainDatabase($this->tempDir());
        $db = $library->getDb();
        (new CurrentSchema($library, new SchemaDdlOperations($library, self::createStub(LoggerInterface::class))))->create();

        return $db;
    }

    /** The same schema, with a known secret in every column the sanitizer claims to cover. */
    private function seededDatabase(): string
    {
        $dir = $this->tempDir();
        $library = $this->createMainDatabase($dir);
        $db = $library->getDb();
        (new CurrentSchema($library, new SchemaDdlOperations($library, self::createStub(LoggerInterface::class))))->create();

        $db->exec(
            "INSERT INTO connections (config_key, name, type, address, api_key)
             VALUES ('sonarr', 'Sonarr Main', 'sonarr', '192.168.1.10', 'sonarr-api-key-abcdef'),
                    ('plex', 'Plex', 'plex', '192.168.1.11', 'plex-token-123456')",
        );
        $db->exec("INSERT INTO api_tokens (label, token) VALUES ('Bazarr', 'secret-token-one'), ('Scripts', 'secret-token-two')");
        $db->exec("INSERT INTO users (username, password_hash) VALUES ('admin', '\$2y\$10\$fakehashvalue')");
        // Sized like a real config.json snapshot, not a token one. That is not cosmetic:
        // a short value is rewritten inside its own page when it is NULLed, so a small
        // fixture cannot tell a sanitizer that VACUUMs from one that does not. A snapshot
        // past the ~4 KB page size spills into overflow pages, and NULLing it FREES those
        // pages rather than overwriting them. The key stays legible in the file until a
        // VACUUM rewrites it. Measured: with the padding below and no closing VACUUM, the
        // api_key is still findable in the raw bytes.
        $snapshot = '{"connections":{"sonarr":{"api_key":"sonarr-api-key-abcdef"}},"padding":"'
            . str_repeat('x', 20000) . '"}';
        $insert = $db->prepare(
            'INSERT INTO system_backups (backup_name, backup_path, config_json, config_settings_json)
             VALUES (:name, :path, :ini, :settings)',
        );
        self::assertNotFalse($insert);
        $insert->bindValue(':name', 'backup_1', SQLITE3_TEXT);
        $insert->bindValue(':path', '/backups/backup_1.db', SQLITE3_TEXT);
        $insert->bindValue(':ini', $snapshot, SQLITE3_TEXT);
        $insert->bindValue(':settings', '{"some":"setting"}', SQLITE3_TEXT);
        self::assertNotFalse($insert->execute());
        $db->exec("INSERT INTO login_attempts (ip, username, attempted_at) VALUES ('203.0.113.9', 'admin', '2026-08-24 10:00:00')");
        // A seed that silently did not land makes the assertion about it vacuously true,
        // so prove the rows exist before the sanitizer is the reason they do not.
        self::assertSame(1, $db->querySingle('SELECT COUNT(*) FROM login_attempts'));
        self::assertSame(2, $db->querySingle('SELECT COUNT(*) FROM api_tokens'));
        self::assertSame(1, $db->querySingle('SELECT COUNT(*) FROM users'));
        self::assertSame(1, $db->querySingle('SELECT COUNT(*) FROM system_backups'));

        // The file has to be closed before the sanitizer opens it: this is a copy in the
        // real flow, never a live connection shared with the app.
        $db->close();

        return $dir . '/' . MainDatabase::DEFAULT_FILE_NAME;
    }

    /**
     * @param string $schema `''` for the main database, or an attached schema name.
     * @return list<string>
     */
    private function tableNames(SqliteConnection $db, string $schema = ''): array
    {
        $qualifier = $schema === '' ? '' : '"' . $schema . '".';
        $names = [];
        $result = $db->query("SELECT name FROM {$qualifier}sqlite_master WHERE type = 'table' ORDER BY name");
        self::assertNotFalse($result);
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $name = $row['name'] ?? null;
            if (is_string($name) && $name !== '' && !str_starts_with($name, 'sqlite_')) {
                $names[] = $name;
            }
        }
        $result->finalize();

        return $names;
    }

    /**
     * @param string $schema `''` for the main database, or an attached schema name.
     * @return list<string>
     */
    private function columnNames(SqliteConnection $db, string $table, string $schema = ''): array
    {
        $qualifier = $schema === '' ? '' : '"' . $schema . '".';
        $columns = [];
        $result = $db->query('PRAGMA ' . $qualifier . 'table_info("' . $table . '")');
        if ($result === false) {
            return $columns;
        }
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $name = $row['name'] ?? null;
            if (is_string($name) && $name !== '') {
                $columns[] = $name;
            }
        }
        $result->finalize();

        return $columns;
    }

    private function createMainDatabase(string $dir): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }

    private function tempDir(): string
    {
        return $this->createTemporaryDirectory('support-export');
    }


    /** Columns that can hold an address the app met, by name. */
    private const string ADDRESS_PATTERN = '/(error|failure|message|reason|log_line|address|host|(^|_)ip$|^url$|_url$|^source$|fingerprint)/i';

    /**
     * Columns of the library database the pattern matches that hold no address of a visitor or
     * of this install, each with the reason.
     *
     * @var array<string, string>
     */
    private const array NOT_ADDRESSES = [
        'jobs.deadline_reason'                     => 'A sentence of fixed words and a duration.',
        'jobs.failure_cause'                       => 'An enum value.',
        'jobs.message_is_failure_count'            => 'A 0 or a 1.',
        'jobs.review_source'                       => 'An enum value.',
        'media_files.deleted_reason'               => 'An enum value.',
        'media_file_trash_entries.deleted_reason'  => 'An enum value.',
        'media_file_trash_entries.trashed_reason'  => 'An enum value.',
        'media_file_releases.source'               => 'A release source such as WEB.',
        'media_title_tags.reason'                  => 'Why a tag rule matched, written by a person.',
        'media_title_folder_choices.reason'        => 'An enum value.',
        'tag_definition_titles.reason'             => 'Why a title is left out, written by a person.',
        'staged_output_rejections.review_reason'    => 'A sentence of fixed words.',
        'staged_outputs.review_reason'             => 'A sentence of fixed words.',
        'people.photo_url'                         => 'A photo a public service hosts.',
        'metadataprovider_trailers.url'            => 'A video a public site hosts, as TheTVDB names it.',
        'metadataprovider_inspirations.url'        => 'A page a public site hosts, as TheTVDB names it.',
        'nfo_titles.address_ids_json'              => 'Provider ids read from the addresses in a file.',
        'triggers.source'                          => 'The kind of caller.',
        'schedules.off_reason'                     => 'A sentence of fixed words and the name of a preset.',
        'triggers.off_reason'                      => 'A sentence of fixed words and the name of a preset.',
        'connection_data_clears.reason_kind'       => 'An enum value.',
        'media_new_subtitles.reason_kind'          => 'An enum value.',
        'metadataprovider_episode_orders.failures' => 'A count.',
        'cache_episode_order_group_marks.source'   => 'The name of a table.',
        'scan_owed_work_items.reason'              => 'An enum value.',
        'scan_owed_work_items.source'              => 'A connection key or a connection ID.',
        'scan_owed_folders.source'                 => 'The kind of caller, such as watch or manual.',
        'connections.address'                      => 'Renamed with the connection.',
        'connections.web_url'                      => 'Renamed with the connection.',
        'connections.base_url'                     => 'A path with no host.',
    ];

    /** A message or a host column added to the library database is redacted, or named here with a reason. */
    public function testEveryAddressLookingColumnIsAccountedFor(): void
    {
        $db = $this->freshSchema();
        $handled = SupportExportSanitizer::addressColumns();
        $found = 0;
        $unaccounted = [];
        foreach ($this->tableNames($db) as $table) {
            if (str_starts_with($table, 'fts5_') || in_array($table, SupportExportSanitizer::purgedTables(), true)) {
                continue;
            }
            foreach ($this->columnNames($db, $table) as $column) {
                if (preg_match(self::ADDRESS_PATTERN, $column) !== 1) {
                    continue;
                }
                $found++;
                $qualified = $table . '.' . $column;
                if (!in_array($qualified, $handled, true) && !isset(self::NOT_ADDRESSES[$qualified])) {
                    $unaccounted[] = $qualified;
                }
            }
        }

        self::assertGreaterThan(15, $found);
        self::assertSame([], $unaccounted, 'A column looks as if it can hold an address, and the support export does not handle it.');
    }

    /** Every column the sanitizer redacts is in one of the two databases. */
    public function testEveryAddressColumnExistsInTheSchema(): void
    {
        $library = $this->createMainDatabase($this->tempDir());
        $db = $library->getDb();
        (new CurrentSchema($library, new SchemaDdlOperations($library, self::createStub(LoggerInterface::class))))->create();
        $runtime = new RuntimeDatabase(self::createStub(LoggerInterface::class), dirname($library->getDatabasePath()));
        self::assertTrue($runtime->ensureAttached($db)->isSuccess());
        $columns = [];
        foreach (['', 'runtime'] as $schema) {
            foreach ($this->tableNames($db, $schema) as $table) {
                foreach ($this->columnNames($db, $table, $schema) as $column) {
                    $columns[] = $table . '.' . $column;
                }
            }
        }

        self::assertSame([], array_values(array_diff(SupportExportSanitizer::addressColumns(), $columns)));
        self::assertSame('security.loopback_relay', LoopbackRelayHealthCheck::KEY, 'The key the sanitizer names.');
        self::assertSame('health.security.loopback_relay', NoticeKind::Health->storedKey(LoopbackRelayHealthCheck::KEY));
    }

    /** The messages and hosts of a library copy lose their addresses, and the rest of the row stays. */
    public function testTheMessagesOfALibraryCopyLoseTheirAddresses(): void
    {
        $path = $this->seededDatabase();
        $db = new SqliteConnection($path);
        $db->exec("INSERT INTO jobs (id, task_key, status, error_message, latest_log_line) VALUES
            (1, 'x', 'failed', 'Could not resolve host: media.owner-family.net', 'Reached 203.0.113.9 in 3 s')");
        $db->exec("INSERT INTO notices (notice_key, fingerprint, dismissed_at) VALUES
            ('health.security.loopback_relay', 'media.owner-family.net:8443', '2026-11-25'), ('health.other', 'v1.2.3.beta', '2026-11-25')");
        $db->exec("UPDATE process_leases SET holder_host = 'nas.owner-family.net'");
        $db->close();

        $result = (new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()))->apply($path);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        self::assertSame(['Could not resolve host: [host]', 'Reached 203.*.*.9 in 3 s'], array_values((array) $db->querySingle('SELECT error_message, latest_log_line FROM jobs', true)));
        self::assertSame('[host]:8443', $db->querySingle("SELECT fingerprint FROM notices WHERE notice_key = 'health.security.loopback_relay'"));
        self::assertSame('v1.2.3.beta', $db->querySingle("SELECT fingerprint FROM notices WHERE notice_key = 'health.other'"));
        self::assertSame('[host]', $db->querySingle('SELECT holder_host FROM process_leases LIMIT 1'));
        $db->close();
        self::assertStringNotContainsString('owner-family', (string) file_get_contents($path));
    }

    /** The Events rows of refused calls and failed sign-ins hold stand-ins, the same in every form of the row. */
    public function testARuntimeCopyHoldsNoRefusedCallersAddress(): void
    {
        $path = $this->tempDir() . '/runtime-events.db';
        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE events (id INTEGER PRIMARY KEY, message TEXT, match_key TEXT)');
        $db->exec('CREATE TABLE notification_deliveries (id INTEGER PRIMARY KEY, body_json TEXT)');
        $db->exec('CREATE TABLE scan_mount_points (mount_point TEXT, source TEXT)');
        $db->exec("INSERT INTO events (message, match_key) VALUES
            ('Sign-in failed from 198.51.100.77.', 'Sign-in failed from 198.51.100.77.'),
            ('[ApiAuthGuard] API token refused from 2a02:1234::9a1: 401 unauthorized', '[ApiAuthGuard] API token refused from #: # unauthorized'),
            ('Sign-in locked for 198.51.100.77 after too many failed attempts.', 'x'),
            ('Sign-in failed from 192.168.1.10.', 'y')");
        $db->exec('INSERT INTO notification_deliveries (body_json) VALUES (\'{"text":"Sign-in failed from 2a02:1234::9a1."}\')');
        $db->exec("INSERT INTO scan_mount_points VALUES ('/media', '//nas.owner-family.net/media')");
        $db->close();

        $result = (new SupportExportSanitizer(self::createStub(LoggerInterface::class), new AddressRedactor()))->apply($path, redactFreeText: true);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $db = new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        $rows = $db->query('SELECT message, match_key FROM events ORDER BY id');
        self::assertNotFalse($rows);
        $messages = $db->querySingle('SELECT message FROM events WHERE id = 1');
        self::assertContains($messages, ['Sign-in failed from [address 1].', 'Sign-in failed from [address 2].']);
        [$v4, $v6] = $messages === 'Sign-in failed from [address 1].' ? ['[address 1]', '[address 2]'] : ['[address 2]', '[address 1]'];
        self::assertSame(["Sign-in failed from $v4.", "Sign-in failed from $v4."], $rows->fetchArray(SQLITE3_NUM));
        self::assertSame(["[ApiAuthGuard] API token refused from $v6: 401 unauthorized", '[ApiAuthGuard] API token refused from #: # unauthorized'], $rows->fetchArray(SQLITE3_NUM));
        self::assertSame(["Sign-in locked for $v4 after too many failed attempts.", 'x'], $rows->fetchArray(SQLITE3_NUM));
        self::assertSame(['Sign-in failed from 192.168.1.10.', 'y'], $rows->fetchArray(SQLITE3_NUM));
        self::assertSame('{"text":"Sign-in failed from ' . $v6 . '."}', $db->querySingle('SELECT body_json FROM notification_deliveries'));
        self::assertSame('//[host]/media', $db->querySingle('SELECT source FROM scan_mount_points'));
        $db->close();
        $bytes = (string) file_get_contents($path);
        foreach (['198.51.100.77', '2a02:1234', 'owner-family'] as $address) {
            self::assertStringNotContainsString($address, $bytes);
        }
    }
}
