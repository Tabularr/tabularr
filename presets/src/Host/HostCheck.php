<?php

declare(strict_types=1);

namespace PresetSite\Host;

use PresetSite\Backup\Dump;
use PresetSite\Catalog\Catalog;
use PresetSite\Catalog\Kind;
use PresetSite\Catalog\Preset;
use PresetSite\Database\Database;
use PresetSite\Database\DatabaseFailure;
use PresetSite\Database\Schema;
use PresetSite\Drawings\DrawClient;
use PresetSite\Drawings\DrawnPreset;
use PresetSite\Drawings\DrawRefusal;
use PresetSite\Drawings\DrawSeal;
use PresetSite\GitHub\CurlTransport;
use PresetSite\Text\TextRules;
use Site\Mail\Mailbox;

/**
 * Checks a tree on the host it runs on: PHP, the operator's folder, the config, the database, and GitHub.
 */
final class HostCheck
{
    /** The oldest PHP the preset website runs on, which the upload command holds the host to. */
    public const string PHP_FLOOR = '8.4.1';

    /** The oldest MariaDB the website was tested on, the host's own. MySQL is refused. */
    public const string MARIADB_FLOOR = '11.8.9';

    /** What accounts need beyond PHP itself. */
    public const array EXTENSIONS = ['curl', 'intl', 'mbstring', 'openssl', 'pdo_mysql', 'zlib'];

    /** More than the drawings of one preset take. */
    private const int PACKET = 4_194_304;

    private int $failures = 0;

    private readonly string $tree;

    /**
     * @param string $root The folder that holds `private/`: the tree's own, or the live website's.
     * @param string|null $tree The tree that is checked, which holds the presets, when it is not `$root`.
     */
    public function __construct(
        private readonly string $root,
        ?string $tree = null,
    ) {
        $this->tree = $tree ?? $root;
    }

    public function run(): int
    {
        $this->say(version_compare(PHP_VERSION, self::PHP_FLOOR, '>='), 'PHP is ' . PHP_VERSION . '.', 'It must be ' . self::PHP_FLOOR . ' or later.');
        foreach (self::EXTENSIONS as $extension) {
            $this->say(extension_loaded($extension), "The extension {$extension} is on.", "Turn on {$extension} in hPanel under PHP Configuration, PHP Extensions.");
        }
        $this->say(extension_loaded('intl') && TextRules::skeleton('ᴏ') === 'o', 'A letter that is written another way is known.', 'The extension intl writes no letter another way, so no name can be taken.');
        $this->folder();
        $config = HostConfig::load($this->root);
        $this->say($config instanceof HostConfig, 'The config file can be used.', is_string($config) ? $config : 'Make ' . HostConfig::FILE . ' as the guide says.');
        if ($config instanceof HostConfig) {
            $this->config($config);
            $this->mailbox($config);
            $this->database($config);
            $this->say(DrawSeal::make($this->root) !== null, 'The key for drawing is there.', 'The key for drawing could not be made in the folder private.');
            $this->drawing($config);
            $answer = extension_loaded('curl') ? (new CurlTransport())->send('GET', 'https://api.github.com/zen', ['User-Agent: presets.tabularr.com'], '') : null;
            $this->say($answer !== null, 'GitHub answers.', 'This host cannot reach api.github.com.');
        }
        print $this->failures === 0 ? "\nEverything is in place.\n" : "\n{$this->failures} to put right.\n";

        return $this->failures === 0 ? 0 : 1;
    }

    private function folder(): void
    {
        $folder = $this->root . '/' . HostConfig::FOLDER;
        $file   = $this->root . '/' . HostConfig::FILE;
        $this->say(is_dir($folder) && is_writable($folder), 'The folder private is there and can be written.', 'Make the folder ' . HostConfig::FOLDER . ' beside the web root.');
        if (is_file($file) && PHP_OS_FAMILY !== 'Windows') {
            $mode = fileperms($file) & 0o777;
            $this->say(($mode & 0o077) === 0, sprintf('The config file has the mode %o.', $mode), 'Nobody else may read the config file. Set its permissions to 600.');
        }
        $newest = Dump::newest($this->root);
        $age    = $newest === null ? PHP_INT_MAX : intdiv(time() - (int) strtotime(Dump::day($newest) . ' UTC'), 86_400);
        $this->say($age < 2, "The newest backup is {$newest}.", $newest === null ? 'There is no backup yet. The nightly job makes one.' : "The newest backup is {$newest}, so the nightly job does not run.", false);
        $this->say(!is_file($this->root . '/' . Switches::READ_ONLY_FILE), 'The website is not read only.', 'The file READ-ONLY makes the website read only.', false);
        $this->say(!is_file($this->root . '/' . Switches::NO_SIGN_IN_FILE), 'Sign-in is not switched off.', 'The file NO-SIGN-IN takes sign-in away.', false);
    }

    private function config(HostConfig $config): void
    {
        print $config->open ? "ok    Everyone can sign in.\n" : "ok    The operator alone can sign in.\n";
        $this->say(strlen($config->databasePassword) >= 16, 'The database password is long enough.', 'Give the database user a password of at least 16 characters.');
    }

    /** Signs in to the mailbox the reviewer's mail goes through, which sends nothing. */
    private function mailbox(HostConfig $config): void
    {
        $problem = extension_loaded('openssl') ? (new Mailbox($config->mailPassword))->signIn() : 'The extension openssl is off.';
        $this->say($problem === null, 'The mailbox ' . Mailbox::ADDRESS . ' signs in at ' . Mailbox::HOST . '.', $problem . ' Until then no mail says that a preset waits.');
    }

    /** Has a preset of Tabularr's own drawn, as a submitted one is. */
    private function drawing(HostConfig $config): void
    {
        $sample = array_find(Catalog::load($this->tree)->presets, static fn(Preset $preset): bool => $preset->kind === Kind::Filter);
        $drawn  = $sample === null ? null : (new DrawClient($config, $this->root, new Database($config), new CurlTransport(DrawClient::SECONDS, DrawClient::MAX_BYTES), new SiteLog($this->root, time()), time()))->draw($sample->json);
        $this->say($drawn instanceof DrawnPreset, 'A preset is drawn by the website itself.', 'The website could not have a preset drawn at ' . $config->url . DrawClient::PATH . '. ' . implode(' ', $drawn instanceof DrawRefusal ? $drawn->sentences : []));
    }

    private function database(HostConfig $config): void
    {
        $database = new Database($config);
        try {
            $server  = (string) ($database->row('SELECT VERSION() AS version')['version'] ?? '');
            $problem = self::serverProblem($server);
            $this->say($problem === null, 'The database is ' . self::server($server) . '.', (string) $problem);
            $packet = (int) ($database->row('SELECT @@max_allowed_packet AS bytes')['bytes'] ?? 0);
            $this->say($packet >= self::PACKET, 'The database takes a whole preview.', 'The database takes statements of ' . number_format($packet) . ' bytes at most, and a preview can need ' . number_format(self::PACKET) . '.');
            $version = Schema::version($database);
            $this->say($version === Schema::VERSION, "The tables are version {$version}.", sprintf('The tables are version %d and this upload needs %d. Run the files of the folder database that are missing.', $version, Schema::VERSION));
            $needless = Schema::needless($database);
            $this->say($needless === [], 'The database user can change no table.', 'Take these away from the database user: ' . implode(', ', $needless) . '.');
        } catch (DatabaseFailure $failure) {
            $this->say(false, '', 'The database does not answer. ' . $failure->getMessage());
        }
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

    /**
     * Prints one line, which counts as a failure unless it only warns.
     */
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
