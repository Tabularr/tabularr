<?php

declare(strict_types=1);

namespace FeedbackSite\Host;

use FeedbackSite\Store\Database;
use FeedbackSite\Store\DatabaseFailure;
use FeedbackSite\Store\MessageStore;
use FeedbackSite\Store\Schema;
use Site\Mail\Mailbox;

/**
 * Checks a tree on the host it runs on: PHP, the operator's folder, the config, and the database.
 *
 * It changes nothing and prints no password.
 */
final class HostCheck
{
    /** The oldest PHP the feedback website runs on, which the upload command holds the host to. */
    public const string PHP_FLOOR = '8.4.1';

    /** The extensions it needs. openssl carries the notice to the mail server over TLS. */
    public const array EXTENSIONS = ['mbstring', 'openssl', 'pdo_mysql'];

    /** The oldest MariaDB the website was tested on, the host's own. MySQL is refused. */
    public const string MARIADB_FLOOR = '11.8.9';

    /** Shorter than any password the operator makes for the database. */
    private const int SHORTEST_PASSWORD = 16;

    private int $failures = 0;

    /**
     * @param string $root The folder that holds `private/`: the tree's own, or the live website's.
     */
    public function __construct(
        private readonly string $root,
    ) {}

    /** Prints a line for each check and answers the exit code, 1 when one failed. */
    public function run(): int
    {
        $this->say(version_compare(PHP_VERSION, self::PHP_FLOOR, '>='), 'PHP is ' . PHP_VERSION . '.', 'PHP is ' . PHP_VERSION . ', and it must be ' . self::PHP_FLOOR . ' or later.');
        foreach (self::EXTENSIONS as $extension) {
            $this->say(extension_loaded($extension), "The extension {$extension} is on.", "Turn on {$extension} in hPanel under PHP Configuration, PHP Extensions.");
        }
        $file = $this->root . '/' . FeedbackConfig::FILE;
        if (is_file($file) && PHP_OS_FAMILY !== 'Windows') {
            $mode = fileperms($file) & 0o777;
            $this->say(($mode & 0o077) === 0, sprintf('The config file has the mode %o.', $mode), 'Nobody else may read the config file. Set its permissions to 600.');
        }
        $config = FeedbackConfig::load($this->root);
        $this->say($config instanceof FeedbackConfig, 'The config file can be used.', is_string($config) ? $config : 'Make ' . FeedbackConfig::FILE . ' as the guide says.');
        if ($config instanceof FeedbackConfig) {
            $this->say(strlen($config->databasePassword) >= self::SHORTEST_PASSWORD, 'The database password is long enough.', 'Give the database user a password of at least ' . self::SHORTEST_PASSWORD . ' characters.');
            $this->inbox($config);
            $this->mailbox($config);
            $this->database($config);
        }
        print $this->failures === 0 ? "\nEverything is in place.\n" : "\n{$this->failures} to put right.\n";

        return $this->failures === 0 ? 0 : 1;
    }

    /**
     * The server that answers `SELECT VERSION()` so, and its version, as `MariaDB 11.8.9`, or null when the
     * answer starts with no version. The `5.5.5-` an old MariaDB put before its own version is passed over.
     */
    public static function server(string $version): ?string
    {
        if (preg_match('/^(?:5\.5\.5-)?(\d+\.\d+\.\d+)/', $version, $m) !== 1) {
            return null;
        }

        return (stripos($version, 'mariadb') !== false ? 'MariaDB ' : 'MySQL ') . $m[1];
    }

    /**
     * Why the database server that answers `SELECT VERSION()` so is not one the website runs on, or null.
     */
    public static function serverProblem(string $version): ?string
    {
        $server = self::server($version);
        $wanted = 'The website runs on MariaDB ' . self::MARIADB_FLOOR . ' or later';

        return match (true) {
            $server === null                                                    => "The database answers its version as “{$version}”, which names no server. {$wanted}.",
            !str_starts_with($server, 'MariaDB ')                               => "The database is {$server}. {$wanted} alone.",
            version_compare(substr($server, 8), self::MARIADB_FLOOR, '<')      => "The database is {$server}. {$wanted}.",
            default                                                             => null,
        };
    }

    /** The Inbox needs curl to ask GitHub who signed in. Without the GitHub App it is off, which only warns. */
    private function inbox(FeedbackConfig $config): void
    {
        if (!$config->hasInbox()) {
            $this->say(false, '', 'The Inbox is off, because the config names no operator_github_id and github. Read the messages in phpMyAdmin until it is on.', false);

            return;
        }
        $this->say(extension_loaded('curl'), 'The Inbox is on, and the extension curl is on.', 'The Inbox needs the extension curl. Turn it on in hPanel under PHP Configuration, PHP Extensions.');
    }

    /** Signs in to the mailbox the notices go through, which sends nothing. */
    private function mailbox(FeedbackConfig $config): void
    {
        $problem = (new Mailbox($config->mailPassword))->signIn();
        $this->say($problem === null, 'The mailbox ' . Mailbox::ADDRESS . ' signs in at ' . Mailbox::HOST . '.', $problem . ' Until then no notice says that messages arrived.');
    }

    private function database(FeedbackConfig $config): void
    {
        $database = new Database($config);
        try {
            $server  = (string) ($database->row('SELECT VERSION() AS version')['version'] ?? '');
            $problem = self::serverProblem($server);
            $this->say($problem === null, 'The database is ' . self::server($server) . '.', (string) $problem);
            $version = Schema::version($database);
            $this->say($version === Schema::VERSION, "The tables are version {$version}.", sprintf('The tables are version %d and this upload needs %d. Run the files of the folder database that are missing.', $version, Schema::VERSION));
            $needless = Schema::needless($database);
            $this->say($needless === [], 'The database user can change no table.', 'Take these away from the database user: ' . implode(', ', $needless) . '.');
            $missing = Schema::missing($database);
            $this->say($missing === [], 'The database user may read, add, change, and delete messages.', 'Give the database user ' . implode(', ', $missing) . ' as well. In hPanel, the database\'s Change Permissions ticks SELECT, INSERT, UPDATE, and DELETE.');
            if ($version > 0) {
                $held = $database->number('SELECT COUNT(*) FROM messages');
                $this->say($held < MessageStore::MOST, sprintf('The table holds %s of the %s messages it keeps.', number_format($held), number_format(MessageStore::MOST)), sprintf('The table holds %s messages, the most it keeps, so the form takes none. Delete some in the Inbox.', number_format($held)), false);
            }
        } catch (DatabaseFailure $failure) {
            $this->say(false, '', 'The database does not answer. ' . $failure->getMessage());
        }
    }

    /** Prints one line, which counts as a failure unless it only warns. */
    private function say(bool $isGood, string $good, string $bad, bool $counts = true): void
    {
        $this->failures += $isGood || !$counts ? 0 : 1;
        print match (true) {
            $isGood => "ok    {$good}\n",
            $counts => "FAIL  {$bad}\n",
            default => "note  {$bad}\n",
        };
    }
}
