<?php

declare(strict_types=1);

namespace App\Backup\SupportExport;

use App\Connections\Registry\ConnectionHostLabels;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\AddressRedactor;
use App\Core\Net\AddressStandIns;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;

/**
 * Strips every credential out of a copy of the library database, so the copy can be handed
 * to someone else.
 *
 * This class is only ever pointed at a copy. It issues `UPDATE` and `DELETE` against
 * whatever file it is given, and against the live database that destroys the user's
 * connections, tokens and login. {@see SupportExportService} is the only caller and always
 * hands it a freshly `VACUUM INTO`-ed file.
 *
 * The redaction list is data. {@see self::REDACTIONS} and {@see self::PURGED_TABLES} are
 * the security contract in one readable block, so what is removed is answered by reading
 * fifteen lines rather than by auditing a method.
 * {@see \Tests\Integration\Backup\SupportExport\SupportExportSanitizerTest} walks the real schema
 * and fails the build when a column whose name looks like a secret appears in neither this
 * list nor its allowlist, so a future `webhook_secret` column cannot slip into a shared
 * file unnoticed.
 *
 * Three things are not removed.
 *
 * - Usernames, in `users.username`. Only the hash is dropped. The account name is
 *   diagnostic, appearing in log lines about sign-ins, and is not a credential.
 * - `connections.properties_json`. It holds provider-discovered identifiers, such as a
 *   Plex machine identifier or a media server id. See
 *   {@see \App\Connections\Registry\ConnectionProperty}. It holds no secret, and those values
 *   are what a satellite-sync bug is reasoned about with.
 * - Private addresses, ports and base URL paths. A connection's public host name or address
 *   becomes the connection's name through {@see AddressRedactor}, as it does in the logs, so
 *   the copy still says which connection points where without saying whose server it is. The
 *   public address of a refused caller becomes its stand-in, the same in both files of an export.
 *
 * `secure_delete` is switched on. Clearing a value does not necessarily overwrite the bytes
 * that held it. A large value, such as a `config_json` snapshot of tens of kilobytes, lives
 * in overflow pages, and NULLing it frees those pages with the content intact. The file
 * then reads clean while carrying every key in its slack space, which is worse than doing
 * nothing because it looks safe. With the snapshot NULLed and nothing else done, the
 * api_key inside it is still findable in the raw bytes.
 *
 * `PRAGMA secure_delete = ON` makes SQLite zero the content it frees, which closes that
 * hole for the cost of zeroing a few pages.
 *
 * A closing `VACUUM` closes it too and is the wrong tool here. The file this runs against
 * has just come out of `VACUUM INTO`, so it is compact and there is nothing to reclaim. On
 * a 5.86 GB library the VACUUM recovered 110 KB while rewriting all 5.86 GB and spilling a
 * 993 MB rollback journal. That is roughly three times the database in peak disk, and
 * minutes of it, to save a rounding error. `secure_delete` gets the same guarantee for
 * nothing.
 *
 * `secure_delete` here covers what this pass frees, not what the copy left in a page's
 * unused space. {@see SupportExportService} makes the copy with `secure_delete` on, which
 * leaves that space empty, and the two together are what keep a key out of the file.
 *
 * A second barrier stands behind the lists. Before the lists clear anything, the pass reads the
 * values of the copy's stored secrets into {@see StoredSecrets}: every connection's key, every API
 * token, and every notification target's secrets. It then replaces each of them wherever it stands
 * in any text value of the copy, because a message that repeats a key without the shape of a
 * credential, such as a refusal that quotes a Bazarr key, is found by nothing else.
 */
final class SupportExportSanitizer
{
    /**
     * `table => list of SET clauses`, applied as one `UPDATE <table> SET <clauses>`.
     *
     * `api_tokens.token` is rewritten rather than blanked, because the column is
     * `NOT NULL UNIQUE` and blanking every row collides on the second one and aborts the
     * statement, leaving the remaining tokens intact. Deriving the replacement from the row
     * id keeps it unique, keeps the row countable, and is visibly not a token.
     *
     * @var array<string, list<string>>
     */
    private const array REDACTIONS = [
        // The credential for every Sonarr/Radarr/Lidarr/Plex/Jellyfin/Emby connection.
        'connections'    => ["api_key = ''"],
        // This app's own inbound bearer tokens. They are plaintext by design, and a live
        // credential against the user's installation.
        'api_tokens'     => ["token = 'redacted-' || id"],
        // A notification target's address, headers, tokens and signing secret. A Discord
        // webhook carries its token in the path of the address.
        'notification_targets' => ["secrets_json = '{}'"],
        // The browser login. Argon/bcrypt is not plaintext, but a hash is still an
        // offline-crackable credential and has no diagnostic value whatsoever.
        'users'          => ["password_hash = ''"],
        // The sleeper: every backup row embeds a full config.json snapshot (v50+),
        // which carries every connection api_key and the mercure_* keys. A user who
        // carefully cleared their connections before sharing would still ship these.
        'system_backups' => ['config_json = NULL', 'config_settings_json = NULL'],
        // Personal data: where a trigger last accepted a call from outside the local network.
        'trigger_refusals' => ['accepted_address = NULL'],
    ];

    /**
     * Tables emptied outright, because no row in them is diagnostic. `login_attempts` is
     * personal data, a list of IP addresses that tried to sign in, and runtime.db's
     * `metadataprovider_tokens` holds live login tokens a metadata provider issued.
     *
     * @var list<string>
     */
    private const array PURGED_TABLES = ['login_attempts', 'metadataprovider_tokens'];

    /**
     * Columns of the library database that hold a message the app met, which no log line
     * redacted, each with the rows it is one in. Every text column of runtime.db is redacted
     * instead.
     *
     * @var list<array{string, string, string}> The table, the column, and a WHERE clause.
     */
    private const array MESSAGE_COLUMNS = [
        ['app_settings', 'setting_value', "setting_key = 'updates.state.last_error'"],
        ['jobs', 'error_message', '1'],
        ['jobs', 'latest_log_line', '1'],
        ['jobs', 'progress_stages_json', '1'],
        ['jobs', 'result_snapshot_json', '1'],
        ['scan_owed_work_items', 'detail', "reason = 'media-manager-path'"],
        ['metadataprovider_episode_orders', 'failure', '1'],
        ['metadataprovider_titles', 'failure', '1'],
        ['metadataprovider_titles', 'episodes_failure', '1'],
        ['notices', 'payload_json', '1'],
        ['notification_targets', 'settings_json', '1'],
        ['script_tasks', 'probe_error', '1'],
        ['tag_mapping_titles', 'last_error', '1'],
        ['tag_sync_connections', 'last_error', '1'],
    ];

    /**
     * Columns whose value is a host, each with the rows it is one in. A bare name reads as a
     * host only here, because in a message it can be a file's name.
     *
     * @var list<array{string, string, string}> The table, the column, and a WHERE clause.
     */
    private const array HOST_COLUMNS = [
        ['process_leases', 'holder_host', '1'],
        ['notices', 'fingerprint', "notice_key = 'health.security.loopback_relay'"],
        ['notification_seen_health_issues', 'fingerprint', "issue_key = 'security.loopback_relay'"],
        ['scan_mount_points', 'source', '1'],
    ];

    /**
     * What each redacted, emptied, or masked table takes out of the file, as a person reads it. The
     * settings page and the task's closing line list these.
     *
     * @var array<string, string>
     */
    public const array REMOVED_NAMES = [
        'connections'             => 'connection API keys and public addresses',
        'api_tokens'              => "Tabularr's API tokens",
        'notification_targets'    => 'notification addresses and secrets',
        'users'                   => 'the sign-in password',
        'system_backups'          => 'the settings copies stored with each backup',
        'login_attempts'          => 'the sign-in attempts',
        'trigger_refusals'        => 'the addresses triggers accepted calls from',
        'events'                  => 'the public addresses of refused calls and failed sign-ins',
        'metadataprovider_tokens' => 'metadata provider sign-in tokens',
    ];

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly AddressRedactor $addressRedactor,
        private readonly SqliteRunnerFactory $runnerFactory = new SqliteRunnerFactory(),
    ) {}

    /**
     * Redact `$copyPath` in place.
     *
     * A table named here that the file does not have is skipped rather than failing. The
     * same sanitizer has to work against an older copy whose schema predates a table, and
     * refusing turns an old database into no support export at all. A table that exists and
     * cannot be written is a hard failure, because that is a secret left in the file and
     * the file must not be delivered.
     *
     * @param bool $redactFreeText Every text column, rather than {@see self::MESSAGE_COLUMNS}.
     * @param AddressStandIns|null $standIns One object for all the files of an export.
     * @param StoredSecrets|null $storedSecrets One object for all the files of an export, which this
     *                                          adds the copy's own stored secrets to before it clears them
     * @return Result<array{redacted_tables: int, purged_tables: int}>
     */
    public function apply(string $copyPath, bool $redactFreeText = false, ?AddressStandIns $standIns = null, ?StoredSecrets $storedSecrets = null): Result
    {
        $standIns ??= new AddressStandIns();
        $storedSecrets ??= new StoredSecrets();
        if (!is_file($copyPath)) {
            return Result::fileSystemFailure('No file to sanitize at ' . LogText::path($copyPath) . '.')->withCategory(LogCategory::forClass(self::class));
        }

        $redacted = 0;
        $purged = 0;
        $db = null;

        try {
            $db = new SqliteConnection($copyPath);
            $db->enableExceptions(true);
            // The copy is a private scratch file with one writer, so a rollback journal is
            // all it needs. WAL leaves sidecars to clean up beside a file that is about to
            // be gzipped.
            $db->exec('PRAGMA journal_mode=DELETE');
            // This precedes the writes below, because it governs what happens to pages
            // freed while it is on and the pages this frees hold the secrets. See the class
            // docblock. Without it the export ships its credentials in slack space.
            $db->exec('PRAGMA secure_delete=ON');

            // The values are read before the lists below clear the rows that hold them.
            if (!$storedSecrets->readFrom($db, $this->logger)) {
                $db->close();
                return Result::databaseFailure('Failed to read the stored secrets of the export copy.')
                    ->withCategory(LogCategory::forClass(self::class));
            }

            foreach (self::REDACTIONS as $table => $clauses) {
                if (!$this->tableExists($db, $table)) {
                    $this->logger->debug('Skipping absent table: ' . $table, LogCategory::forClass(self::class));
                    continue;
                }
                // Table and column names here are class constants, never input.
                $db->exec('UPDATE "' . $table . '" SET ' . implode(', ', $clauses));
                $redacted++;
            }

            foreach (self::PURGED_TABLES as $table) {
                if (!$this->tableExists($db, $table)) {
                    $this->logger->debug('Skipping absent table: ' . $table, LogCategory::forClass(self::class));
                    continue;
                }
                $db->exec('DELETE FROM "' . $table . '"');
                $purged++;
            }

            if ($this->tableExists($db, 'connections') && !$this->redactConnectionHosts($db)) {
                $db->close();
                return Result::databaseFailure('Failed to redact connection addresses in the export copy.')
                    ->withCategory(LogCategory::forClass(self::class));
            }

            if (!$this->redactColumns($db, $standIns, $storedSecrets, $redactFreeText)) {
                $db->close();
                return Result::databaseFailure('Failed to redact diagnostic text in the export copy.')
                    ->withCategory(LogCategory::forClass(self::class));
            }

            $db->close();
        } catch (\Throwable $e) {
            // Close before returning. The caller deletes the working file on this path,
            // and that file is an unsanitized copy of the live database. On Windows an open
            // handle makes the unlink fail, which leaves every credential sitting in the
            // one directory whose promise is that its contents are safe to send.
            $db?->close();

            // This is the adapter boundary. `SqliteConnection` throws with exceptions enabled,
            // and a failed redaction is never reported as a usable export.
            return Result::databaseFailure(
                'Failed to sanitize the export copy: ' . $e->getMessage(),
            )->withCategory(LogCategory::forClass(self::class));
        }

        // journal_mode=DELETE removes the journal on a clean close, but a throw above can
        // strand sidecars beside a file we are about to hand to someone.
        foreach (['-wal', '-shm', '-journal'] as $suffix) {
            if (is_file($copyPath . $suffix)) {
                @unlink($copyPath . $suffix);
            }
        }

        return Result::successWithArray([
            'redacted_tables' => $redacted,
            'purged_tables'   => $purged,
        ], 'Redacted ' . CountFormatter::withNoun($redacted, 'table', 'tables') . ', emptied ' . $purged . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Rewrites each connection's public host as the connection's name, the way the logs show it.
     *
     * The names come from the copy's own rows, so the result does not depend on the
     * config.json of the install that builds the export. Only the columns an older copy has
     * are read and written.
     */
    private function redactConnectionHosts(SqliteConnection $db): bool
    {
        $columns = $this->columnsOf($db, 'connections');
        $read = array_values(array_intersect(['name', 'type', 'address', 'port', 'web_url'], $columns));
        $written = array_values(array_intersect(['address', 'web_url', 'properties_json'], $columns));
        if ($written === []) {
            return true;
        }

        /* sql-identifier: column names come from the fixed lists above, filtered by the table's own columns */
        $result = $db->query('SELECT ' . implode(', ', $read) . ' FROM connections');
        if ($result === false) {
            $this->logger->error('Could not read connections to redact: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));
            return false;
        }
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }
        $result->finalize();

        $labels = ConnectionHostLabels::fromDefinitions($rows);
        // A password a person wrote into the address goes first, by its shape, so one shorter than the
        // stored-secret pass replaces leaves too.
        $redact = static fn(mixed $value): mixed => is_string($value) ? AddressRedactor::redactWith(UrlRedactor::redactText($value), $labels) : $value;
        if (!$db->createFunction('support_redact_address', $redact, 1, SQLITE3_DETERMINISTIC)) {
            $this->logger->error('Could not register connection address redaction.', LogCategory::forClass(self::class));
            return false;
        }

        $clauses = array_map(static fn(string $column): string => $column . ' = support_redact_address(' . $column . ')', $written);

        /* sql-identifier: column names come from the fixed lists above, filtered by the table's own columns */
        return $db->exec('UPDATE connections SET ' . implode(', ', $clauses));
    }

    /**
     * Redacts the messages and hosts the copy holds, or every stored text value of a runtime copy, and
     * replaces the stored secrets in every text value of either.
     *
     * The stored secrets are replaced before the shapes are, because a shape can take half of a value
     * and leave the other half where its whole value is no longer found.
     */
    private function redactColumns(SqliteConnection $db, AddressStandIns $standIns, StoredSecrets $storedSecrets, bool $everyText): bool
    {
        $redact = fn(mixed $value): mixed => is_string($value)
            ? $this->addressRedactor->redactForSharing(UrlRedactor::redactText($storedSecrets->redact($value)), $standIns)
            : $value;
        $redactStored = static fn(mixed $value): mixed => is_string($value) ? $storedSecrets->redact($value) : $value;
        $holdsStored = static fn(mixed $value): bool => is_string($value) && $storedSecrets->holds($value);
        $redactHost = static fn(mixed $value): mixed => is_string($value) ? AddressRedactor::redactHost($value) : $value;
        if (!$db->createFunction('support_redact_text', $redact, 1, SQLITE3_DETERMINISTIC)
            || !$db->createFunction('support_redact_stored', $redactStored, 1, SQLITE3_DETERMINISTIC)
            || !$db->createFunction('support_holds_stored', $holdsStored, 1, SQLITE3_DETERMINISTIC)
            || !$db->createFunction('support_redact_host', $redactHost, 1, SQLITE3_DETERMINISTIC)) {
            $this->logger->error('Could not register diagnostic text redaction.', LogCategory::forClass(self::class));
            return false;
        }

        foreach (self::HOST_COLUMNS as $column) {
            if (!$this->redactColumn($db, 'support_redact_host', ...$column)) {
                return false;
            }
        }
        foreach ($everyText ? [] : self::MESSAGE_COLUMNS as $column) {
            if (!$this->redactColumn($db, 'support_redact_text', ...$column)) {
                return false;
            }
        }

        if ($everyText) {
            return $this->redactEveryText($db, 'support_redact_text');
        }

        return $storedSecrets->isEmpty() || $this->redactEveryText($db, 'support_redact_stored', 'support_holds_stored');
    }

    /** Runs one column of the copy through a redaction function, when the copy has that column. */
    private function redactColumn(SqliteConnection $db, string $function, string $table, string $column, string $where): bool
    {
        if (!$this->tableExists($db, $table) || !in_array($column, $this->columnsOf($db, $table), true)) {
            return true;
        }

        $name = SqlIdentifier::quote($column);

        /* sql-identifier: the names pass through SqlIdentifier::quote, and the function and the WHERE clause are class constants */
        return $db->exec('UPDATE ' . SqlIdentifier::quote($table) . " SET $name = $function($name)
            WHERE ($where) AND typeof($name) = 'text' AND $name <> $function($name)");
    }

    /** @return list<string> */
    private function columnsOf(SqliteConnection $db, string $table): array
    {
        /* sql-identifier: the table is a class constant, quoted through SqlIdentifier::quote */
        $info = $db->query('PRAGMA table_info(' . SqlIdentifier::quote($table) . ')');
        $columns = [];
        while ($info !== false && ($column = $info->fetchArray(SQLITE3_ASSOC)) !== false) {
            $columns[] = Cast::toString($column['name'] ?? '');
        }
        if ($info !== false) {
            $info->finalize();
        }

        return $columns;
    }

    /**
     * Runs every stored text value of the copy through one redaction function, without changing a
     * value of another storage class, and writes only the rows whose text the function changes.
     *
     * A value test, which answers whether the redaction would change a value, picks the rows instead
     * of a comparison with the redacted value, and SQLite passes it only a value at least
     * {@see StoredSecrets::SHORTEST} characters long. A library copy of a large library holds over a
     * hundred million text values, and the comparison spends time building and handing back a
     * string for each of them.
     */
    private function redactEveryText(SqliteConnection $db, string $function, ?string $valueTest = null): bool
    {
        $result = $db->query(
            "SELECT tables.name AS table_name, columns.name AS column_name
             FROM pragma_table_list AS tables, pragma_table_xinfo(tables.name) AS columns
             WHERE tables.schema = 'main' AND tables.type = 'table'
               AND tables.name NOT LIKE 'sqlite_%' AND columns.hidden = 0",
        );
        if ($result === false) {
            $this->logger->error('Could not inspect diagnostic text columns: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));
            return false;
        }

        /** @var array<string, list<string>> $tables */
        $tables = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $table = $row['table_name'];
            $column = $row['column_name'];
            if (is_string($table) && is_string($column)) {
                $tables[$table][] = $column;
            }
        }
        $result->finalize();

        // A column the redaction list already wrote holds a value of this class's own making and no
        // stored secret. It is left out, because a token that already read `redacted-<id>`, as on a
        // copy made for checking, is a stored secret too, and replacing it in every row would give
        // two rows of the UNIQUE token column one value and fail the export.
        $written = array_flip(self::redactedColumns());
        foreach ($tables as $table => $columns) {
            $tables[$table] = array_values(array_filter($columns, static fn(string $column): bool => !isset($written[$table . '.' . $column])));
            if ($tables[$table] === []) {
                unset($tables[$table]);
            }
        }

        $transaction = $this->runnerFactory->createTransactionRunner($db, $this->logger);
        $shortest = StoredSecrets::SHORTEST;

        return $transaction->runImmediate(static function () use ($db, $tables, $function, $valueTest, $shortest): bool {
            foreach ($tables as $table => $columns) {
                $clauses = [];
                $conditions = [];
                foreach ($columns as $column) {
                    $quoted = SqlIdentifier::quote($column);
                    $clauses[] = $quoted . " = CASE WHEN typeof($quoted) = 'text'"
                        . ' THEN ' . $function . '(' . $quoted . ') ELSE ' . $quoted . ' END';
                    $conditions[] = $valueTest === null
                        ? "CASE WHEN typeof($quoted) = 'text' THEN " . $quoted . ' <> ' . $function . '(' . $quoted . ') ELSE 0 END'
                        : "CASE WHEN typeof($quoted) = 'text' AND length($quoted) >= $shortest THEN " . $valueTest . '(' . $quoted . ') ELSE 0 END';
                }
                /* sql-identifier: table and column names pass through SqlIdentifier::quote, and the functions are ones this class registered */
                if (!$db->exec('UPDATE ' . SqlIdentifier::quote($table) . ' SET ' . implode(', ', $clauses)
                    . ' WHERE ' . implode(' OR ', $conditions))) {
                    return false;
                }
            }
            return true;
        }, 'Support export text redaction') === true;
    }

    /**
     * Whether the copy has this table, so an older schema is skipped rather than fatal.
     *
     * It is a scalar `querySingle` rather than a statement-runner read, because the runner
     * belongs to the connections the app manages and this is a throwaway handle on a
     * scratch file that lives for one method. `$table` is a class constant either way, and
     * it is bound, because `sqlite_master.name` reads it as a value rather than as a name.
     */
    private function tableExists(SqliteConnection $db, string $table): bool
    {
        $statement = $db->prepare(
            "SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :name",
        );
        if ($statement === false) {
            // Exceptions are enabled on this handle, so a failed prepare throws and this is
            // unreachable. Reporting the table as present keeps the failure closed: the
            // redaction then runs and throws on a table that is genuinely absent, which
            // refuses the export rather than shipping an unredacted copy.
            $this->logger->error(
                'Could not prepare the table probe for ' . $table . ': ' . $db->lastErrorMsg(),
                LogCategory::forClass(self::class),
            );

            return true;
        }

        $statement->bindValue(':name', $table, SQLITE3_TEXT);
        $result = $statement->execute();
        $row = $result === false ? false : $result->fetchArray(SQLITE3_NUM);
        if ($result !== false) {
            $result->finalize();
        }
        $statement->close();

        return $row !== false;
    }

    /**
     * The tables this sanitizer rewrites, for the schema-coverage guard test.
     *
     * @return list<string>
     */
    public static function redactedTables(): array
    {
        return array_keys(self::REDACTIONS);
    }

    /**
     * `table.column` for every column the redaction list writes, for the guard test. The
     * test needs the columns rather than the SET clauses, so the parsing lives here beside
     * the list it parses instead of being re-derived in the test.
     *
     * @return list<string>
     */
    public static function redactedColumns(): array
    {
        $columns = [];
        foreach (self::REDACTIONS as $table => $clauses) {
            foreach ($clauses as $clause) {
                $column = trim(strtok($clause, '=') ?: '');
                if ($column !== '') {
                    $columns[] = $table . '.' . $column;
                }
            }
        }

        return $columns;
    }

    /**
     * `table.column` for every column whose addresses the export hides, for the guard test.
     *
     * @return list<string>
     */
    public static function addressColumns(): array
    {
        return array_map(
            static fn(array $entry): string => $entry[0] . '.' . $entry[1],
            [...self::MESSAGE_COLUMNS, ...self::HOST_COLUMNS],
        );
    }

    /**
     * Tables emptied outright, for the guard test.
     *
     * @return list<string>
     */
    public static function purgedTables(): array
    {
        return self::PURGED_TABLES;
    }
}
