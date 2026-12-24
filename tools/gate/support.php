<?php

declare(strict_types=1);

/** A request or a landing the gate refuses, with the exit code its command ends with. */
final class GateRefusal extends RuntimeException
{
    /** The branch fails. */
    public const int REJECTED = 1;
    /** The gate could not do its work, so nothing is known about the branch. */
    public const int INCOMPLETE = 3;

    public function __construct(string $message, public readonly int $exit = self::INCOMPLETE)
    {
        parent::__construct($message);
    }
}

/** Git, run without a shell and without another repository's environment. */
final class GateGit
{
    /**
     * @param list<string> $args
     * @param array<string,string> $environment
     * @return array{exit: int, out: string, err: string}
     */
    public static function run(string $cwd, array $args, array $environment = [], ?string $input = null): array
    {
        $full = GateProcess::environment($environment);
        foreach (['GIT_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE', 'GIT_PREFIX', 'GIT_COMMON_DIR'] as $name) {
            if (!isset($environment[$name])) {
                unset($full[$name]);
            }
        }
        // Files rather than pipes, because a full second pipe blocks the child this reads from.
        $in = tmpfile();
        $out = tmpfile();
        $err = tmpfile();
        if ($in === false || $out === false || $err === false) {
            throw new GateRefusal('could not create a temporary file.');
        }
        if ($input !== null) {
            fwrite($in, $input);
            rewind($in);
        }
        $process = proc_open([GateProcess::executable('git'), ...$args], [$in, $out, $err], $pipes, $cwd, $full);
        if (!is_resource($process)) {
            throw new GateRefusal('could not start git ' . implode(' ', $args));
        }
        $exit = proc_close($process);
        rewind($out);
        rewind($err);
        $result = ['exit' => $exit, 'out' => (string) stream_get_contents($out), 'err' => (string) stream_get_contents($err)];
        fclose($in);
        fclose($out);
        fclose($err);

        return $result;
    }

    /**
     * Runs git and returns its trimmed output. Any exit code but 0 is a refusal.
     *
     * @param list<string> $args
     * @param array<string,string> $environment
     */
    public static function out(string $cwd, array $args, array $environment = [], ?string $input = null): string
    {
        $result = self::run($cwd, $args, $environment, $input);
        if ($result['exit'] !== 0) {
            throw new GateRefusal('git ' . implode(' ', array_slice($args, 0, 4)) . ' failed: ' . trim($result['err'] . ' ' . $result['out']));
        }

        return trim($result['out']);
    }

    /**
     * A tree that is another with some entries replaced, added, or removed, built in an index of its
     * own so no checkout takes part.
     *
     * @param list<string> $entries lines for `git update-index --index-info`
     */
    public static function treeWith(string $repository, string $tree, array $entries): string
    {
        if ($entries === []) {
            return self::out($repository, ['rev-parse', $tree . '^{tree}']);
        }
        $index = tempnam(sys_get_temp_dir(), 'gate-index-');
        if ($index === false) {
            throw new GateRefusal('could not create a temporary file.');
        }
        @unlink($index);
        try {
            $environment = ['GIT_INDEX_FILE' => $index];
            self::out($repository, ['read-tree', $tree], $environment);
            self::out($repository, ['update-index', '--index-info'], $environment, implode("\n", $entries) . "\n");

            return self::out($repository, ['write-tree'], $environment);
        } finally {
            @unlink($index);
        }
    }

    /** The commit a name resolves to, or null. */
    public static function commit(string $cwd, string $name): ?string
    {
        $result = self::run($cwd, ['rev-parse', '--verify', '-q', $name . '^{commit}']);

        return $result['exit'] === 0 ? trim($result['out']) : null;
    }

    public static function isAncestor(string $cwd, string $commit, string $of): bool
    {
        return self::run($cwd, ['merge-base', '--is-ancestor', $commit, $of])['exit'] === 0;
    }

    /**
     * Every path of a commit with its blob.
     *
     * @return array<string,string>
     */
    public static function blobs(string $cwd, string $commit): array
    {
        $blobs = [];
        foreach (explode("\0", self::run($cwd, ['ls-tree', '-r', '-z', $commit])['out']) as $line) {
            $tab = strpos($line, "\t");
            if ($tab !== false) {
                $blobs[substr($line, $tab + 1)] = substr($line, 12, $tab - 12);
            }
        }

        return $blobs;
    }

    /**
     * The paths that differ between two commits, with their status letter.
     *
     * @return array<string,string>
     */
    public static function changes(string $cwd, string $from, string $to): array
    {
        $changes = [];
        $parts = explode("\0", self::run($cwd, ['diff', '--name-status', '--no-renames', '-z', $from, $to])['out']);
        for ($i = 0; $i + 1 < count($parts); $i += 2) {
            $changes[$parts[$i + 1]] = $parts[$i];
        }

        return $changes;
    }
}

/** The repository a gate command works on, and where it keeps what it knows. */
final class GateRepository
{
    /**
     * The branch landings move unless `--into` names the other trunk. `develop` holds the next
     * version, and `master` holds what users have, so `master` takes only a release and a fix
     * that cannot wait for one.
     */
    public const string TARGET = 'develop';
    /** The branches `land --into` may name. */
    public const array TRUNKS = ['develop', 'master'];
    /** The Git setting that names another folder for the gate's worktrees. */
    private const string WORKTREES = 'gate.worktrees';

    private function __construct(
        /** The shared Git directory. */
        public readonly string $common,
        /**
         * The checkout that held the target branch when the command started, or null when none
         * did. A landing moves the branch minutes later, so it asks {@see checkoutNow()} which
         * checkout holds it then.
         */
        public readonly ?string $checkout,
        /** The main checkout. */
        public readonly string $main,
        public readonly string $target,
        /** The folder the gate's own worktrees stand in, with the name of the main checkout before theirs. */
        private readonly string $worktrees,
    ) {}

    public static function of(string $directory, string $target = self::TARGET): self
    {
        $common = GateGit::out($directory, ['rev-parse', '--path-format=absolute', '--git-common-dir']);
        $worktrees = self::slashes(trim(GateGit::run($directory, ['config', '--type=path', '--get', self::WORKTREES])['out']));
        if ($worktrees !== '' && preg_match('~^(?:/|[A-Za-z]:/.)~', $worktrees) !== 1) {
            throw new GateRefusal(self::WORKTREES . ' is ' . $worktrees . ', which is no absolute path of a folder.');
        }
        [$main, $checkout] = self::worktrees($directory, $target);

        return new self(
            self::slashes($common),
            $checkout,
            self::slashes((string) $main),
            $target,
            $worktrees === '' ? dirname(self::slashes((string) $main)) : $worktrees,
        );
    }

    /**
     * The checkout that holds the target branch now, or null when none does. A person may have
     * switched a checkout to another branch and back while a landing ran, as when the main
     * checkout holds `master` for a few minutes to upload the website.
     */
    public function checkoutNow(): ?string
    {
        return self::worktrees($this->common, $this->target)[1];
    }

    /**
     * The main checkout, and the checkout that holds the branch or null when none does.
     *
     * @return array{?string, ?string}
     */
    private static function worktrees(string $directory, string $target): array
    {
        $checkout = null;
        $main = null;
        $current = '';
        foreach (explode("\n", GateGit::out($directory, ['worktree', 'list', '--porcelain'])) as $line) {
            $line = rtrim($line, "\r");
            if (str_starts_with($line, 'worktree ')) {
                $current = substr($line, 9);
                $main ??= $current;
            } elseif ($line === 'branch refs/heads/' . $target) {
                $checkout = $current;
            }
        }

        return [$main, $checkout === null || !is_dir($checkout) ? null : self::slashes($checkout)];
    }

    /** The gate's folder under the shared Git directory, or a path in it. */
    public function state(string $name = ''): string
    {
        $path = $this->common . '/gate' . ($name === '' ? '' : '/' . $name);
        $folder = str_contains(basename($path), '.') ? dirname($path) : $path;
        if (!is_dir($folder)) {
            @mkdir($folder, 0777, true);
        }

        return $path;
    }

    /** One of the gate's own worktrees, beside the main checkout unless `gate.worktrees` names a folder. */
    public function worktree(string $suffix): string
    {
        return $this->worktrees . '/' . basename($this->main) . '-' . $suffix;
    }

    /** The commit the target branch is on. */
    public function head(): string
    {
        return GateGit::out($this->common, ['rev-parse', '--verify', 'refs/heads/' . $this->target]);
    }

    private static function slashes(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }
}

/** JSON files another process may be reading. */
final class GateFile
{
    /** @return array<array-key,mixed> */
    public static function read(string $path): array
    {
        $text = is_file($path) ? @file_get_contents($path) : false;
        $value = is_string($text) ? json_decode($text, true) : null;

        return is_array($value) ? $value : [];
    }

    /** @param array<array-key,mixed> $value */
    public static function write(string $path, array $value): void
    {
        self::put($path, json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n");
    }

    public static function put(string $path, string $text): void
    {
        $part = $path . '.' . getmypid() . '.part';
        if (@file_put_contents($part, $text) === false) {
            throw new GateRefusal('could not write ' . $path . '.');
        }
        // Windows refuses to replace a file for the instant another process reads it.
        for ($try = 0; $try < 50; $try++) {
            if (@rename($part, $path)) {
                return;
            }
            usleep(20_000);
        }
        @unlink($part);
        throw new GateRefusal('could not replace ' . $path . '.');
    }

    /** @param array<array-key,mixed> $value */
    public static function append(string $path, array $value): bool
    {
        return false !== file_put_contents($path, json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * The newest entries of a JSON Lines file, newest last.
     *
     * @return list<array<array-key,mixed>>
     */
    public static function tail(string $path, int $count): array
    {
        $lines = is_file($path) ? array_slice(file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [], -$count) : [];

        return array_values(array_filter(array_map(static fn(string $line): mixed => json_decode($line, true), $lines), is_array(...)));
    }

    public static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        foreach (is_dir($path) ? (scandir($path) ?: []) : [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::removeTree($path . '/' . $name);
            }
        }
        @rmdir($path);
    }
}

/** How long something took, as a person reads it. */
function gate_seconds(float $seconds): string
{
    return $seconds < 10 ? sprintf('%.1f s', $seconds) : ($seconds < 120 ? sprintf('%d s', round($seconds)) : sprintf('%d min %d s', intdiv((int) $seconds, 60), (int) $seconds % 60));
}
