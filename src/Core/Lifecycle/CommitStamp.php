<?php

declare(strict_types=1);

namespace App\Core\Lifecycle;

/**
 * Which commit this code is, and which build number, for an install that was copied rather
 * than packaged.
 *
 * The packaging scripts write {@see \App\Core\AppVersion::COMMIT} and
 * {@see \App\Core\AppVersion::BUILD} into their staged copy, so both are populated in
 * everything that ships through them and empty in every source tree. That leaves a gap. A
 * banner reading `commit: dev` says the code was not packaged, which is the same word for
 * every tree on every machine at every commit, so two logs from code weeks apart are
 * indistinguishable. The live server takes that path, because its app directory is a file
 * copy of a checkout rather than a package, and so does anyone who installs by unpacking a
 * source tree.
 *
 * The answer is a file rather than a `git` call. A `git rev-parse` at runtime answers only
 * where a repository exists, which is a developer's box, and a deployed copy has no `.git`:
 * not a copied server's, not a user's install, and not a container or a tarball. Such a
 * probe returns nothing in the situation it was written for while passing every test on the
 * machine it was written on.
 *
 * The commit and its count are known at commit time rather than at run time.
 * `deploy/git-hooks/` writes both into {@see FILENAME} at the top of the working tree
 * whenever HEAD moves, and every mechanism that copies a tree, whether a deployment sync,
 * rsync, a tarball or the packaging scripts, carries the identity with the code. Reading it
 * needs no git, no subprocess and nothing installed on the target.
 *
 * The file holds two lines, validated independently:
 *
 *  1. the short hash from `git rev-parse --short HEAD`, a bare lowercase hex string;
 *  2. the commit count from `git rev-list --count HEAD`, a positive integer with no leading
 *     zeros.
 *
 * A valid hash with a missing or unparseable count still yields the commit, and a valid
 * count with an unparseable hash still yields the count. There is no one-line reader,
 * because a one-line file is a hash present with the count absent, which the independent
 * check already produces. Lines after the second are ignored.
 *
 * The count is the number packaging stamps into `AppVersion::BUILD`, so a copied checkout of
 * commit N reports the same fourth version segment as a package of commit N, which is what
 * makes the number mean the same thing everywhere. The packaged constant wins when both are
 * present, because {@see \App\Core\AppVersion} short-circuits at its first step.
 *
 * The answer names the commit the tree was last checked out or committed at, and the commit
 * count at that moment. An uncommitted edit on top of it is invisible here, because
 * detecting one requires git and a git-present environment does not need this class. A hash
 * that may be a few edits stale is worth more than a permanent `dev`, so read it as at least
 * this commit.
 *
 * It is best-effort throughout, and nothing here throws into a boot banner or a health
 * payload. A missing file, an unreadable one and an unparseable one all resolve to `''`,
 * which the caller renders as `dev`. Content is validated rather than trusted, because the
 * value is rendered into a log line and a JSON payload and a half-written or hand-edited
 * file must not put arbitrary text there.
 */
final class CommitStamp
{
    /** The stamp file, at the root of the working tree. It is gitignored. */
    public const string FILENAME = '.commit-stamp';

    /**
     * What a hash stamp may look like, which is a bare lowercase hash and nothing else.
     *
     * The lower bound is git's shortest useful abbreviation and the upper is a full SHA-1, so
     * both `--short` output and a hash written by hand pass. Anything else, whether a path,
     * an error message or a truncated write, is treated as no answer.
     */
    private const string HASH_PATTERN = '/^[0-9a-f]{7,40}$/';

    /**
     * What a build-number stamp may look like, which is a positive integer with no leading
     * zeros.
     *
     * `git rev-list --count HEAD` emits it. Zero, a padded count, hex and a second hash are
     * refused, because this value lands in log lines, JSON and
     * {@see \App\Core\AppVersion::full()}.
     */
    private const string BUILD_PATTERN = '/^[1-9][0-9]*$/';

    /**
     * The memoized pair, null until it is resolved. An empty string means this tree carries
     * no answer for that field.
     *
     * @var array{commit: string, build: string}|null
     */
    private static ?array $stamp = null;

    private function __construct() {}

    /**
     * The commit this tree is on, or `''` when nothing here can say.
     *
     * It is memoized on a static, which is correct here rather than the usual long-lived
     * object hazard. The commit the running code was loaded from cannot change while the
     * process lives, whatever a later `git checkout` does to the files underneath it. Under
     * FrankenPHP worker mode it is read on every `GET /api/v1/system/status`, so the alternative is
     * a stat and a read per request to re-derive a value that is already fixed.
     */
    public static function commit(): string
    {
        return self::loaded()['commit'];
    }

    /**
     * The commit count this tree is on, or `''` when nothing here can say.
     *
     * It shares the memo and the file with {@see commit()}. The number is
     * `git rev-list --count HEAD` at the moment the hooks last ran, which is the counter
     * packaging stamps into `AppVersion::BUILD`.
     */
    public static function build(): string
    {
        return self::loaded()['build'];
    }

    /**
     * Drops the memo so a test can exercise a second resolution.
     *
     * Only a test calls it. The value cannot change inside a live process, for the reason
     * {@see commit()} gives for the static being safe.
     */
    public static function forget(): void
    {
        self::$stamp = null;
    }

    /**
     * Reads and validates one stamp file.
     *
     * It is public and takes a path so a test can drive it against a temp file rather than
     * the repository it is running inside, whose own stamp is whatever the hooks last wrote
     * rather than a fixture. The app calls {@see commit()} and {@see build()}.
     *
     * The lines are validated independently. A valid hash with a missing or unparseable
     * count still yields the commit, and a valid count with an unparseable hash still yields
     * the count. A missing, unreadable or empty file yields both empty.
     *
     * @return array{commit: string, build: string}
     */
    public static function readFrom(string $path): array
    {
        if (!is_file($path)) {
            return self::empty();
        }

        $raw = @file_get_contents($path);
        if ($raw === false) {
            return self::empty();
        }

        $lines = preg_split("/\r\n|\n|\r/", $raw);
        if ($lines === false) {
            return self::empty();
        }

        $hash = trim($lines[0] ?? '');
        $count = trim($lines[1] ?? '');

        return [
            'commit' => preg_match(self::HASH_PATTERN, $hash) === 1 ? $hash : '',
            'build'  => preg_match(self::BUILD_PATTERN, $count) === 1 ? $count : '',
        ];
    }

    /** Where the stamp lives. This file sits in `src/Core/Lifecycle/`, three levels down. */
    public static function defaultPath(): string
    {
        return dirname(__DIR__, 3) . '/' . self::FILENAME;
    }

    /**
     * @return array{commit: string, build: string}
     */
    private static function loaded(): array
    {
        return self::$stamp ??= self::readFrom(self::defaultPath());
    }

    /**
     * @return array{commit: string, build: string}
     */
    private static function empty(): array
    {
        return ['commit' => '', 'build' => ''];
    }
}
