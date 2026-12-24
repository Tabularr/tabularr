<?php

declare(strict_types=1);

/**
 * The compiled PHP that the processes of fast classes share, in `var/local/opcache` of a tree.
 *
 * OPcache writes each source file it compiles there once, and a later process, of this run or of the
 * next, reads it as long as the source is the same. Each process loads what it reads into shared
 * memory of its own, because with the file cache alone PHP keeps a loaded copy of a file for every
 * include until the process ends, and a class that draws a view thousands of times then runs out of
 * memory among the fast classes while it passes alone.
 *
 * On Windows one setting, `opcache.cache_id`, names both that memory and a folder of its own for the
 * files, so processes with an ID each would share no file, and processes with one ID would share
 * their memory, where one can harm the other. So there are a few fixed IDs, the folder of each is a
 * junction to the one shared folder, and a process gets an ID that no other holds, which a lock on a
 * file of the ID decides. Elsewhere the memory is a process's own whatever its ID.
 */
final class GateCompiled
{
    /**
     * The folder is emptied when it holds more than this. One copy of the tree takes about a
     * quarter of it, and what nobody reads any more goes at each start.
     */
    public const int BYTES = 1024 * 1024 * 1024;
    /** How many processes of a tree can hold an ID at once, which is more than a landing runs. */
    private const int IDS = 32;
    private const string SHARED = 'shared';
    /** Names the PHP the files were compiled by, because another one reads none of them. */
    private const string STAMP = 'compiled-by';

    /** @param resource $lock what holds the ID, which PHP closes when this object goes */
    private function __construct(private readonly string $folder, private readonly string $id, public readonly mixed $lock) {}

    /** Where a tree keeps its compiled PHP. */
    public static function folder(string $tree): string
    {
        return rtrim(str_replace('\\', '/', $tree), '/') . '/var/local/opcache';
    }

    /**
     * An ID for one process, which holds it until this object goes, or null when PHP has no OPcache or no ID is free.
     */
    public static function take(string $tree): ?self
    {
        $folder = self::folder($tree);
        if (!extension_loaded('Zend OPcache') || !self::make($tree)) {
            return null;
        }
        for ($number = 0; $number < self::IDS; $number++) {
            $lock = @fopen($folder . '/' . $number . '.lock', 'c');
            if ($lock !== false && flock($lock, LOCK_EX | LOCK_NB)) {
                return new self($folder, self::id($tree, $number), $lock);
            }
        }

        return null;
    }

    /**
     * What starts a PHP process with the compiled files and memory of its own.
     *
     * The memory is sized for a group: one of 97 classes filled PHP's default 128 MB and 8 MB of
     * strings with 4,713 files, and a full segment keeps no more, so each file after it was kept
     * for every include again.
     *
     * @return list<string>
     */
    public function arguments(): array
    {
        return [
            '-d', 'opcache.enable_cli=1', '-d', 'opcache.file_cache=' . $this->folder . (DIRECTORY_SEPARATOR === '\\' ? '' : '/' . self::SHARED),
            '-d', 'opcache.file_cache_only=0', '-d', 'opcache.cache_id=' . $this->id, '-d', 'opcache.memory_consumption=384',
            '-d', 'opcache.interned_strings_buffer=32', '-d', 'opcache.max_accelerated_files=20000', '-d', 'opcache.validate_timestamps=1',
            '-d', 'opcache.revalidate_freq=0', '-d', 'opcache.jit=disable',
        ];
    }

    /**
     * Removes what no process of the tree reads, and says what it removed when that is much, or returns null.
     *
     * That is what another PHP compiled, the compiled file of a source that is gone, such as a test's
     * own temporary script, and what an earlier gate kept in a folder for each process. A changed
     * source needs nothing, because OPcache writes its file again. A file another process still
     * holds stays.
     */
    public static function prune(string $tree, int $limit = self::BYTES, string $php = PHP_VERSION): ?string
    {
        $folder = self::folder($tree);
        if (!is_dir($folder)) {
            // Made only by the first process that needs it, because a landing's tree may not be
            // checked out yet, and the gate refuses a folder in the place of its worktree.
            return null;
        }
        if ((string) @file_get_contents($folder . '/' . self::STAMP) !== $php) {
            return self::emptied($folder, $php, 'another PHP or an earlier gate compiled it');
        }
        $bytes = self::pruned($folder . '/' . self::SHARED, '');

        return $bytes > $limit ? self::emptied($folder, $php, 'it held ' . round($bytes / 1024 / 1024) . ' MB, more than its limit of ' . round($limit / 1024 / 1024) . ' MB') : null;
    }

    /** Forgets everything, as after an installer put other files under `vendor/`, which can be as old as the ones they replace. */
    public static function forget(string $tree): void
    {
        GateFile::removeTree(self::folder($tree));
    }

    /** Makes the folder with its junctions when it is missing, and says whether it is there. */
    private static function make(string $tree): bool
    {
        $folder = self::folder($tree);
        if (!is_dir($folder . '/' . self::SHARED) && !@mkdir($folder . '/' . self::SHARED, 0777, true) && !is_dir($folder . '/' . self::SHARED)) {
            return false;
        }
        if (!is_file($folder . '/' . self::STAMP)) {
            file_put_contents($folder . '/' . self::STAMP, PHP_VERSION);
        }
        if (DIRECTORY_SEPARATOR !== '\\') {
            return true;
        }
        $missing = array_filter(array_map(static fn(int $number): string => $folder . '/' . self::folderOf(self::id($tree, $number)), range(0, self::IDS - 1)), static fn(string $path): bool => !file_exists($path));
        if ($missing !== []) {
            // One command for all of them, because each start of cmd.exe takes a moment.
            $script = $folder . '/junctions.cmd';
            $native = static fn(string $path): string => '"' . str_replace(['/', '%'], ['\\', '%%'], $path) . '"';
            file_put_contents($script, "@chcp 65001 >NUL\r\n" . implode('', array_map(static fn(string $path): string => '@mklink /J ' . $native($path) . ' ' . $native($folder . '/' . self::SHARED) . ">NUL 2>&1\r\n", $missing)));
            GateProcess::runToEnd(['cmd', '/d', '/c', str_replace('/', '\\', $script)], $folder, $folder . '/junctions.txt', 60);
            @unlink($script);
            @unlink($folder . '/junctions.txt');
        }

        return true;
    }

    /** The ID with a number, which no other tree of the machine has. */
    private static function id(string $tree, int $number): string
    {
        return 'gate-' . substr(md5(strtolower(self::folder($tree))), 0, 12) . '-' . $number;
    }

    /**
     * The folder PHP keeps the files of an ID in on Windows: the MD5 of the account's name, in
     * UTF-16, with the ID after it, as `accel_gen_uname_id()` of OPcache makes it. Were it another
     * one, a process would only compile for itself again, which `GateCompiledTest` would show.
     */
    private static function folderOf(string $id): string
    {
        return md5((string) iconv('UTF-8', 'UTF-16LE', GateEnvironment::value('USERNAME')) . $id);
    }

    /** Removes the compiled files under a folder whose source is gone, and returns the bytes of the rest. */
    private static function pruned(string $shared, string $below): int
    {
        $bytes = 0;
        foreach (@scandir($shared . $below) ?: [] as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $below . '/' . $name;
            if (is_dir($shared . $path)) {
                $bytes += self::pruned($shared, $path);
                @rmdir($shared . $path);
                continue;
            }
            $source = self::sourceOf($path);
            if ($source === null || is_file($source) || !@unlink($shared . $path)) {
                $bytes += (int) @filesize($shared . $path);
            }
        }

        return $bytes;
    }

    /**
     * The source of a compiled file, which is its path below the folder of its PHP, with the drive's
     * colon back on Windows, or null for one in a PHAR or of another kind.
     */
    private static function sourceOf(string $path): ?string
    {
        if (preg_match('~^/[0-9a-f]{32}(/.+)\.bin$~', $path, $match) !== 1 || str_starts_with($match[1], '/phar/')) {
            return null;
        }

        return DIRECTORY_SEPARATOR === '\\' ? (string) preg_replace('~^/([A-Za-z])/~', '$1:/', $match[1]) : $match[1];
    }

    private static function emptied(string $folder, string $php, string $why): string
    {
        GateFile::removeTree($folder);
        @mkdir($folder, 0777, true);
        @file_put_contents($folder . '/' . self::STAMP, $php);

        return 'emptied the compiled PHP in ' . $folder . ', because ' . $why . '.';
    }
}
