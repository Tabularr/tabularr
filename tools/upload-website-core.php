<?php

declare(strict_types=1);

use App\Updates\UpdateSigningKeys;
use FeedbackSite\Host\FeedbackConfig;
use FeedbackSite\Inbox\SessionFile;
use FeedbackSite\Limits\Ledger;
use FeedbackSite\Release\FeedbackTree;
use PresetSite\Host\HostCheck;
use PresetSite\Host\HostConfig;
use Site\Http\Response;
use Site\Release\ReleaseState;
use Site\Release\ShellPrint;

/**
 * One of the three websites: its builder, what it keeps on the host, and what its host must run.
 */
enum UploadSite: string
{
    /**
     * The classes of the three websites that this command reads. They come through `autoload-dev` in
     * `composer.json`, so a `vendor/` installed before a website's classes came lacks them.
     *
     * @var list<class-string>
     */
    public const array CLASSES = [HostCheck::class, HostConfig::class, FeedbackConfig::class, SessionFile::class, Ledger::class, FeedbackTree::class, Response::class, ReleaseState::class, ShellPrint::class, UpdateSigningKeys::class];

    /**
     * Why this checkout cannot run the command, or null when it can: a `vendor/` older than the classes
     * the command needs would otherwise stop it with PHP's own error in the middle of a step.
     *
     * @param callable(string): bool $exists Whether a class loads, `class_exists` but for tests.
     */
    public static function setupProblem(string $repository, callable $exists): ?string
    {
        $missing = array_find(self::CLASSES, static fn(string $class): bool => !$exists($class));

        return $missing === null ? null : "Run composer install in {$repository} and then this command again, because its vendor/ was installed before the class {$missing} that this command needs.";
    }

    case Site     = 'site';
    case Presets  = 'presets';
    case Feedback = 'feedback';

    /** The address people know it by, for the lines this command prints. */
    public function title(): string
    {
        return match ($this) {
            self::Site     => 'tabularr.com',
            self::Presets  => 'presets.tabularr.com',
            self::Feedback => 'feedback.tabularr.com',
        };
    }

    /**
     * The builder's command, which writes a tree into `$out`.
     *
     * @return list<string>
     */
    public function builder(string $repository, string $out, string $webRoot, bool $preview): array
    {
        $script = match ($this) {
            self::Site     => 'site/bin/build-release.php',
            self::Presets  => 'presets/bin/build.php',
            self::Feedback => 'feedback/bin/build.php',
        };

        return [PHP_BINARY, $repository . '/' . $script, '--out=' . $out, '--web-root=' . $webRoot, ...($preview ? ['--preview'] : [])];
    }

    /**
     * The folders the website writes on the host, which no upload carries or replaces.
     *
     * @return list<string>
     */
    public function kept(): array
    {
        return match ($this) {
            self::Site     => [],
            self::Presets  => [HostConfig::FOLDER],
            self::Feedback => ['state', FeedbackConfig::FOLDER],
        };
    }

    /** The oldest PHP the website runs on, from the website's own source. */
    public function phpFloor(string $repository): string
    {
        if ($this !== self::Site) {
            return $this === self::Presets ? HostCheck::PHP_FLOOR : FeedbackTree::PHP_FLOOR;
        }
        $composer = json_decode((string) file_get_contents($repository . '/site/composer.json'), true);
        $require  = is_array($composer) && is_array($composer['require'] ?? null) ? $composer['require'] : [];

        return preg_match('/^>=\s*(\d+\.\d+\.\d+)$/D', (string) ($require['php'] ?? ''), $match) === 1 ? $match[1] : '';
    }

    /**
     * The extensions the web server's PHP needs. Accounts on the preset website need more.
     *
     * @return list<string>
     */
    public function extensions(string $repository, bool $accounts): array
    {
        if ($this === self::Presets) {
            return $accounts ? HostCheck::EXTENSIONS : [];
        }
        if ($this === self::Feedback) {
            return FeedbackTree::EXTENSIONS;
        }
        $composer = json_decode((string) file_get_contents($repository . '/site/composer.json'), true);
        $require  = is_array($composer) && is_array($composer['require'] ?? null) ? $composer['require'] : [];

        return array_values(array_map(static fn(string $name): string => substr($name, 4), array_filter(array_keys($require), static fn(int|string $name): bool => str_starts_with((string) $name, 'ext-'))));
    }

    /**
     * Paths the live website must not serve, because they lie outside its web root. The feedback
     * website's state folder holds the ledger of sends and the Inbox's sign-ins, and both are named.
     *
     * @return list<string>
     */
    public function unserved(): array
    {
        return match ($this) {
            self::Site     => ['/composer.json', '/data/release.json'],
            self::Presets  => ['/private/config.json', '/src/PresetApp.php', '/database/001-accounts.sql', '/.user.ini'],
            self::Feedback => ['/state/' . Ledger::FILE, '/state/' . SessionFile::FILE, '/' . FeedbackConfig::FILE, '/src/FeedbackApp.php', '/database/001-messages.sql', '/.user.ini'],
        };
    }
}

/**
 * The maintainer's file that names each website's host, account, and folders. It holds no secret.
 */
final readonly class UploadConfig
{
    /** A host, a user, or a folder may hold these alone, so a remote command needs no quoting. */
    public const string SAFE = '~^(?!-)[A-Za-z0-9._@+:=,/-]+$~D';

    /**
     * @param list<string> $sshOptions Options for ssh before the host, such as `-F` and a file for a lab.
     * @param list<string> $runtimes   Folders on this PC that hold pinned runtime files, which tabularr.com keeps.
     */
    public function __construct(
        public UploadSite $site,
        public string $host,
        public int $port,
        public string $user,
        public string $folder,
        public string $uploads,
        public string $webRoot,
        public string $mode,
        public string $url,
        public int $keep,
        public string $ssh,
        public array $sshOptions,
        public string $connect,
        public string $ca,
        public array $runtimes = [],
    ) {}

    /** The same settings, with requests that trust the file of certificate authorities `$ca`, or curl's own store when it is ''. */
    public function withCa(string $ca): self
    {
        return new self($this->site, $this->host, $this->port, $this->user, $this->folder, $this->uploads, $this->webRoot, $this->mode, $this->url, $this->keep, $this->ssh, $this->sshOptions, $this->connect, $ca, $this->runtimes);
    }

    /** The file it is read from when `--config` names none. */
    public static function defaultFile(): string
    {
        $env = getenv('TABULARR_UPLOAD_CONFIG');
        if (is_string($env) && $env !== '') {
            return $env;
        }
        $home = getenv('USERPROFILE') ?: (getenv('HOME') ?: '.');

        return rtrim((string) $home, '/\\') . '/.tabularr/website-upload.json';
    }

    /**
     * The settings of one website, or why the file cannot be used.
     */
    public static function load(string $file, UploadSite $site, string $ca = ''): self|string
    {
        if (!is_file($file)) {
            return "There is no {$file}. Copy tools/upload-website.example.json there and fill it in.";
        }
        $all = json_decode((string) file_get_contents($file), true);
        if (!is_array($all) || !is_array($all['websites'] ?? null)) {
            return "{$file} is not JSON with a websites object.";
        }
        $one = $all['websites'][$site->value] ?? null;
        if (!is_array($one)) {
            return "{$file} names no website {$site->value}.";
        }

        return self::fromArray($site, $one, $ca === '' ? $all : ['ca' => $ca] + $all, $ca !== '');
    }

    /**
     * @param array<array-key, mixed> $one The website's object.
     * @param array<array-key, mixed> $all The whole file, for the settings every website shares.
     * @param bool $shared Whether a key of `$all` wins over the website's own, as `--ca-file` does.
     */
    public static function fromArray(UploadSite $site, array $one, array $all, bool $shared = false): self|string
    {
        $text = static fn(string $key, string $default = ''): string => $shared && is_string($all[$key] ?? null) ? $all[$key] : (is_string($one[$key] ?? null) ? $one[$key] : (is_string($all[$key] ?? null) ? $all[$key] : $default));
        $folder = trim($text('folder'), '/');
        $config = new self(
            $site,
            $text('host'),
            is_int($one['port'] ?? null) ? $one['port'] : 22,
            $text('user'),
            $folder,
            trim($text('uploads', $folder . '.uploads'), '/'),
            $text('web_root', 'public_html'),
            $text('switch', 'symlink'),
            rtrim($text('url'), '/'),
            is_int($one['keep'] ?? null) ? $one['keep'] : 3,
            $text('ssh', PHP_OS_FAMILY === 'Windows' ? (getenv('SystemRoot') ?: 'C:\Windows') . '\System32\OpenSSH\ssh.exe' : 'ssh'),
            array_values(array_filter(is_array($all['ssh_options'] ?? null) ? $all['ssh_options'] : [], is_string(...))),
            $text('connect'),
            $text('ca'),
            array_values(array_filter(is_array($one['runtimes'] ?? null) ? $one['runtimes'] : [], is_string(...))),
        );
        $problem = $config->problem();

        return $problem === null ? $config : "The website {$site->value}: {$problem}";
    }

    /** What is wrong with the settings, or null when they can be used. */
    public function problem(): ?string
    {
        foreach (['host' => $this->host, 'user' => $this->user, 'folder' => $this->folder, 'uploads' => $this->uploads] as $key => $value) {
            if (preg_match(self::SAFE, $value) !== 1 || in_array('..', explode('/', $value), true)) {
                return "{$key} is empty or holds a sign other than letters, digits, and . _ @ + : = , / -, or the folder ..";
            }
        }

        return match (true) {
            preg_match('/^[a-z_]+$/D', $this->webRoot) !== 1                                  => 'web_root is a folder name of small letters, such as public_html.',
            !in_array($this->mode, ['symlink', 'rename'], true)                                => 'switch is symlink or rename.',
            $this->port < 1 || $this->port > 65_535                                            => 'port is a number from 1 to 65535.',
            $this->keep < 1                                                                    => 'keep is 1 or more, so a rollback has a folder to go back to.',
            preg_match('~^https://[a-z0-9.-]+(?::\d+)?$~D', $this->url) !== 1                  => 'url is the website\'s https:// address, such as https://example.com.',
            str_starts_with($this->uploads . '/', $this->folder . '/')                         => 'uploads lies inside folder, which a switch by renames moves away.',
            $this->connect !== '' && preg_match('/^[A-Za-z0-9.:-]+$/D', $this->connect) !== 1 => 'connect is an address, such as 192.0.2.10.',
            $this->ca !== '' && !is_file($this->ca)                                            => "ca names {$this->ca}, which is no file here. It is a file of certificate authorities, such as C:/Program Files/Git/usr/ssl/certs/ca-bundle.crt.",
            default                                                                            => null,
        };
    }

    /** The host part of the address, as a request names it. */
    public function urlHost(): string
    {
        return (string) parse_url($this->url, PHP_URL_HOST);
    }
}

/**
 * The pinned runtime files that a build downloads rather than builds, the Windows zip and the macOS
 * runtime, which tabularr.com keeps for every pin at `runtime/<sha256>/<file>`. A build asks that address
 * after FrankenPHP's release and before this project's release, so a commit can be built whether or not a
 * release was cut and after upstream replaced its file under the same tag. The SHA-256 in the address keeps
 * a rebuilt file of the same name apart from the one an older commit pins, and no upload deletes either.
 */
final readonly class UploadRuntimes
{
    /** The folder under the web root that serves them, and beside the uploads on the host that keeps them. */
    public const string FOLDER = 'runtime';

    /**
     * @param list<array{name: string, asset: string, sha256: string}> $pins    Each file by the name the website
     *        serves it under, the name a build gives it, and its SHA-256.
     * @param list<string>                                             $folders Where this PC keeps them, in order.
     */
    public function __construct(
        public array $pins,
        public array $folders,
    ) {}

    /**
     * The pins of `deploy/frankenphp.json`, looked for in the checkout's build caches and then in `$folders`.
     * A macOS pin that waits for a Mac's build names no file, so it carries nothing.
     *
     * @param list<string> $folders
     */
    public static function fromRepository(string $repository, array $folders): self|string
    {
        $pin  = json_decode((string) @file_get_contents($repository . '/deploy/frankenphp.json'), true);
        $pins = [];
        foreach (['windows', 'macos'] as $platform) {
            $entry = is_array($pin) && is_array($pin[$platform] ?? null) ? $pin[$platform] : [];
            if (isset($entry['pending'])) {
                continue;
            }
            $name   = is_string($entry['published_as'] ?? null) ? $entry['published_as'] : '';
            $asset  = is_string($entry['asset'] ?? null) ? $entry['asset'] : '';
            $sha256 = is_string($entry['sha256'] ?? null) ? $entry['sha256'] : '';
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $name) !== 1 || preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $asset) !== 1 || preg_match('/^[0-9a-f]{64}$/D', $sha256) !== 1) {
                return "deploy/frankenphp.json names no {$platform} runtime by its published_as name, asset, and SHA-256, so no runtime was carried.";
            }
            $pins[] = ['name' => $name, 'asset' => $asset, 'sha256' => $sha256];
        }

        return new self($pins, self::folders($repository, $folders));
    }

    /**
     * The checkout's build caches and `deploy/macos/dist`, then the folders the settings file names.
     *
     * @param list<string> $folders
     * @return list<string>
     */
    public static function folders(string $repository, array $folders): array
    {
        $root = rtrim(str_replace('\\', '/', $repository), '/');

        return [$root . '/deploy/windows/installer/build-cache', $root . '/deploy/macos/build-cache', $root . '/deploy/macos/dist', ...array_map(static fn(string $folder): string => rtrim(str_replace('\\', '/', $folder), '/'), $folders)];
    }

    /**
     * Where the website serves a pin, below its address, and the word the host's script takes for it.
     *
     * @param array{name: string, asset: string, sha256: string} $pin
     */
    public static function path(array $pin): string
    {
        return $pin['sha256'] . '/' . $pin['name'];
    }

    /**
     * Each pinned file on this PC by `path()`, or which are missing and where they were looked for. A file is
     * found under its published name or its asset name, in a folder or one folder below it, and only when
     * its SHA-256 is the pin's.
     *
     * @return array<string, string>|string
     */
    public function locate(): array|string
    {
        $found   = [];
        $missing = [];
        foreach ($this->pins as $pin) {
            $path = null;
            foreach ($this->folders as $folder) {
                $candidates = [];
                foreach ([$pin['name'], $pin['asset']] as $name) {
                    $candidates[] = $folder . '/' . $name;
                    array_push($candidates, ...(glob($folder . '/*/' . $name, GLOB_NOSORT) ?: []));
                }
                foreach ($candidates as $candidate) {
                    if (is_file($candidate) && hash_file('sha256', $candidate) === $pin['sha256']) {
                        $path = $candidate;
                        break 2;
                    }
                }
            }
            if ($path === null) {
                $missing[] = "{$pin['name']} (sha256 {$pin['sha256']})";
            } else {
                $found[self::path($pin)] = $path;
            }
        }
        if ($missing !== []) {
            return 'These pinned runtime files are not on this PC, so nothing was uploaded: ' . implode(', ', $missing) . '. The command looks for each one by its name or the name a build gives it, in '
                . implode(', ', $this->folders) . ', and in each folder one level below them. Copy each file into one of them, or name its folder under "runtimes" in the settings file.';
        }

        return $found;
    }
}

/**
 * Writes a tree into one gzip-compressed tar with the list of its files and their hashes.
 *
 * Every entry carries mode 755 or 644 and user and group 0, so the host sees one shape on every machine.
 */
final class UploadArchive
{
    /** The tree's list of its files, which the host checks before anything goes live. */
    public const string LIST = '.upload.sha256';

    /** What the upload is, at the top of the tree beside the web root. */
    public const string FACTS = '.upload.json';

    /**
     * The files of a tree by their path in it, hidden files included, sorted.
     *
     * @return array<string, string> Each local file by its path in the tree.
     */
    public static function files(string $tree): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tree, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS));
        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile()) {
                $files[substr(str_replace('\\', '/', $file->getPathname()), strlen(rtrim(str_replace('\\', '/', $tree), '/')) + 1)] = $file->getPathname();
            }
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    /** Why a path cannot travel in the list the host checks, or null when it can. */
    public static function pathProblem(string $path): ?string
    {
        return preg_match('~^[A-Za-z0-9._@+=,() -]+(?:/[A-Za-z0-9._@+=,() -]+)*$~D', $path) === 1 && !in_array('..', explode('/', $path), true)
            ? null
            : "{$path} has a name the host's check cannot read. Rename it in the website's source.";
    }

    /**
     * Writes the archive and answers its SHA-256 and size.
     *
     * @param array<string, mixed> $facts What `.upload.json` says.
     * @return array{sha256: string, size: int, files: int}
     */
    public static function write(string $tree, string $archive, array $facts): array
    {
        $files = self::files($tree);
        $extra = [self::FACTS => json_encode($facts, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"];
        $list  = '';
        foreach ($files as $path => $source) {
            $list .= hash_file('sha256', $source) . '  ' . $path . "\n";
        }
        foreach ($extra as $path => $content) {
            $list .= hash('sha256', $content) . '  ' . $path . "\n";
        }
        $extra[self::LIST] = $list;

        $out = gzopen($archive, 'wb6');
        if ($out === false) {
            throw new RuntimeException("{$archive} cannot be written.");
        }
        $folders = [];
        foreach ([...array_keys($files), ...array_keys($extra)] as $path) {
            $parts = explode('/', $path);
            for ($i = 1, $n = count($parts); $i < $n; $i++) {
                $folders[implode('/', array_slice($parts, 0, $i))] = true;
            }
        }
        ksort($folders, SORT_STRING);
        // A file keeps the time it was built, so a web server's ETag and Last-Modified change with it.
        $now = time();
        foreach (array_keys($folders) as $folder) {
            self::entry($out, (string) $folder, 0o755, 0, '5', $now);
        }
        foreach ($files as $path => $source) {
            $size = (int) filesize($source);
            self::entry($out, $path, 0o644, $size, '0', (int) filemtime($source));
            $in = fopen($source, 'rb');
            if ($in === false) {
                throw new RuntimeException("{$source} cannot be read.");
            }
            while (!feof($in)) {
                gzwrite($out, (string) fread($in, 1_048_576));
            }
            fclose($in);
            self::pad($out, $size);
        }
        foreach ($extra as $path => $content) {
            self::entry($out, $path, 0o644, strlen($content), '0', $now);
            gzwrite($out, $content);
            self::pad($out, strlen($content));
        }
        gzwrite($out, str_repeat("\0", 1024));
        gzclose($out);

        return ['sha256' => (string) hash_file('sha256', $archive), 'size' => (int) filesize($archive), 'files' => count($files) + 1];
    }

    /**
     * Writes one ustar header, with a pax record before it when the name is too long for ustar.
     *
     * @param resource $out
     */
    private static function entry($out, string $name, int $mode, int $size, string $type, int $time): void
    {
        $prefix = '';
        $short  = $name;
        if (strlen($name) > 100) {
            $cut = strrpos(substr($name, 0, 155), '/');
            if ($cut !== false && strlen($name) - $cut - 1 <= 100) {
                $prefix = substr($name, 0, $cut);
                $short  = substr($name, $cut + 1);
            } else {
                $record = self::paxRecord('path', $name);
                self::header($out, 'PaxHeader/' . substr(basename($name), 0, 80), '', 0o644, strlen($record), 'x', $time);
                gzwrite($out, $record);
                self::pad($out, strlen($record));
                $short = substr($name, -100);
            }
        }
        self::header($out, $short, $prefix, $mode, $size, $type, $time);
    }

    /** One pax record, whose leading number counts its own digits too. */
    private static function paxRecord(string $key, string $value): string
    {
        $body   = ' ' . $key . '=' . $value . "\n";
        $length = strlen($body) + 1;
        while (strlen((string) $length) + strlen($body) !== $length) {
            $length = strlen((string) $length) + strlen($body);
        }

        return $length . $body;
    }

    /**
     * @param resource $out
     */
    private static function header($out, string $name, string $prefix, int $mode, int $size, string $type, int $time): void
    {
        $header = str_pad($name, 100, "\0")
            . sprintf('%07o', $mode) . "\0"
            . sprintf('%07o', 0) . "\0"
            . sprintf('%07o', 0) . "\0"
            . sprintf('%011o', $size) . "\0"
            . sprintf('%011o', $time) . "\0"
            . '        '
            . $type
            . str_repeat("\0", 100)
            . "ustar\0" . '00'
            . str_pad('', 32, "\0")
            . str_pad('', 32, "\0")
            . str_repeat("\0", 16)
            . str_pad($prefix, 155, "\0")
            . str_repeat("\0", 12);
        $sum    = array_sum(unpack('C*', $header) ?: []);
        $header = substr_replace($header, sprintf('%06o', $sum) . "\0 ", 148, 8);
        gzwrite($out, $header);
    }

    /**
     * @param resource $out
     */
    private static function pad($out, int $size): void
    {
        $rest = $size % 512;
        if ($rest !== 0) {
            gzwrite($out, str_repeat("\0", 512 - $rest));
        }
    }
}

/**
 * Runs commands on the website's host over Windows' own OpenSSH, or prints them under `--dry-run`.
 */
final class UploadHost
{
    /** The host's half of the command, sent on standard input each time. */
    public const string SCRIPT = __DIR__ . '/upload-website-remote.sh';

    /** @var list<string> Each line printed instead of run, under `--dry-run`. */
    public array $printed = [];

    public function __construct(
        private readonly UploadConfig $config,
        private readonly bool $dryRun,
    ) {}

    /**
     * The ssh command that runs `$remote` on the host. BatchMode keeps it from ever asking for a password.
     *
     * @return list<string>
     */
    public function ssh(string $remote): array
    {
        return [
            $this->config->ssh,
            ...$this->config->sshOptions,
            '-o', 'BatchMode=yes',
            '-o', 'ConnectTimeout=20',
            '-o', 'ServerAliveInterval=15',
            '-o', 'ServerAliveCountMax=4',
            '-p', (string) $this->config->port,
            $this->config->user . '@' . $this->config->host,
            $remote,
        ];
    }

    /**
     * One subcommand of the host's script, and its output lines.
     *
     * @param list<string> $arguments Each checked against `UploadConfig::SAFE`.
     * @return array{code: int, lines: list<string>}
     */
    public function script(string $action, array $arguments = []): array
    {
        $words = [$action, $this->config->folder, $this->config->uploads, $this->config->webRoot, $this->config->mode, implode(',', $this->config->site->kept()) ?: 'none', ...$arguments];
        foreach ($words as $word) {
            if (preg_match(UploadConfig::SAFE, $word) !== 1) {
                throw new InvalidArgumentException("{$word} cannot travel to the host unquoted.");
            }
        }

        return $this->run($this->ssh('sh -s -- ' . implode(' ', $words)), self::SCRIPT);
    }

    /**
     * Sends a local file to `$path` on the host, as the file's bytes on standard input.
     *
     * @return array{code: int, lines: list<string>}
     */
    public function send(string $file, string $path): array
    {
        $result = $this->run($this->ssh($this->sendCommand($path)), $file);
        if ($result['code'] !== 0 && $result['code'] !== 255) {
            // What arrived of a send that failed, as on a full disk, would hold that room until the next stage.
            $this->command('rm -f ' . $path);
        }

        return $result;
    }

    /**
     * The host's command that takes a file, an archive or a runtime, on standard input. It first removes
     * what earlier sends of either left that has not grown for two minutes, so a broken send never keeps
     * the room the next one needs.
     */
    public function sendCommand(string $path): string
    {
        if (preg_match(UploadConfig::SAFE, $path) !== 1) {
            throw new InvalidArgumentException("{$path} cannot travel to the host unquoted.");
        }
        $incoming = dirname($path);

        // Only the archive is private. The folders above it stay 755, or the web server cannot reach the tree.
        return 'mkdir -p -m 755 ' . dirname($path, 2) . ' && umask 077 && mkdir -p ' . $incoming
            . " && { find {$incoming} -maxdepth 1 -name '*.part' -mmin +2 -exec rm -f {} + ; cat > {$path}; }";
    }

    /**
     * Runs a plain command on the host, whose words were checked by the caller.
     *
     * @return array{code: int, lines: list<string>}
     */
    public function command(string $remote): array
    {
        return $this->run($this->ssh($remote), null);
    }

    /**
     * @param list<string> $command
     * @return array{code: int, lines: list<string>}
     */
    private function run(array $command, ?string $stdin): array
    {
        if ($this->dryRun) {
            $this->printed[] = '  ' . implode(' ', array_map(static fn(string $word): string => preg_match('/[\s"]/', $word) === 1 ? '"' . $word . '"' : $word, $command))
                . ($stdin === null ? '' : ' < ' . ($stdin === self::SCRIPT ? 'tools/upload-website-remote.sh' : $stdin));

            return ['code' => 0, 'lines' => []];
        }
        // One pipe for both streams, so a host that writes much to either never waits on the other.
        $process = proc_open($command, [0 => $stdin === null ? ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'] : ['file', $stdin, 'rb'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        if (!is_resource($process)) {
            return ['code' => 255, 'lines' => ['ssh could not be started: ' . $this->config->ssh]];
        }
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code  = proc_close($process);
        $lines = array_values(array_filter(explode("\n", str_replace("\r", '', $output)), static fn(string $line): bool => trim($line) !== ''));

        return ['code' => $code, 'lines' => array_map(UploadText::plain(...), $lines)];
    }
}

/**
 * Keeps what a host or a page sends to the terminal to plain printable letters.
 */
final class UploadText
{
    public static function plain(string $line): string
    {
        return (string) preg_replace('/[^\x20-\x7E]/', '?', $line);
    }
}

/**
 * Reads the live website once, over HTTPS, as a visitor would.
 */
final readonly class UploadLiveCheck
{
    /** The start of the one line of a check that reached nothing, which no rollback can mend. */
    public const string UNREAD = 'The live website could not be read from this computer.';

    /**
     * @param (Closure(string): array{status: int, headers: array<string, list<string>>, body: string, error: string})|null $fetcher
     *        Answers in place of the network, for tests.
     */
    public function __construct(
        private UploadConfig $config,
        private ?Closure $fetcher = null,
    ) {}

    /**
     * One answer, without following a redirect. Each header keeps every copy the answer carried, in order,
     * because a host may add a second copy of a header that the website sent, as Hostinger adds a second
     * Content-Security-Policy.
     *
     * @return array{status: int, headers: array<string, list<string>>, body: string, error: string}
     */
    public function fetch(string $url): array
    {
        if ($this->fetcher !== null) {
            return ($this->fetcher)($url);
        }
        $headers = [];
        $curl    = curl_init($url);
        if ($curl === false) {
            return ['status' => 0, 'headers' => [], 'body' => '', 'error' => 'a bad URL'];
        }
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS_STR  => 'http,https',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_USERAGENT      => 'Tabularr website upload check',
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $handle, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))][] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
        if ($this->config->connect !== '') {
            $host = $this->config->urlHost();
            curl_setopt($curl, CURLOPT_CONNECT_TO, ["{$host}:443:{$this->config->connect}:443", "{$host}:80:{$this->config->connect}:80"]);
        }
        if ($this->config->ca !== '') {
            curl_setopt($curl, CURLOPT_CAINFO, $this->config->ca);
        }
        $body = curl_exec($curl);

        return ['status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'headers' => $headers, 'body' => is_string($body) ? $body : '', 'error' => curl_error($curl)];
    }

    /**
     * The status and headers of one address, without its body, which for a runtime is hundreds of megabytes.
     *
     * @return array{status: int, headers: array<string, list<string>>, body: string, error: string}
     */
    public function head(string $url): array
    {
        if ($this->fetcher !== null) {
            return ($this->fetcher)($url);
        }
        $headers = [];
        $curl    = curl_init($url);
        if ($curl === false) {
            return ['status' => 0, 'headers' => [], 'body' => '', 'error' => 'a bad URL'];
        }
        curl_setopt_array($curl, [
            CURLOPT_NOBODY         => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS_STR  => 'http,https',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_USERAGENT      => 'Tabularr website upload check',
            CURLOPT_HEADERFUNCTION => static function (CurlHandle $handle, string $line) use (&$headers): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $headers[strtolower(trim($parts[0]))][] = trim($parts[1]);
                }

                return strlen($line);
            },
        ]);
        if ($this->config->connect !== '') {
            $host = $this->config->urlHost();
            curl_setopt($curl, CURLOPT_CONNECT_TO, ["{$host}:443:{$this->config->connect}:443"]);
        }
        if ($this->config->ca !== '') {
            curl_setopt($curl, CURLOPT_CAINFO, $this->config->ca);
        }
        curl_exec($curl);

        return ['status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), 'headers' => $headers, 'body' => '', 'error' => curl_error($curl)];
    }

    /**
     * Reads the address of each pinned runtime, a line that starts with ok or FAIL for each.
     *
     * @param list<array{name: string, asset: string, sha256: string}> $pins
     * @return list<string>
     */
    public function runtimes(array $pins): array
    {
        $lines = [];
        foreach ($pins as $pin) {
            $url    = $this->config->url . '/' . UploadRuntimes::FOLDER . '/' . UploadRuntimes::path($pin);
            $answer = $this->head($url);
            $lines[] = match (true) {
                $answer['status'] === 0   => 'FAIL  ' . self::failure($url, $answer['error']),
                $answer['status'] === 200 => "ok    {$url} is served, " . self::header($answer, 'content-length') . ' bytes.',
                default                   => "FAIL  {$url} answers HTTP {$answer['status']}, so a build cannot download it from the website.",
            };
        }

        return $lines;
    }

    /**
     * The host's PHP as the probe file reported it, or why it could not be read. `$status` is the HTTP status.
     *
     * @param-out int $status
     * @return array{php: string, extensions: array<string, bool>}|string
     */
    public function probe(string $name, ?int &$status = null): array|string
    {
        $answer = $this->fetch($this->config->url . '/' . $name);
        $status = $answer['status'];
        $data   = json_decode($answer['body'], true);
        if ($answer['status'] !== 200 || !is_array($data) || !is_string($data['php'] ?? null)) {
            return $answer['status'] === 0
                ? self::failure($this->config->url . '/' . $name, $answer['error']) . ' The PHP of the web server is not known, so nothing was switched.'
                : $this->config->url . '/' . $name . ' answered HTTP ' . $answer['status'] . ', so the PHP of the web server is not known.';
        }
        $extensions = [];
        foreach (is_array($data['extensions'] ?? null) ? $data['extensions'] : [] as $key => $on) {
            $extensions[(string) $key] = $on === true;
        }

        return ['php' => $data['php'], 'extensions' => $extensions];
    }

    /**
     * Reads the live website and answers each finding, a line that starts with ok or FAIL.
     *
     * @param string $tree The tree that went live, whose files the host must now serve, or '' to skip that.
     * @return list<string>
     */
    public function check(string $tree): array
    {
        $lines = [];
        $say   = static function (bool $good, string $text) use (&$lines): void {
            $lines[] = ($good ? 'ok    ' : 'FAIL  ') . $text;
        };
        $url  = $this->config->url;
        $home = $this->fetch($url . '/');
        if ($home['status'] === 0) {
            // Nothing reached the website, so no line after this one would say anything about it.
            return ['FAIL  ' . self::UNREAD . ' ' . self::failure($url . '/', $home['error'])];
        }
        $say($home['status'] === 200, "{$url}/ answers HTTP {$home['status']} over HTTPS with a certificate that is valid for it.");

        $plain = $this->fetch('http://' . $this->config->urlHost() . '/');
        $to    = self::header($plain, 'location');
        $say(in_array($plain['status'], [301, 302, 307, 308], true) && str_starts_with($to, 'https://' . $this->config->urlHost()), 'http:// leads to https://' . ($plain['status'] === 0 ? ' (' . UploadText::plain($plain['error']) . ')' : ", with HTTP {$plain['status']}") . '.');

        $known = $this->fetch($url . '/.well-known/tabularr-upload-check');
        $say(!in_array($known['status'], [0, 403], true) && $known['status'] < 500, "/.well-known/ is let through, with HTTP {$known['status']}.");
        foreach (['/.htaccess', '/.tabularr-upload-check'] as $hidden) {
            $answer = $this->fetch($url . $hidden);
            $say($answer['status'] === 403, "{$hidden} is refused, with HTTP {$answer['status']}.");
        }
        foreach ($this->config->site->unserved() as $path) {
            $answer = $this->fetch($url . $path);
            $say(in_array($answer['status'], [403, 404], true), "{$path} is not served, with HTTP {$answer['status']}.");
        }

        $say(self::header($home, 'x-content-type-options') === 'nosniff', 'The home page sends X-Content-Type-Options: nosniff.');
        array_push($lines, ...self::policyLines($home['headers']['content-security-policy'] ?? []));
        $say(self::header($home, 'referrer-policy') === 'strict-origin-when-cross-origin', 'The home page sends Referrer-Policy: strict-origin-when-cross-origin.');
        $say(str_starts_with(self::header($home, 'strict-transport-security'), 'max-age='), 'The home page sends Strict-Transport-Security.');
        $style = $this->fetch($url . '/assets/site.css');
        $say($style['status'] === 200 && self::header($style, 'x-content-type-options') === 'nosniff', "/assets/site.css answers HTTP {$style['status']} with X-Content-Type-Options: nosniff.");
        $local = $tree === '' ? null : $tree . '/' . $this->config->webRoot . '/assets/site.css';
        if ($local !== null && is_file($local)) {
            // A CDN may serve the stylesheet before for a while, since it carries no Cache-Control.
            $lines[] = hash('sha256', $style['body']) === hash_file('sha256', $local)
                ? 'ok    /assets/site.css is the uploaded one.'
                : 'note  /assets/site.css is not the uploaded one yet. A CDN in front of the host may still hold the one before.';
        }

        if ($this->config->site === UploadSite::Site) {
            $feed = $this->fetch($url . '/updates.json');
            $problem = $feed['status'] === 200 ? SignedFeedFile::problem($feed['body'], UpdateSigningKeys::fromFile()) : "it answers HTTP {$feed['status']}";
            $say($problem === null, '/updates.json is signed by a release key' . ($problem === null ? '.' : ': ' . UploadText::plain($problem)));
            $say(str_contains(self::header($feed, 'cache-control'), 'no-cache'), '/updates.json sends Cache-Control: no-cache.');
            $local = $tree === '' ? null : $tree . '/' . $this->config->webRoot . '/updates.json';
            if ($local !== null && is_file($local)) {
                $say(hash('sha256', $feed['body']) === hash_file('sha256', $local), '/updates.json is the uploaded one.');
            }
        }

        return $lines;
    }

    /**
     * Why a request that got no answer failed on this computer, with what to do when curl could not check
     * the certificate. That happens when this computer's PHP names no file of certificate authorities, as
     * a PHP for Windows without `curl.cainfo` does, and it says nothing about the host.
     */
    public static function failure(string $url, string $error): string
    {
        $line = "The request for {$url} failed on this computer: " . UploadText::plain($error !== '' ? $error : 'curl gave no reason') . '.';
        if (str_contains(strtolower($error), 'certificate')) {
            $line .= ' PHP here could not check the certificate, which happens when it names no file of certificate authorities.'
                . ' Name one with --ca-file=FILE, or with "ca" in the settings file, such as C:/Program Files/Git/usr/ssl/certs/ca-bundle.crt from Git for Windows.';
        }

        return $line;
    }

    /**
     * The lines about the home page's Content-Security-Policy, from every copy of the header it carried.
     *
     * One policy must be the website's own, `Site\Http\Response::CONTENT_SECURITY_POLICY`, with every
     * directive and no other, because a missing directive or an added one such as `script-src *` lets in
     * what the website's policy keeps out. A browser enforces every copy, so a second copy can only keep
     * out more. A copy that only upgrades insecure requests, which Hostinger adds to every answer PHP makes,
     * passes with a note, and any other copy fails, because it could keep out what the website needs.
     *
     * @param list<string> $copies
     * @return list<string>
     */
    public static function policyLines(array $copies): array
    {
        // One header may carry several policies apart by commas, which a source never holds.
        $copies = array_values(array_filter(array_map(trim(...), explode(',', implode(',', $copies))), static fn(string $copy): bool => $copy !== ''));
        $own    = self::directives(Response::CONTENT_SECURITY_POLICY);
        $found = null;
        foreach ($copies as $index => $copy) {
            if (self::directives($copy) === $own) {
                $found = $index;
                break;
            }
        }
        if ($found === null) {
            $closest = array_find($copies, static fn(string $copy): bool => str_contains($copy, 'frame-ancestors')) ?? ($copies[0] ?? null);

            return [$closest === null
                ? "FAIL  The home page sends no Content-Security-Policy, where the website's own has frame-ancestors 'none'."
                : "FAIL  The home page's Content-Security-Policy is not the website's own, because " . self::difference($own, self::directives($closest)) . '.'];
        }
        $lines = ["ok    The home page sends the website's own Content-Security-Policy, with frame-ancestors 'none'."];
        foreach ($copies as $index => $copy) {
            if ($index === $found) {
                continue;
            }
            $lines[] = array_keys(self::directives($copy)) === ['upgrade-insecure-requests']
                ? 'note  The host adds a second Content-Security-Policy, upgrade-insecure-requests, which only asks the browser to fetch over HTTPS what a page names by http://.'
                : 'FAIL  The home page sends a second Content-Security-Policy, ' . UploadText::plain($copy) . ', which a browser enforces too and which may keep out what the website needs.';
        }

        return $lines;
    }

    /**
     * The value of a header the answer carried, or '' without one. Copies that differ are joined with a
     * comma, as a browser joins them, so the check fails rather than trusting one of them.
     *
     * @param array{headers: array<string, list<string>>} $answer
     */
    private static function header(array $answer, string $name): string
    {
        return implode(', ', array_unique($answer['headers'][$name] ?? []));
    }

    /**
     * A policy's directives by their name, each with its sources sorted, so the order and the spaces of
     * the header do not matter.
     *
     * @return array<string, string>
     */
    private static function directives(string $policy): array
    {
        $directives = [];
        foreach (explode(';', $policy) as $part) {
            $words = preg_split('/\s+/', trim($part), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($words === []) {
                continue;
            }
            $name = strtolower(array_shift($words));
            sort($words);
            // A browser keeps the first of a directive that a policy names twice.
            $directives[$name] ??= implode(' ', $words);
        }
        ksort($directives);

        return $directives;
    }

    /**
     * What a policy lacks or adds against the website's own, in words.
     *
     * @param array<string, string> $own
     * @param array<string, string> $found
     */
    private static function difference(array $own, array $found): string
    {
        $parts = [];
        foreach ($own as $name => $sources) {
            if (!array_key_exists($name, $found)) {
                $parts[] = "it lacks {$name} {$sources}";
            } elseif ($found[$name] !== $sources) {
                $parts[] = 'it has ' . UploadText::plain(trim($name . ' ' . $found[$name])) . " rather than {$name} {$sources}";
            }
        }
        foreach (array_diff_key($found, $own) as $name => $sources) {
            $parts[] = 'it adds ' . UploadText::plain(trim($name . ' ' . $sources));
        }

        return implode(', and ', $parts);
    }
}

/**
 * The steps of one run: build, send, check, switch, and read the live website.
 */
final class UploadRun
{
    /** How long PHP may keep a path it resolved, `realpath_cache_ttl`, and a little more. */
    private const int PATH_MEMORY_SECONDS = 130;

    /** @var list<string> */
    public array $out = [];

    /** Why the run stopped, as it went to standard error, or '' while it has not. */
    public string $refused = '';

    private UploadHost $host;

    private UploadLiveCheck $live;

    /** What tells this run's scratch folder from another run's of the same second. */
    private string $run;

    /** @var Closure(int): void */
    private Closure $sleep;

    /** The pinned runtimes tabularr.com keeps, or why `deploy/frankenphp.json` names none, read when first needed. */
    private UploadRuntimes|string|null $runtimes;

    /**
     * @param array<string, string|true> $options
     * @param (Closure(int): void)|null $sleep    Waits a number of seconds, given by tests.
     * @param UploadRuntimes|null       $runtimes The pins and where this PC keeps them, given by tests.
     */
    public function __construct(
        private readonly UploadConfig $config,
        private readonly string $repository,
        private readonly array $options,
        private readonly int $now,
        ?UploadLiveCheck $live = null,
        ?Closure $sleep = null,
        ?UploadRuntimes $runtimes = null,
    ) {
        $this->runtimes = $runtimes;
        $this->run   = bin2hex(random_bytes(4));
        $this->host  = new UploadHost($config, $this->dryRun());
        $this->live  = $live ?? new UploadLiveCheck($config);
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
    }

    public function dryRun(): bool
    {
        return isset($this->options['dry-run']);
    }

    /** Builds, sends, checks, and, unless asked to wait, switches. Answers the exit code. */
    public function upload(): int
    {
        $preview = isset($this->options['preview']);
        $tree    = is_string($this->options['tree'] ?? null) ? rtrim($this->options['tree'], '/\\') : '';
        $this->say('1. Build');
        // Every pinned runtime must be on this PC before anything is built, so a missing one stops the run at once.
        $runtimes = $this->config->site === UploadSite::Site ? $this->locateRuntimes() : [];
        if (is_string($runtimes)) {
            return $this->refuse($runtimes);
        }
        if ($tree === '') {
            $tree    = $this->scratch() . '/tree';
            $builder = $this->config->site->builder($this->repository, $tree, $this->config->webRoot, $preview);
            if ($this->dryRun()) {
                $this->say('  ' . implode(' ', $builder));
            } elseif ($this->local($builder) !== 0) {
                return $this->refuse('The builder refused, so nothing was uploaded.');
            }
            if ($this->config->site === UploadSite::Presets && !isset($this->options['no-pictures'])) {
                $pictures = ['node', $this->repository . '/presets/bin/share-pictures.mjs', $tree];
                if ($this->dryRun()) {
                    $this->say('  ' . implode(' ', $pictures));
                } elseif ($this->local($pictures) !== 0) {
                    return $this->refuse('The pictures of links could not be taken, so nothing was uploaded. --no-pictures uploads without them.');
                }
            }
        } else {
            $this->say("  The tree {$tree} is uploaded as it was built.");
        }

        $stamp = $this->dryRun() && !is_dir($tree) ? ['commit' => 'COMMIT', 'preview' => $preview] : $this->stamp($tree);
        if (is_string($stamp)) {
            return $this->refuse($stamp);
        }
        $preview = $preview || $stamp['preview'] === true;
        $id      = gmdate('Ymd\THis\Z', $this->now) . '-' . $this->version() . '-' . substr((string) $stamp['commit'], 0, 9) . ($preview ? '-preview' : '');
        $facts   = ['id' => $id, 'website' => $this->config->site->title(), 'commit' => $stamp['commit'], 'preview' => $preview, 'uploaded' => gmdate('Y-m-d\TH:i:s\Z', $this->now)];

        $this->say('2. Send');
        $archive = $this->scratch() . '/' . $id . '.tgz';
        // A dry run refuses what a real run would, when the tree is there to read.
        foreach (is_dir($tree) ? array_keys(UploadArchive::files($tree)) : [] as $path) {
            $problem = UploadArchive::pathProblem($path);
            if ($problem !== null) {
                return $this->refuse($problem);
            }
        }
        if ($this->dryRun()) {
            $sent = ['sha256' => 'SHA256', 'size' => 0, 'files' => 0];
            $this->say("  Writes {$archive} from the tree, with the list of its files and their SHA-256.");
        } else {
            $sent = UploadArchive::write($tree, $archive, $facts);
            $this->say(sprintf('  %s: %d files, %s bytes, SHA-256 %s.', basename($archive), $sent['files'], number_format($sent['size']), $sent['sha256']));
        }
        $facts = $this->facts();
        if (is_string($facts)) {
            return $this->refuse($facts);
        }
        $result = $this->host->send($archive, $this->config->uploads . '/.incoming/' . $id . '.tgz.part');
        $this->echo([]);
        if ($result['code'] !== 0) {
            return $this->refuse('The archive did not arrive whole, so the live website is as it was. Run this again.' . ($result['lines'] === [] ? '' : "\n  " . implode("\n  ", $result['lines'])));
        }

        $this->say('3. Check on the host');
        $result = $this->host->script('stage', [$id, $sent['sha256'], (string) $sent['size']]);
        $this->echo($result['lines']);
        if ($result['code'] !== 0) {
            return $this->refuse('The upload is not whole on the host, so the live website is as it was.');
        }
        if (!$this->dryRun()) {
            @unlink($archive);
        }
        $next = 4;
        if ($this->config->site === UploadSite::Site) {
            if ($this->carryRuntimes($runtimes, $next) !== 0) {
                return 1;
            }
            $next++;
        }
        if ($preview) {
            $this->say("{$id} is a preview build, which waits and goes live only when a switch names it with --allow-preview.");
            foreach (is_array($stamp['reasons'] ?? null) ? $stamp['reasons'] : [] as $reason) {
                $this->say('  It is a preview because: ' . UploadText::plain((string) $reason));
            }
            $this->say('For a closed test before the release, put it live with:');
            $this->say("  php tools/upload-website.php {$this->config->site->value} switch --to={$id} --allow-preview");

            return 0;
        }
        if (isset($this->options['stage'])) {
            $this->say("{$id} waits. Switch to it with:");
            $this->say("  php tools/upload-website.php {$this->config->site->value} switch --to={$id}");

            return 0;
        }

        return $this->switchTo($id, $tree, $next);
    }

    /**
     * Carries the pinned runtimes alone, for a pin that moved between two uploads of the website, then reads
     * the address of each. It builds, stages, and switches nothing, so it may run from any branch.
     */
    public function runtimes(): int
    {
        if ($this->config->site !== UploadSite::Site) {
            return $this->refuse("Only tabularr.com keeps the runtimes, so nothing was sent. Run: php tools/upload-website.php site runtimes");
        }
        $this->say('1. Find the runtimes on this PC');
        $found = $this->locateRuntimes();
        if (is_string($found)) {
            return $this->refuse($found);
        }
        if ($this->carryRuntimes($found, 2) !== 0) {
            return 1;
        }
        $this->say('3. Read the website');
        $set = $this->runtimeSet();
        if ($this->dryRun()) {
            $this->say("  Reads {$this->config->url}/" . UploadRuntimes::FOLDER . '/<sha256>/<file> for each.');

            return 0;
        }
        $lines = is_string($set) ? [] : $this->live->runtimes($set->pins);
        $this->echo($lines);
        $failed = count(array_filter($lines, static fn(string $line): bool => str_starts_with($line, 'FAIL')));

        return $failed === 0 ? 0 : $this->refuse("{$failed} runtimes are on the host but not served. The lines above say what the website answered.");
    }

    /** The pins and where this PC keeps them, or why `deploy/frankenphp.json` names none. */
    private function runtimeSet(): UploadRuntimes|string
    {
        return $this->runtimes ??= UploadRuntimes::fromRepository($this->repository, $this->config->runtimes);
    }

    /**
     * Each pinned runtime on this PC by the word the host's script takes for it, or why one is not here.
     *
     * @return array<string, string>|string
     */
    private function locateRuntimes(): array|string
    {
        $set = $this->runtimeSet();
        if (is_string($set)) {
            return $set;
        }
        $found = $set->locate();
        if (is_array($found)) {
            foreach ($found as $word => $path) {
                $this->say('  The runtime ' . basename($word) . ' is on this PC at ' . $path . '.');
            }
        }

        return $found;
    }

    /**
     * Sends each pinned runtime the host lacks, and has the host keep it once its SHA-256 is the pin's.
     * Every upload's web root gets its link to them first. Nothing the host keeps is ever deleted, so a
     * file an older commit pins stays.
     *
     * @param array<string, string> $found
     */
    private function carryRuntimes(array $found, int $step): int
    {
        $this->say("{$step}. Runtimes");
        $result = $this->host->script('runtimes', array_keys($found));
        $this->echo($result['lines']);
        if ($result['code'] !== 0) {
            return $this->refuse('The host could not list or link the runtimes, so none was sent. The lines above say why.');
        }
        foreach ($found as $word => $path) {
            $name = basename($word);
            if (in_array("runtime: {$word} there", $result['lines'], true)) {
                $this->say("  {$name} is on the host already.");
                continue;
            }
            $this->say("  Sends {$name}, " . number_format((int) @filesize($path)) . ' bytes.');
            // The file arrives under a name of this run's own, so a second run that sends the same pin at the same
            // time writes into a file of its own and never into the one this run's host step checks and keeps.
            $sent = $this->host->send($path, $this->config->uploads . '/.incoming/runtime-' . dirname($word) . '-' . $this->run . '.part');
            $this->echo($sent['lines']);
            if ($sent['code'] !== 0) {
                return $this->refuse("{$name} did not arrive whole, so it was not kept. Run this again.");
            }
            $kept = $this->host->script('runtime', [$word, $this->run]);
            $this->echo($kept['lines']);
            if ($kept['code'] !== 0) {
                return $this->refuse("{$name} was not kept on the host. The line above says why. Run this again.");
            }
        }

        return 0;
    }

    /** Switches to a waiting upload, or the newest one when `--to` names none. */
    public function switch(): int
    {
        $status = $this->status(false);
        if (is_string($status)) {
            return $this->refuse($status);
        }
        $to = is_string($this->options['to'] ?? null) ? $this->options['to'] : '';
        if ($to === '' && isset($this->options['allow-preview'])) {
            return $this->refuse('--allow-preview needs --to=ID, the preview build to put live, so no preview goes live without its name. status lists them.');
        }
        if ($to === '') {
            // An upload a rollback left is not waiting, so only --to goes back to it.
            $newer = array_keys(array_filter($status['uploads'], static fn(string $state): bool => $state === 'newer'));
            $to    = end($newer) ?: '';
            if ($to === '' && !$this->dryRun()) {
                return $this->refuse('No upload waits. Name one with --to=ID; status lists them.');
            }
        }

        return $this->switchTo($to === '' ? 'ID' : $to, '', 1);
    }

    /**
     * Switches back to the upload that was live before the live one, as the host's history says. A host
     * with no history yet goes back to the newest older upload.
     */
    public function rollback(): int
    {
        $status = $this->status(false);
        if (is_string($status)) {
            return $this->refuse($status);
        }
        $older = array_keys(array_filter($status['uploads'], static fn(string $state): bool => str_starts_with($state, 'older')));
        $to    = $status['before'] !== '' ? $status['before'] : (end($older) ?: '');
        if ($to === '' && !$this->dryRun()) {
            return $this->refuse('There is no upload before the live one to go back to.');
        }

        return $this->switchTo($to === '' ? 'ID' : $to, '', 1, false);
    }

    /**
     * What the host holds, printed, or why it could not be read.
     *
     * @return array{live: string, before: string, uploads: array<string, string>}|string
     */
    public function status(bool $print = true): array|string
    {
        $result = $this->host->script('status');
        if ($print || $this->dryRun()) {
            $this->echo($result['lines']);
        }
        if ($result['code'] !== 0) {
            return 'The host could not be read: ' . implode(' ', $result['lines']);
        }
        $live    = '';
        $before  = '';
        $uploads = [];
        foreach ($result['lines'] as $line) {
            if (preg_match('/^live: (\S+)$/', $line, $match) === 1) {
                $live = $match[1] === 'none' ? '' : $match[1];
            } elseif (preg_match('/^before: (\S+)$/', $line, $match) === 1) {
                $before = $match[1];
            } elseif (preg_match('/^upload: (\S+) (live|older|newer)( preview)?( set-aside)?$/', $line, $match) === 1) {
                $uploads[$match[1]] = ($match[3] ?? '') !== '' ? 'preview' : $match[2] . ($match[4] ?? '');
            }
        }

        return ['live' => $live, 'before' => $before, 'uploads' => $uploads];
    }

    /** Reads what the host allows, changing nothing unless `--link-test` asks for one test link. */
    public function probe(): int
    {
        $facts = $this->facts(true);
        if (is_string($facts)) {
            return $this->refuse($facts);
        }
        $verdict  = [];
        $exchange = false;
        $rename   = ($facts['folder-owner'] ?? '') === 'you' && ($facts['parent-writable'] ?? '') === 'yes';
        $verdict[] = $rename ? 'Renames: possible. The folder is yours and its parent can be written.' : 'Renames: not possible. ' . (($facts['folder'] ?? '') !== 'there' ? 'The folder is missing.' : 'The folder or its parent is not yours to change.');
        $webRoot = $facts['web-root'] ?? '';
        if (str_starts_with($webRoot, 'link')) {
            $verdict[] = 'Symlink: in use already, since the web root is a ' . $webRoot . '.';
        } elseif (isset($this->options['link-test'])) {
            $verdict[] = 'Symlink: ' . $this->linkTest($exchange);
            if ($rename) {
                $verdict[] = $exchange ? 'Renames swap the two folders in one step on this host.' : 'Renames take two steps on this host, and a request between them finds no web root.';
            }
        } else {
            $verdict[] = 'Symlink: not known without a test link. Run probe --link-test, which makes one link in the web root for a moment and deletes it.';
        }
        foreach ($verdict as $line) {
            $this->say($line);
        }

        return 0;
    }

    /** Reads the live website once. */
    public function check(string $tree = ''): int
    {
        if ($this->dryRun()) {
            $this->say("  Reads {$this->config->url}/, http://, /.well-known/, hidden names, the headers" . ($this->config->site === UploadSite::Site ? ', /updates.json, and the address of each pinned runtime' : '') . '.');

            return 0;
        }
        $lines    = $this->live->check($tree);
        $set      = $this->config->site === UploadSite::Site ? $this->runtimeSet() : null;
        $runtimes = $set instanceof UploadRuntimes && !str_starts_with($lines[0] ?? '', 'FAIL  ' . UploadLiveCheck::UNREAD) ? $this->live->runtimes($set->pins) : [];
        $this->echo([...$lines, ...$runtimes]);
        if (str_starts_with($lines[0] ?? '', 'FAIL  ' . UploadLiveCheck::UNREAD)) {
            // A rollback cannot mend a request that failed here, and it would throw away a good upload.
            return $this->refuse("Nothing is known about the live website yet. Put right what the line above names, then read it again with: php tools/upload-website.php {$this->config->site->value} check");
        }
        $failed  = count(array_filter($lines, static fn(string $line): bool => str_starts_with($line, 'FAIL')));
        $missing = count(array_filter($runtimes, static fn(string $line): bool => str_starts_with($line, 'FAIL')));
        // A rollback brings back no runtime, which the host keeps apart from every upload.
        $carry = $missing === 0 ? '' : " {$missing} pinned runtimes are not served, so a build cannot download them from the website. Send them with: php tools/upload-website.php site runtimes";
        if ($failed > 0) {
            return $this->refuse("{$failed} checks of the live website failed. Fix them, or go back with: php tools/upload-website.php {$this->config->site->value} rollback" . ($carry === '' ? '' : ".{$carry}"));
        }

        return $missing === 0 ? 0 : $this->refuse(ltrim($carry));
    }

    /**
     * Checks an upload, then makes it live. A rollback leaves out the PHP check, which reads the live
     * website, because the website it goes back to ran on this host and the live one may be broken.
     */
    private function switchTo(string $id, string $tree, int $step, bool $checkPhp = true): int
    {
        if (preg_match(UploadConfig::SAFE, $id) !== 1) {
            return $this->refuse("{$id} is no upload id.");
        }
        $this->say("{$step}. Check before the switch");
        $result = $this->host->script('verify', [$id]);
        $this->echo($result['lines']);
        if ($result['code'] !== 0) {
            return $this->refuse("{$id} is not whole, so nothing was switched.");
        }
        $preview = in_array('preview: yes', $result['lines'], true);
        if ($preview && !isset($this->options['allow-preview'])) {
            return $this->refuse("{$id} is a preview build, which the checkout drew rather than the release's tag, so it goes live only for a closed test before the release, with:
  php tools/upload-website.php {$this->config->site->value} switch --to={$id} --allow-preview");
        }
        if ($preview) {
            $this->say("  {$id} is a preview build, which the checkout drew rather than the release's tag. It goes live for a closed test before the release, and the release's own upload takes its place.");
        }
        $facts = $this->facts();
        if (is_string($facts)) {
            return $this->refuse($facts);
        }
        $configured = ($facts['accounts'] ?? '') === 'config there';
        if ($this->config->site === UploadSite::Feedback && !$configured && !$this->dryRun()) {
            return $this->refuse('The feedback form keeps each message in the database that ' . FeedbackConfig::FILE . ' names, and the host has no such file. Make it as feedback/README.md says, then switch again.');
        }
        $php = $checkPhp ? $this->php($configured) : null;
        if ($php !== null) {
            return $this->refuse($php);
        }
        $checked = $this->config->site === UploadSite::Presets ? 'the host, the database, and GitHub' : 'the host and the database';
        // Each website's own check reads private/ in the live website's folder, which holds it before the
        // first switch by renames too, so the check runs before a switch by links and by renames alike.
        $checks = $this->config->site !== UploadSite::Site;
        $check  = 'php ' . $this->config->uploads . '/' . $id . '/bin/check-host.php ' . $this->config->folder;
        if ($this->dryRun() && $checks) {
            $this->say("  Where private/config.json is there, the new tree checks {$checked}:");
            $this->host->command($check);
            $this->echo([]);
        } elseif ($checks && $configured) {
            $this->say("  The new tree checks {$checked}:");
            $result = $this->host->command($check);
            $this->echo($result['lines']);
            if ($result['code'] !== 0) {
                return $this->refuse("{$this->config->site->title()}'s own host check failed, so nothing was switched. The guide says what each FAIL line asks for.");
            }
        }

        $this->say(($step + 1) . '. Switch');
        $result = $this->host->script('switch', [$id, (string) $this->config->keep, ...($checkPhp ? [] : ['back']), ...($preview ? ['preview'] : [])]);
        $this->echo($result['lines']);
        if ($result['code'] === 255) {
            return $this->refuse("The connection broke during the switch. The host finishes a switch it began, so status says which upload is live:\n  php tools/upload-website.php {$this->config->site->value} status");
        }
        if ($result['code'] !== 0) {
            return $this->refuse("The switch was refused. The host's lines above say what it did, and status says which upload is live:\n  php tools/upload-website.php {$this->config->site->value} status");
        }
        if ($this->config->mode === 'symlink') {
            $this->say('  For up to two minutes PHP may still answer a page from the folder before, each page whole, because PHP remembers where a path led.');
        }

        $this->say(($step + 2) . '. Read the live website');
        $code = $this->check($tree);
        if ($code === 0 && !$this->dryRun()) {
            $this->say("{$this->config->site->title()} is {$id}" . ($preview ? ', a preview build' : '') . ". Go back with: php tools/upload-website.php {$this->config->site->value} rollback");
        }

        return $code;
    }

    /**
     * The web server's PHP against the website's floor, read by a file that deletes itself.
     */
    private function php(bool $accounts): ?string
    {
        $floor = $this->config->site->phpFloor($this->repository);
        $name  = 'tabularr-php-' . bin2hex(random_bytes(8)) . '.php';
        $this->say("  The web server's PHP, which must be {$floor} or later:");
        $result = $this->host->script('probe', [$name]);
        $this->echo([]);
        if ($result['code'] !== 0) {
            return implode(' ', $result['lines']);
        }
        if ($this->dryRun()) {
            $this->say("  Reads {$this->config->url}/{$name}, which deletes itself.");
            $this->host->script('unprobe', [$name]);
            $this->echo([]);

            return null;
        }
        $found  = $this->live->probe($name, $status);
        $waited = 0;
        // After a switch by links PHP may look for a path in the upload before it, so the probe is not there.
        while (is_string($found) && $status === 404 && $this->config->mode === 'symlink' && $waited < self::PATH_MEMORY_SECONDS) {
            if ($waited === 0) {
                $this->say('  PHP may still look in the upload before the last switch for up to two minutes. Asking again.');
            }
            ($this->sleep)(10);
            $waited += 10;
            $found = $this->live->probe($name, $status);
        }
        $this->host->script('unprobe', [$name]);
        if (is_string($found)) {
            return $found;
        }
        $this->say("  PHP {$found['php']}.");
        if (version_compare($found['php'], $floor, '<')) {
            return "The host runs PHP {$found['php']}, and {$this->config->site->title()} needs {$floor} or later. Choose a newer PHP for the website in hPanel, then switch again.";
        }
        $missing = array_values(array_filter($this->config->site->extensions($this->repository, $accounts), static fn(string $name): bool => !($found['extensions'][$name] ?? false)));
        if ($missing !== []) {
            return 'The host\'s PHP lacks ' . implode(', ', $missing) . '. Turn it on in hPanel under PHP Configuration, then switch again.';
        }

        return null;
    }

    /**
     * What the host's read-only check found, by key, or why the host cannot take an upload.
     *
     * @return array<string, string>|string
     */
    private function facts(bool $print = false): array|string
    {
        $result = $this->host->script('facts');
        if ($print || $this->dryRun()) {
            $this->echo($result['lines']);
        }
        if ($this->dryRun()) {
            return [];
        }
        if ($result['code'] !== 0) {
            return 'The host could not be reached or read: ' . implode(' ', $result['lines']);
        }
        $facts = [];
        $missing = [];
        foreach ($result['lines'] as $line) {
            if (preg_match('/^tool: (\S+) no$/', $line, $match) === 1 && $match[1] !== 'python3' && ($match[1] !== 'php' || $this->config->site !== UploadSite::Site) && ($match[1] !== 'mv-T' || $this->config->mode === 'symlink')) {
                $missing[] = $match[1];
            } elseif (preg_match('/^([a-z-]+): (.*)$/', $line, $match) === 1 && !isset($facts[$match[1]])) {
                $facts[$match[1]] = $match[2];
            }
        }
        if ($print) {
            return $facts;
        }
        if ($missing !== []) {
            return 'The host lacks ' . implode(', ', $missing) . ', which the upload needs.';
        }
        if (($facts['folder'] ?? '') !== 'there') {
            return "{$this->config->folder} is missing on the host. Make the website in hPanel first.";
        }

        return $facts;
    }

    private function linkTest(bool &$exchange): string
    {
        $name     = 'tabularr-link-' . bin2hex(random_bytes(8));
        $result   = $this->host->script('linktest', [$name]);
        $exchange = in_array('exchange: yes', $result['lines'], true);
        if ($result['code'] !== 0) {
            return 'the test link could not be made: ' . implode(' ', $result['lines']);
        }
        if ($this->dryRun()) {
            $this->host->script('unlinktest', [$name]);

            return 'tested.';
        }
        $address = $this->config->url . '/' . $name . '/check.txt';
        $answer  = $this->live->fetch($address);
        $this->host->script('unlinktest', [$name]);
        if ($answer['status'] === 0) {
            // No answer came, so the web server was never asked and nothing says which switch it allows.
            return 'not known. ' . UploadLiveCheck::failure($address, $answer['error']) . ' Keep the switch as it is, and run the link test again once the request works.';
        }

        return $answer['status'] === 200 && trim($answer['body']) === 'linked'
            ? 'possible. The web server follows a link you made in the web root.'
            : "not possible. The web server answered HTTP {$answer['status']} through a link, so use switch: rename.";
    }

    /**
     * The tree's stamp, which only a tree that passed its builder's checks carries.
     *
     * @return array<array-key, mixed>|string
     */
    private function stamp(string $tree): array|string
    {
        $stamp = json_decode((string) @file_get_contents($tree . '/' . ReleaseState::STAMP_FILE), true);
        if (!is_array($stamp) || !is_string($stamp['commit'] ?? null) || !is_bool($stamp['preview'] ?? null)) {
            return "{$tree} carries no " . ReleaseState::STAMP_FILE . ', so its builder refused it or it is no tree. Nothing was uploaded.';
        }
        if (!is_file($tree . '/' . $this->config->webRoot . '/.htaccess')) {
            return "{$tree} has no {$this->config->webRoot}/.htaccess. Build it with --web-root={$this->config->webRoot}. Nothing was uploaded.";
        }
        foreach ($this->config->site->kept() as $kept) {
            if (file_exists($tree . '/' . $kept)) {
                return "{$tree} holds {$kept}, which the host keeps between uploads. Nothing was uploaded.";
            }
        }
        $runtimes = $this->config->webRoot . '/' . UploadRuntimes::FOLDER;
        if ($this->config->site === UploadSite::Site && file_exists($tree . '/' . $runtimes)) {
            return "{$tree} holds {$runtimes}, which the host keeps between uploads. Nothing was uploaded.";
        }

        return $stamp;
    }

    private function version(): string
    {
        preg_match('/^version:\s*[\'"]?([0-9A-Za-z.+-]+)/m', (string) @file_get_contents($this->repository . '/site/content/releases.yaml'), $match);

        return $match[1] ?? 'unversioned';
    }

    private function scratch(): string
    {
        // Each run has its own folder, so a second run started in the same second never writes over the first one's archive.
        $folder = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/tabularr-upload/' . $this->config->site->value . '-' . gmdate('Ymd\THis\Z', $this->now) . '-' . $this->run;
        if (!$this->dryRun() && !is_dir($folder)) {
            mkdir($folder, 0o700, true);
        }

        return $folder;
    }

    /**
     * Runs a local command with its output on this command's own.
     *
     * @param list<string> $command
     */
    private function local(array $command): int
    {
        $process = proc_open($command, [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR], $pipes, $this->repository);

        return is_resource($process) ? proc_close($process) : 1;
    }

    /**
     * @param list<string> $lines
     */
    private function echo(array $lines): void
    {
        foreach ($lines as $line) {
            $this->say('  ' . $line);
        }
        foreach ($this->host->printed as $line) {
            $this->say($line);
        }
        $this->host->printed = [];
    }

    private function say(string $line): void
    {
        $this->out[] = $line;
        print $line . "\n";
    }

    private function refuse(string $message): int
    {
        foreach ($this->host->printed as $line) {
            $this->say($line);
        }
        $this->host->printed = [];
        $this->refused       = $message;
        fwrite(STDERR, $message . "\n");

        return 1;
    }
}
