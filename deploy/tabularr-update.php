<?php

declare(strict_types=1);

/*
 * Tabularr's root updater, the one part of an update from the app that runs as root.
 *
 * The .deb, the .rpm, and the Arch package install it with two systemd units.
 * tabularr-update.path watches for /run/tabularr/update-request, which the service account may
 * write, and starts tabularr-update.service, a one-shot service that runs this file as root under
 * the package's own PHP. Nothing else starts it, and nothing of it runs between updates.
 *
 * It trusts nothing the app hands it but the request, which names a channel and a random token
 * that its outcome carries back, so the app never reads an earlier request's answer as its own. It
 * reads the signed feed itself, with the release keys the package installed, and refuses it as the
 * app's UpdateFeedVerifier does. It takes the channel's release only when it is newer than the
 * installed version, downloads the file the feed names into a folder only root can write, checks
 * its SHA-256, and installs it with the package manager. Where the package repository offers that
 * same version, it installs it from the repository instead. The package manager stops and starts
 * the service as for any package update, so the package's own scripts, with the backup before an
 * update, run as they always do.
 *
 * It writes how far it came to /run/tabularr-update/outcome-<installed version>.txt, which every
 * account can read and only root can write, as Setup does on Windows: `started`, then `checked`
 * once nothing is left that stops it before the install, or `refused` or `failed` with the reason,
 * and `installed` with the new version at the end. The app's Install Update task waits for
 * `checked` or a refusal, and the Updates card shows a refusal or a failure. After `checked` it
 * waits a few seconds, in which the app may write the request's token into
 * /run/tabularr/update-stop, because a task started while the package downloaded, and then it
 * installs nothing.
 *
 * Its record of the newest feed it accepted from each key is /var/lib/tabularr-update, and its
 * download folder /var/cache/tabularr-update, which it empties when it ends. Both exist only once
 * an update ran, and removing the package removes them. docs/PACKAGING.md "Updates" and
 * docs/SECURITY.md "The root updater" describe it.
 */
final class TabularrRootUpdater
{
    public const array PATHS = [
        'program'  => '/opt/tabularr',
        'request'  => '/run/tabularr/update-request',
        'stop'     => '/run/tabularr/update-stop',
        'outcomes' => '/run/tabularr-update',
        'state'    => '/var/lib/tabularr-update',
        'cache'    => '/var/cache/tabularr-update',
        'bin'      => '/usr/bin',
    ];

    public const string FEED = 'https://tabularr.com/updates.json';

    private const string SIGNATURE_NAMESPACE = 'tabularr-update-feed';

    private const string KEY_TYPE = 'ssh-ed25519';

    /** The key's DER prefix from RFC 8410, which OpenSSL reads an Ed25519 public key behind. */
    private const string DER_PREFIX = "\x30\x2a\x30\x05\x06\x03\x2b\x65\x70\x03\x21\x00";

    private const string VERSION = '/^\d+\.\d+\.\d+(?:\.\d+)?(?:-[A-Za-z0-9.]+)?$/D';

    private const int FEED_BYTES = 1_048_576;

    /** How long the feed may take, which is the app's own limit for any request, because it is a small document. */
    private const int FEED_SECONDS = 120;

    private const int FILE_BYTES = 1_073_741_824;

    /**
     * The package's download has no time limit as a whole, because a slow connection makes it long
     * and it still moves, and it is given up after {@see STALL_SECONDS} standing still, as the app's
     * own downloads of an update and of a tool are.
     */
    private const int FILE_SECONDS = 0;

    /** How long a download may stand still, at under {@see STALL_BYTES_PER_SECOND}, before it is given up. */
    private const int STALL_SECONDS = 60;

    private const int STALL_BYTES_PER_SECOND = 1024;

    /** How often a download that is at work says `started` again, so the app knows it is. */
    private const int ALIVE_SECONDS = 15;

    /** What {@see download()} returns for a download that stood still, which the outcome says in a sentence of its own. */
    public const string STOOD_STILL = 'stood still';

    /** The longest request the app writes: a channel name, a token, and their two line ends. */
    private const int REQUEST_BYTES = 128;

    /**
     * The time the app's task has after `checked` to read its tasks again, ask for a stop, and
     * write its last state, before the package manager stops the service.
     */
    private const int GRACE_SECONDS = 5;

    private const array EXTENSIONS = ['deb' => '.deb', 'rpm' => '.rpm', 'arch' => '.pkg.tar.zst'];

    /** @var array<string, string> */
    private array $paths;

    /**
     * @var Closure(string, string, int, int, (Closure(): void)|null): ?string Downloads a URL to a file within a size and a time,
     *      0 for none, calls the closure now and then while it is at work, and returns why it could not or null.
     */
    private Closure $fetch;

    /** @var Closure(list<string>): array{int, string} Runs a program, and returns its exit code and output. */
    private Closure $run;

    /** @var Closure(int): void */
    private Closure $sleep;

    /** @param array<string, string> $paths */
    public function __construct(array $paths = [], ?Closure $fetch = null, ?Closure $run = null, ?Closure $sleep = null)
    {
        $this->paths = $paths + self::PATHS + ['data' => (string) (getenv('TABULARR_DATA_DIR') ?: '/var/lib/tabularr')];
        $this->fetch = $fetch ?? self::download(...);
        $this->run = $run ?? self::execute(...);
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    /** The request's token, which every outcome carries back, so the app knows the answer is to its request. */
    private string $token = '';

    /** Takes the request, installs what it may, and says how far it came. */
    public function run(): int
    {
        [$wellFormed, $channel, $this->token] = $this->takeRequest();
        $installed = $this->installedVersion();
        foreach (glob($this->paths['outcomes'] . '/outcome-*.txt') ?: [] as $earlier) {
            @unlink($earlier);
        }
        $this->say($installed, 'started', '');
        // PHP ends on a fatal error, such as one of memory, without a catch, so the outcome says so
        // then, because the app's task waits for an answer after `started`.
        $finished = false;
        register_shutdown_function(function () use (&$finished, $installed): void {
            $error = error_get_last();
            if (!$finished && $error !== null && in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                $this->say($installed, 'failed', 'The updater stopped on an error it did not expect: ' . $error['message']);
            }
        });
        try {
            if (!$wellFormed) {
                throw new TabularrUpdateStopped('refused', 'The update request is not one Tabularr writes, so nothing was installed.');
            }
            if ($installed === '') {
                throw new TabularrUpdateStopped('failed', 'The updater could not read which version is installed, so nothing was installed.');
            }
            $kind = $this->packageKind();
            [$version, $file] = $this->newerRelease($installed, $channel !== '' ? $channel : $this->ownChannel(), $kind);
            $install = $this->installCommand($kind, $version, $file);
            $this->say($installed, 'checked', $version);
            ($this->sleep)(self::GRACE_SECONDS);
            if ($this->token !== '' && hash_equals($this->token, $this->takeStop())) {
                throw new TabularrUpdateStopped('refused', 'Tabularr stopped the update before it was installed, because a task started while the update was downloaded.');
            }
            [$code, $output] = ($this->run)($install);
            if ($code !== 0) {
                throw new TabularrUpdateStopped('failed', 'The package manager did not install ' . $version . '. It said: ' . self::tail($output));
            }
            $now = $this->installedVersion();
            if ($now !== $version) {
                throw new TabularrUpdateStopped('failed', 'The package manager finished, and the installed version is ' . $now . ' rather than ' . $version . '.');
            }
            $this->keepRunning();
            $this->say($installed, 'installed', $now);

            return 0;
        } catch (TabularrUpdateStopped $stopped) {
            $this->keepRunning();
            $this->say($installed, $stopped->outcome, $stopped->getMessage());

            return $stopped->outcome === 'refused' ? 0 : 1;
        } catch (Throwable $error) {
            $this->keepRunning();
            $this->say($installed, 'failed', 'The updater stopped on an error it did not expect: ' . $error->getMessage());

            return 1;
        } finally {
            $finished = true;
            foreach (glob($this->paths['cache'] . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->paths['cache']);
        }
    }

    /**
     * Whether the request is one the app writes, the channel it names, or '' for the installed
     * build's own, and its token, a random number of 32 hexadecimal digits, or ''.
     *
     * The request is moved into a folder only root can write before it is read, under a name of
     * its own, so the service account can change it neither between the check of what it is and the
     * read nor by leaving something that blocks the next request. Anything but a short plain file
     * is no request the app writes. No request at all is root starting the updater itself, which
     * updates on the installed build's own channel.
     *
     * @return array{bool, string, string}
     */
    private function takeRequest(): array
    {
        @mkdir($this->paths['outcomes'], 0o755, true);
        $taken = $this->paths['outcomes'] . '/request-' . bin2hex(random_bytes(8));
        if (!@rename($this->paths['request'], $taken)) {
            return [true, '', ''];
        }
        $text = self::readSmall($taken, self::REQUEST_BYTES, oneName: true);
        self::remove($taken);
        if ($text === null) {
            return [false, '', ''];
        }
        [$channel, $token] = array_pad(array_map(trim(...), explode("\n", $text, 3)), 2, '');

        return [
            true,
            preg_match('/^[a-z0-9][a-z0-9-]{0,31}$/D', $channel) === 1 ? $channel : '',
            preg_match('/^[0-9a-f]{32}$/D', $token) === 1 ? $token : '',
        ];
    }

    /**
     * The token of the app's request to stop before the install, or '', taken out of the service
     * account's reach before it is read, as the request is.
     */
    private function takeStop(): string
    {
        $taken = $this->paths['outcomes'] . '/stop-' . bin2hex(random_bytes(8));
        if (!@rename($this->paths['stop'], $taken)) {
            return '';
        }
        $text = self::readSmall($taken, self::REQUEST_BYTES, oneName: true);
        self::remove($taken);

        return trim((string) $text);
    }

    /**
     * The contents of a plain file of at most `$limit` bytes, or null for anything else. A link is
     * never followed: the path is looked at without following it, and the file opened must be the
     * one looked at, so a path swapped for a link between the two is not read. What is read is what
     * was opened, so a file grown after the look is never read past the limit. With `$oneName`, a
     * file that has a second name elsewhere is not read either, because the service account could
     * have given a file of someone else that name.
     */
    private static function readSmall(string $path, int $limit, bool $oneName = false): ?string
    {
        $looked = @lstat($path);
        if (!is_array($looked) || ($looked['mode'] & 0o170000) !== 0o100000) {
            return null;
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        $info = @fstat($handle);
        $same = is_array($info) && $info['dev'] === $looked['dev'] && $info['ino'] === $looked['ino']
            && ($info['mode'] & 0o170000) === 0o100000 && (!$oneName || $info['nlink'] === 1);
        $text = $same && $info['size'] <= $limit ? @fread($handle, $limit + 1) : false;
        fclose($handle);

        return is_string($text) && strlen($text) <= $limit ? $text : null;
    }

    /**
     * Removes a request taken into root's folder. One that is a folder is emptied of what it holds
     * directly, links and files alike, without following any of them, and removed, and one that
     * holds folders of its own stays until the next restart empties /run.
     */
    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (@scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..' && !@unlink($path . '/' . $entry)) {
                    @rmdir($path . '/' . $entry);
                }
            }
            @rmdir($path);

            return;
        }
        @unlink($path);
    }

    /** The installed version as the app names it, from the constants the package stamped, or ''. */
    private function installedVersion(): string
    {
        $source = (string) @file_get_contents($this->paths['program'] . '/src/Core/AppVersion.php');
        $constant = static fn(string $name): string => preg_match("/const string {$name} = '([^']*)';/", $source, $match) === 1 ? $match[1] : '';
        if ($constant('VERSION') === '') {
            return '';
        }

        return rtrim(rtrim($constant('VERSION') . '.' . $constant('BUILD'), '.') . '-' . $constant('CHANNEL'), '-');
    }

    private function ownChannel(): string
    {
        return explode('-', $this->installedVersion() . '-stable', 3)[1];
    }

    /**
     * The release of the channel and this package's file of it, when the release is newer.
     *
     * @return array{string, array{url: string, sha256: string, size: int}}
     */
    private function newerRelease(string $installed, string $channel, string $kind): array
    {
        $payload = $this->verifiedFeed();
        $list = json_decode($payload, true, 32);
        $entry = is_array($list) && ($list['schema'] ?? null) === 1 && is_array($list['channels'] ?? null) ? $list['channels'][$channel] ?? null : null;
        $version = is_array($entry) && is_string($entry['version'] ?? null) ? $entry['version'] : '';
        if (preg_match(self::VERSION, $version) !== 1) {
            throw new TabularrUpdateStopped('refused', "The update feed lists no release on the {$channel} channel, so nothing was installed.");
        }
        $order = self::compare($version, $installed);
        if ($order <= 0) {
            throw new TabularrUpdateStopped('refused', $order === 0
                ? "{$installed} is already the newest release on the {$channel} channel, so nothing was installed."
                : "{$installed} is newer than {$version}, the newest release on the {$channel} channel, so nothing was installed.");
        }
        $file = is_array($entry['files'][$kind] ?? null) ? $entry['files'][$kind] : [];
        $url = is_string($file['url'] ?? null) ? $file['url'] : '';
        $sha256 = is_string($file['sha256'] ?? null) ? strtolower($file['sha256']) : '';
        $size = is_int($file['size'] ?? null) ? $file['size'] : 0;
        if (preg_match('~^https://[a-z0-9.-]+(?::\d+)?/[a-z0-9._/%+-]*' . preg_quote(self::EXTENSIONS[$kind], '~') . '$~iD', $url) !== 1
            || preg_match('/^[0-9a-f]{64}$/D', $sha256) !== 1 || $size <= 0 || $size > self::FILE_BYTES) {
            throw new TabularrUpdateStopped('refused', "Release {$version} publishes no file for this package, so nothing was installed.");
        }

        return [$version, ['url' => $url, 'sha256' => $sha256, 'size' => $size]];
    }

    /**
     * The release list of a feed that the package's release keys signed, refused as the app's
     * UpdateFeedVerifier refuses one: not signed by a known key, signed only by a key older than one
     * this updater accepted a feed from, or older than the newest feed it accepted from that key.
     */
    private function verifiedFeed(): string
    {
        $address = $this->feedAddress();
        $target = $this->cacheFile('feed.json');
        $problem = ($this->fetch)($address, $target, self::FEED_BYTES, self::FEED_SECONDS);
        $document = $problem === null ? (string) @file_get_contents($target) : '';
        if ($problem !== null) {
            throw new TabularrUpdateStopped('failed', 'The update feed could not be read: ' . $problem);
        }
        $keys = $this->keys();
        if ($keys === []) {
            throw new TabularrUpdateStopped('refused', 'This package carries no key to check the update feed with, so nothing was installed.');
        }
        $decoded = json_decode(trim($document), true, 8);
        $payload = is_array($decoded) && is_string($decoded['payload'] ?? null) ? base64_decode($decoded['payload'], true) : false;
        $signatures = is_array($decoded) && is_array($decoded['signatures'] ?? null) ? array_slice($decoded['signatures'], 0, 4) : [];
        if ($payload === false || $signatures === []) {
            throw new TabularrUpdateStopped('refused', 'The update feed is not signed, so nothing was installed.');
        }
        $signer = null;
        foreach ($keys as $position => $key) {
            foreach ($signatures as $signature) {
                $signer = is_string($signature) && self::verifies($signature, $payload, $key) ? $position : $signer;
            }
        }
        if ($signer === null) {
            throw new TabularrUpdateStopped('refused', 'The update feed is not signed by a key this package trusts, so nothing was installed.');
        }
        $accepted = $this->accepted();
        foreach ($keys as $position => $key) {
            if ($position > $signer && isset($accepted[self::fingerprint($key)])) {
                throw new TabularrUpdateStopped('refused', 'The update feed is signed with a key that was replaced, so nothing was installed.');
            }
        }
        $list = json_decode($payload, true, 32);
        $issued = is_array($list) && is_string($list['issued'] ?? null) ? $list['issued'] : '';
        $fingerprint = self::fingerprint($keys[$signer]);
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $issued) !== 1) {
            throw new TabularrUpdateStopped('refused', 'The update feed does not say when it was signed, so nothing was installed.');
        }
        if (strcmp($issued, $accepted[$fingerprint] ?? '') < 0) {
            throw new TabularrUpdateStopped('refused', 'The update feed is older than one this updater already accepted, so nothing was installed.');
        }
        $accepted[$fingerprint] = $issued;
        @mkdir($this->paths['state'], 0o700, true);
        $record = $this->paths['state'] . '/accepted.json';
        if (@file_put_contents($record . '.new', json_encode($accepted, JSON_UNESCAPED_SLASHES)) === false || !@rename($record . '.new', $record)) {
            throw new TabularrUpdateStopped('failed', 'The updater could not record the feed it accepted in ' . $this->paths['state'] . ', so nothing was installed.');
        }

        return $payload;
    }

    /** The feed's address from config.json, as the app reads it, or a refusal where checks are off. */
    private function feedAddress(): string
    {
        // The service account owns the data root, so the file is read only within its limit, as
        // whatever it is when it is opened, and never through a link.
        $text = self::readSmall($this->paths['data'] . '/config.json', 4_194_304);
        $config = $text === null ? null : json_decode($text, true, 64);
        $global = is_array($config) && is_array($config['global_config'] ?? null) ? $config['global_config'] : [];
        $address = trim(is_string($global['updates.feed_url'] ?? null) ? $global['updates.feed_url'] : '');
        if (strtolower($address) === 'off') {
            throw new TabularrUpdateStopped('refused', 'Update checks are off, because updates.feed_url in config.json is off, so nothing was installed.');
        }
        if ($address !== '' && preg_match('~^https://~i', $address) !== 1) {
            throw new TabularrUpdateStopped('refused', 'The update feed in config.json is not an HTTPS address, so nothing was installed.');
        }

        return $address !== '' ? $address : self::FEED;
    }

    /** @return array<string, string> The newest issue time accepted from each key, by fingerprint. */
    private function accepted(): array
    {
        $record = $this->paths['state'] . '/accepted.json';
        if (!file_exists($record)) {
            return [];
        }
        $accepted = json_decode((string) @file_get_contents($record), true, 4);
        if (!is_array($accepted) || array_filter($accepted, is_string(...)) !== $accepted) {
            throw new TabularrUpdateStopped('failed', "The updater's record of accepted feeds in {$record} cannot be read, so nothing was installed.");
        }

        return $accepted;
    }

    /** @return list<string> The release keys the package installed, as OpenSSH's key blobs, oldest first. */
    private function keys(): array
    {
        $header = pack('N', strlen(self::KEY_TYPE)) . self::KEY_TYPE . pack('N', 32);
        $keys = [];
        foreach (@file($this->paths['program'] . '/src/Updates/release-signing-keys.txt', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $parts = preg_split('/\s+/', trim($line), 3) ?: [];
            $blob = ($parts[0] ?? '') === self::KEY_TYPE ? base64_decode($parts[1] ?? '', true) : false;
            if (is_string($blob) && strlen($blob) === strlen($header) + 32 && str_starts_with($blob, $header)) {
                $keys[] = $blob;
            }
        }

        return $keys;
    }

    /** Whether an OpenSSH signature, SSHSIG, is the key's over the message for the feed's namespace. */
    private static function verifies(string $base64, string $message, string $key): bool
    {
        $bytes = strlen($base64) <= 2048 ? base64_decode($base64, true) : false;
        $start = 'SSHSIG' . pack('N', 1);
        $fields = is_string($bytes) && str_starts_with($bytes, $start) ? self::fields(substr($bytes, strlen($start))) : [];
        $inner = count($fields) === 5 ? self::fields($fields[4]) : [];
        if (count($inner) !== 2 || $inner[0] !== self::KEY_TYPE || strlen($inner[1]) !== 64 || !hash_equals($key, $fields[0])
            || $fields[1] !== self::SIGNATURE_NAMESPACE || !in_array($fields[3], ['sha256', 'sha512'], true)) {
            return false;
        }
        $field = static fn(string $value): string => pack('N', strlen($value)) . $value;
        $signed = 'SSHSIG' . $field($fields[1]) . $field($fields[2]) . $field($fields[3]) . $field(hash($fields[3], $message, true));
        $pem = "-----BEGIN PUBLIC KEY-----\n" . base64_encode(self::DER_PREFIX . substr($key, -32)) . "\n-----END PUBLIC KEY-----\n";

        return openssl_verify($signed, $inner[1], $pem, 0) === 1;
    }

    /** @return list<string> The length-prefixed fields the bytes are made of, or none when they are not. */
    private static function fields(string $bytes): array
    {
        $fields = [];
        while ($bytes !== '') {
            $length = strlen($bytes) >= 4 ? unpack('N', $bytes) : false;
            $length = is_array($length) && is_int($length[1] ?? null) ? $length[1] : PHP_INT_MAX;
            if ($length > strlen($bytes) - 4) {
                return [];
            }
            $fields[] = substr($bytes, 4, $length);
            $bytes = substr($bytes, 4 + $length);
        }

        return $fields;
    }

    private static function fingerprint(string $key): string
    {
        return 'SHA256:' . rtrim(base64_encode(hash('sha256', $key, true)), '=');
    }

    /** The kind of package that installed Tabularr, which names the release's file: deb, rpm, or arch. */
    private function packageKind(): string
    {
        return match (true) {
            str_contains(($this->run)(['dpkg-query', '-W', '-f=${Status}', 'tabularr'])[1], 'install ok installed') => 'deb',
            ($this->run)(['rpm', '-q', 'tabularr'])[0] === 0                                                       => 'rpm',
            ($this->run)(['pacman', '-Q', 'tabularr'])[0] === 0                                                    => 'arch',
            default => throw new TabularrUpdateStopped('failed', 'No package manager this updater knows installed Tabularr, so nothing was installed.'),
        };
    }

    /**
     * The command that installs the release: from the package repository where it offers that
     * version, and from the checked download otherwise.
     *
     * @param array{url: string, sha256: string, size: int} $file
     * @return list<string>
     */
    private function installCommand(string $kind, string $version, array $file): array
    {
        // The packages name a pre-release with `~`, which sorts it before the release it leads to.
        $packaged = str_replace('-', '~', $version);
        if ($kind === 'deb') {
            ($this->run)(['apt-get', 'update']);
            $apt = ['apt-get', 'install', '-y', '-o', 'DPkg::Lock::Timeout=300', '-o', 'Dpkg::Options::=--force-confdef', '-o', 'Dpkg::Options::=--force-confold'];
            $policy = ($this->run)(['apt-cache', 'policy', 'tabularr'])[1];

            return preg_match('/^\s*(?:\*\*\* )?' . preg_quote($packaged, '/') . '\s/m', $policy) === 1
                ? [...$apt, 'tabularr=' . $packaged]
                : [...$apt, $this->checkedDownload($version, $file, '.deb')];
        }
        if ($kind === 'rpm' && is_file($this->paths['bin'] . '/dnf')) {
            $offered = ($this->run)(['dnf', '-q', '--refresh', 'repoquery', 'tabularr-' . $packaged]);

            return $offered[0] === 0 && trim($offered[1]) !== ''
                ? ['dnf', '-y', 'install', 'tabularr-' . $packaged]
                : ['dnf', '-y', 'install', $this->checkedDownload($version, $file, '.rpm')];
        }
        if ($kind === 'rpm') {
            return ['zypper', '--non-interactive', 'install', $this->checkedDownload($version, $file, '.rpm')];
        }

        return ['pacman', '-U', '--noconfirm', $this->checkedDownload($version, $file, '.pkg.tar.zst')];
    }

    /**
     * The release's file, downloaded into the folder only root can write and kept only when its
     * SHA-256 is the one the feed names.
     *
     * @param array{url: string, sha256: string, size: int} $file
     */
    private function checkedDownload(string $version, array $file, string $extension): string
    {
        $target = $this->cacheFile('Tabularr.' . preg_replace('/[^A-Za-z0-9.~-]/', '_', $version) . $extension);
        $installed = $this->installedVersion();
        // The time, which the app reads as a sign that the updater is still at work.
        $alive = function () use ($installed): void {
            $this->say($installed, 'started', gmdate('Y-m-d\\TH:i:s\\Z'));
        };
        $problem = ($this->fetch)($file['url'], $target . '.part', $file['size'] + 1_048_576, self::FILE_SECONDS, $alive);
        if ($problem === self::STOOD_STILL) {
            throw new TabularrUpdateStopped('failed', "The download of Tabularr {$version} stood still for a minute, so it was stopped and nothing was installed."
                . ' Check the connection of this computer to the internet, and then choose Install Update again.');
        }
        if ($problem !== null) {
            throw new TabularrUpdateStopped('failed', "Downloading {$version} failed: {$problem}");
        }
        $actual = (string) @hash_file('sha256', $target . '.part');
        if (!hash_equals($file['sha256'], $actual)) {
            @unlink($target . '.part');
            throw new TabularrUpdateStopped('refused', "The downloaded file of {$version} does not match the SHA-256 the update feed names"
                . " (expected {$file['sha256']}, got {$actual}). It was deleted, and nothing was installed.");
        }
        rename($target . '.part', $target);

        return $target;
    }

    /** A path in the download folder, which is made for root alone before anything is written to it. */
    private function cacheFile(string $name): string
    {
        @mkdir($this->paths['cache'], 0o700, true);
        @chmod($this->paths['cache'], 0o700);

        return $this->paths['cache'] . '/' . $name;
    }

    /** Starts the service again where the update stopped it and the package did not start it. */
    private function keepRunning(): void
    {
        if (($this->run)(['systemctl', 'is-active', '--quiet', 'tabularr.service'])[0] !== 0) {
            ($this->run)(['systemctl', 'start', 'tabularr.service']);
        }
    }

    /** Writes the outcome under another name first, so the app never reads half of it. */
    private function say(string $installed, string $outcome, string $detail): void
    {
        $file = $this->paths['outcomes'] . '/outcome-' . preg_replace('/[^A-Za-z0-9._-]/', '_', $installed) . '.txt';
        @file_put_contents($file . '.new', $outcome . "\n" . $detail . "\n" . ($this->token === '' ? '' : $this->token . "\n"));
        @chmod($file . '.new', 0o644);
        @rename($file . '.new', $file);
        fwrite(STDOUT, $outcome . ($detail === '' ? '' : ': ' . $detail) . "\n");
    }

    /** The order of two versions by their numbers, as the app's AppVersion::compare() orders them. */
    public static function compare(string $a, string $b): int
    {
        $core = static function (string $version): array {
            $parts = explode('.', (string) preg_replace('/[-+].*$/', '', ltrim(trim($version), 'vV')));
            $segment = static fn(string $raw): int => ctype_digit($raw) && strlen($raw) <= 9 ? (int) $raw : 0;

            return array_map($segment, [$parts[0] ?? '', $parts[1] ?? '', $parts[2] ?? '', $parts[3] ?? '']);
        };

        return $core($a) <=> $core($b);
    }

    /** The last lines of a program's output, short enough for the Updates card. */
    private static function tail(string $output): string
    {
        $lines = array_slice(array_filter(array_map(trim(...), explode("\n", $output))), -4);

        return mb_substr(implode(' ', $lines), -600);
    }

    /**
     * Downloads over HTTPS alone, with the certificate checked, and stops past the size, past the
     * time it may have, where `$seconds` is not 0, and once it stands still for a minute.
     *
     * @param (Closure(): void)|null $alive Called every {@see ALIVE_SECONDS} while it is at work.
     */
    private static function download(string $url, string $target, int $maxBytes, int $seconds, ?Closure $alive = null): ?string
    {
        $handle = @fopen($target, 'wb');
        if ($handle === false) {
            return 'it could not be written to ' . $target;
        }
        $tooLarge = false;
        $saidAt = time();
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_FILE => $handle, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5,
            CURLOPT_PROTOCOLS_STR => 'https', CURLOPT_REDIR_PROTOCOLS_STR => 'https',
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FAILONERROR => true,
            CURLOPT_CONNECTTIMEOUT => 30, CURLOPT_TIMEOUT => $seconds, CURLOPT_USERAGENT => 'Tabularr-Updater',
            CURLOPT_LOW_SPEED_LIMIT => self::STALL_BYTES_PER_SECOND, CURLOPT_LOW_SPEED_TIME => self::STALL_SECONDS,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => static function ($curl, int $total, int $received) use ($maxBytes, &$tooLarge, $alive, &$saidAt): int {
                $tooLarge = $received > $maxBytes;
                if ($alive !== null && time() - $saidAt >= self::ALIVE_SECONDS) {
                    $saidAt = time();
                    $alive();
                }

                return $tooLarge ? 1 : 0;
            },
        ]);
        $done = curl_exec($curl);
        $error = curl_error($curl);
        $stoodStill = curl_errno($curl) === CURLE_OPERATION_TIMEDOUT && (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE) > 0;
        fclose($handle);

        return match (true) {
            $done === true => null,
            $tooLarge      => 'it is larger than the ' . self::megabytes($maxBytes) . ' MB it may be, so the download was stopped',
            $stoodStill    => self::STOOD_STILL,
            $error !== ''  => $error,
            default        => 'the download failed',
        };
    }

    /** A size in whole megabytes, rounded up, for a sentence. */
    private static function megabytes(int $bytes): string
    {
        return (string) (int) ceil($bytes / 1_048_576);
    }

    /**
     * @param list<string> $command
     * @return array{int, string}
     */
    private static function execute(array $command): array
    {
        $environment = ['PATH' => '/usr/sbin:/usr/bin:/sbin:/bin', 'LC_ALL' => 'C', 'DEBIAN_FRONTEND' => 'noninteractive', 'HOME' => '/root'];
        $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, '/', $environment);
        if ($process === false) {
            return [127, ''];
        }
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fwrite(STDOUT, $output === '' || str_ends_with($output, "\n") ? $output : $output . "\n");

        return [proc_close($process), $output];
    }
}

/** Why the updater stopped before it installed anything, or why the install did not finish. */
final class TabularrUpdateStopped extends RuntimeException
{
    /** @param 'refused'|'failed' $outcome */
    public function __construct(public readonly string $outcome, string $reason)
    {
        parent::__construct($reason);
    }
}

if ((get_included_files()[0] ?? '') === __FILE__) {
    exit(new TabularrRootUpdater()->run());
}
