<?php

declare(strict_types=1);

namespace App\Config\Deployment;

use App\Config\AppDataRoot;
use App\Core\Lifecycle\ContainerData;
use App\Core\Lifecycle\LifecycleSupervision;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\PathNormalizer;

/**
 * Deletes the hub's update history before the server starts, so every run begins with an
 * empty one.
 *
 * The history serves a browser that reconnects within seconds, and a restart closes every
 * connection, so nothing in it is worth keeping. A small file also keeps the hub responsive.
 * Mercure 1.1 trims a history past its `size` in one write that holds the hub's lock, and the
 * trim's time grows faster than the history: 160,000 updates held every publish and presence
 * query for 51 seconds, and 1.27 million for 28 minutes.
 *
 * It also deletes `caddy/mercure.db` in Caddy's data folder, where versions before the
 * Caddyfile named the file kept a history that never shrank. Inside the data root it always
 * goes. Outside it the folder is the account's own and may hold another program's hub, so the
 * file goes only on three proofs: this run is the server's account, which its supervisor or
 * its container marks; this data root's earlier Caddyfile, rendered by the app, named no
 * history file; and the file is a Bolt history of the app's own topics. The installer runs as
 * another account and renders a new Caddyfile after this, so it leaves a note in the runtime
 * folder that stands for the earlier Caddyfile at the next start.
 *
 * bin/provision.php runs it, which every shape runs before it starts the server. A file the
 * running server holds stays: Windows refuses to delete it, and Linux keeps it for that server.
 */
final readonly class MercureHistoryReset
{
    /** The name Caddy's Mercure module gives the history in Caddy's data folder by default. */
    private const string CADDY_HISTORY_NAME = 'mercure.db';

    /** The note that an earlier Caddyfile left the history to Caddy, beside the Caddyfile. */
    public const string EARLIER_NOTE_NAME = AppDataRoot::EARLIER_HUB_HISTORY;

    /** The line {@see CaddyfileRenderer}'s banner puts in every Caddyfile it writes. */
    private const string RENDERED_MARK = 'Rendered from Caddyfile.template';

    /** Bolt's magic number, after a meta page's 16-byte header. */
    private const int BOLT_MAGIC = 0xED0CDAED;

    /** How much of a history is read for the app's topics. Every update carries one. */
    private const int TOPIC_SCAN_BYTES = 8_388_608;

    /**
     * @param array<string, string> $environment The server's environment, which picks Caddy's data folder.
     * @param list<string> $appTopics The topics the app publishes, which mark a history as its own.
     */
    public function __construct(
        private string $dataRoot,
        private string $historyPath,
        private array $environment,
        private HostPlatform $platform,
        private bool $runsAsServerAccount = false,
        private array $appTopics = [],
    ) {}

    /** @param list<string> $appTopics */
    public static function forThisInstall(array $appTopics): self
    {
        /** @var array<string, string> $environment */
        $environment = getenv();

        return new self(
            AppDataRoot::resolve(),
            AppDataRoot::mercureHistoryPath(),
            $environment,
            HostPlatform::current(),
            LifecycleSupervision::isSupervised() || ContainerData::current() !== null,
            $appTopics,
        );
    }

    /**
     * Deletes the files and says what it could not delete, and how large an earlier version's
     * file was, which happens once per install. A routine start says nothing.
     *
     * @return list<string>
     */
    public function run(): array
    {
        $lines = [];
        if (is_file($this->historyPath) && !@unlink($this->historyPath)) {
            $lines[] = $this->heldLine($this->historyPath);
        }

        $outside = [];
        foreach ($this->caddyHistoryPaths() as $path) {
            if ($this->isInsideDataRoot($path)) {
                $this->deleteEarlier($path, $lines);
            } else {
                $outside[] = $path;
            }
        }

        $note = dirname($this->historyPath) . '/' . self::EARLIER_NOTE_NAME;
        if ($this->earlierCaddyfileLeftItToCaddy() && !is_file($note)) {
            @file_put_contents($note, "The Caddyfile before this version left the live updates history to Caddy's own data folder.\n"
                . "The next start as the server's account deletes it there.\n");
        }
        if (!$this->runsAsServerAccount || !is_file($note)) {
            return $lines;
        }
        $held = false;
        foreach (array_unique($outside) as $path) {
            if ($this->isAppHistory($path)) {
                $held = !$this->deleteEarlier($path, $lines) || $held;
            }
        }
        if (!$held) {
            @unlink($note);
        }

        return $lines;
    }

    /**
     * Caddy's `caddy/mercure.db` as Caddy finds its data folder now, inside the data root only,
     * or null.
     */
    public function defaultHistoryPath(): ?string
    {
        $path = $this->caddyHistoryPaths()[0] ?? null;

        return $path !== null && $this->isInsideDataRoot($path) ? $path : null;
    }

    /**
     * Where an earlier hub could have kept its history: Caddy's data folder as this environment
     * sets it, then the account's own, which Caddy uses with no XDG_DATA_HOME.
     *
     * @return list<string>
     */
    private function caddyHistoryPaths(): array
    {
        $folders = [];
        $xdg = $this->environment['XDG_DATA_HOME'] ?? '';
        if ($xdg !== '') {
            $folders[] = $xdg . '/caddy';
        }
        $account = $this->accountCaddyFolder();
        if ($account !== null) {
            $folders[] = $account;
        }
        $paths = [];
        foreach ($folders as $folder) {
            $paths[PathNormalizer::onDiskKey($folder, $this->platform)] = PathNormalizer::normalize($folder) . '/' . self::CADDY_HISTORY_NAME;
        }

        return array_values($paths);
    }

    /** Caddy's AppDataDir with no XDG_DATA_HOME, which is the platform's place in the account's home. */
    private function accountCaddyFolder(): ?string
    {
        if ($this->platform === HostPlatform::Windows) {
            $appData = $this->environment['APPDATA'] ?? $this->environment['AppData'] ?? '';

            return $appData === '' ? null : $appData . '/Caddy';
        }
        $home = $this->environment['HOME'] ?? '';
        if ($home === '') {
            return null;
        }

        return $this->platform === HostPlatform::MacOs
            ? $home . '/Library/Application Support/Caddy'
            : $home . '/.local/share/caddy';
    }

    private function isInsideDataRoot(string $path): bool
    {
        $rootKey = rtrim(PathNormalizer::onDiskKey($this->dataRoot, $this->platform), '/');

        return $rootKey !== '' && str_starts_with(PathNormalizer::onDiskKey($path, $this->platform), $rootKey . '/');
    }

    /** Whether this data root's Caddyfile was rendered by the app with a hub that names no history file. */
    private function earlierCaddyfileLeftItToCaddy(): bool
    {
        $text = @file_get_contents(dirname($this->historyPath) . '/Caddyfile');

        return is_string($text)
            && str_contains($text, self::RENDERED_MARK)
            && preg_match('/^\tmercure \{$/m', $text) === 1
            && preg_match('/^\t\t\tpath "/m', $text) !== 1;
    }

    /** Whether the file is a Bolt database whose updates carry one of the app's topics. */
    private function isAppHistory(string $path): bool
    {
        $handle = is_file($path) ? @fopen($path, 'rb') : false;
        if ($handle === false) {
            return false;
        }
        $head = (string) fread($handle, 32);
        $magic = strlen($head) >= 20 ? unpack('V', substr($head, 16, 4)) : false;
        if ($magic === false || ($magic[1] ?? null) !== self::BOLT_MAGIC) {
            fclose($handle);

            return false;
        }
        $needles = array_map(static fn(string $topic): string => '"Topics":["' . $topic . '"', $this->appTopics);
        $carry = '';
        $read = 0;
        $found = false;
        while (!$found && $read < self::TOPIC_SCAN_BYTES && !feof($handle)) {
            $chunk = (string) fread($handle, 1_048_576);
            $read += strlen($chunk);
            $window = $carry . $chunk;
            foreach ($needles as $needle) {
                if (str_contains($window, $needle)) {
                    $found = true;
                    break;
                }
            }
            $carry = substr($window, -256);
        }
        fclose($handle);

        return $found;
    }

    /**
     * Deletes an earlier version's history and adds what happened to $lines.
     *
     * @param list<string> $lines
     */
    private function deleteEarlier(string $path, array &$lines): bool
    {
        if (!is_file($path)) {
            return true;
        }
        $bytes = (int) @filesize($path);
        if (!@unlink($path)) {
            $lines[] = $this->heldLine($path);

            return false;
        }
        $lines[] = 'Deleted the live updates history an earlier version kept at '
            . PathNormalizer::forDisplay($path) . ' (' . (new ByteFormatter())->format($bytes) . ').';

        return true;
    }

    private function heldLine(string $path): string
    {
        return 'The live updates history at ' . PathNormalizer::forDisplay($path)
            . ' could not be deleted, so the server starts with the history it holds.';
    }
}
