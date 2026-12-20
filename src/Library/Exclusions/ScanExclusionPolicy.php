<?php

declare(strict_types=1);

namespace App\Library\Exclusions;

use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TrashDirectoryNames;
use App\Core\Utils\PathNormalizer;

/**
 * The compiled, immutable answer to what this install refuses to index and what it indexes
 * without ever enriching. It is built once per run and asked per file.
 *
 * | | Tier A, Ignore | Tier B, index and never enrich |
 * |---|---|---|
 * | Question | {@see isIgnored()} | {@see suppressesEnrichment()} |
 * | Enforced at | the disk walk ({@see \App\Library\Exclusions\FileFilter}) | every point that would write a satellite row |
 * | The file | never enters `media_files` | is a normal, visible row |
 * | Gets mediainfo, Servarr or media-server rows | no | no |
 * | Only-list | `$indexOnlyExtensions` | `$enrichOnlyExtensions` |
 * | Exclude lists | `$ignoreExtensions`, `$ignoreRegexes` | `$noEnrichExtensions`, `$noEnrichRegexes` |
 *
 * Tier A is for a file that is not part of the library in any sense, such as a `.nfo`, a
 * `Thumbs.db` or a `.trash` folder. Tier B is for a file worth seeing, such as a bonus
 * feature, a sample or an artwork folder, that is not worth a mediainfo probe, a Sonarr
 * lookup or a Plex part.
 *
 * Each tier is an optional only-list and a set of exclusions. A blacklist cannot express
 * "everything except audio and video", because an unanticipated extension such as `iso`,
 * `exe` or `part` passes through it. Each tier therefore carries an only-list of extensions,
 * and the two compose with AND: a file passes when its extension is in the only-list and no
 * exclude rule catches it. An empty only-list means every extension and costs one
 * array-empty test.
 *
 * A file whose {@see extensionOf()} is `''`, a dot-file, an extensionless name or a trailing
 * dot, is never in an only-list, so a configured only-list excludes all of them. That is the
 * reading of "only index audio and video" the settings field's hint states.
 *
 * That reading is about files. A directory name has no extension either, and answering
 * ignored for every folder would be a different statement, so the one caller that asks about
 * a directory asks {@see isIgnoredDirectory()}, which applies Tier A's path rules alone.
 *
 * Both tiers are functions of the path and nothing about a file's tier is stored, which keeps
 * the feature cheap and correct:
 *
 *  - It needs no column on `media_files`, which takes no new columns, and no side table.
 *  - A rule edited in Settings takes effect on the next read, with no reconciliation pass and
 *    no window where the stored verdict and the configured rule disagree.
 *  - The per-file cost is a hash lookup, plus a few anchored `preg_match` calls with no
 *    user-controlled quantifiers when path rules exist.
 *
 * An install with no rules configured pays nothing, because {@see hasIgnoreRules()} and
 * {@see hasEnrichmentRules()} are false and every caller short-circuits on them.
 *
 * {@see extensionOf()} reproduces {@see \App\Library\Scanner\FileChangeClassifier}'s
 * extension rule rather than calling `pathinfo()`, because the same verdict has to be
 * reachable from SQL. The Tier-B predicate that narrows the mediainfo gap-fill compares
 * against `media_files.file_extension`, which that classifier wrote, and two differing rules
 * would let a file be skipped in memory and re-selected by the query on every scan, which is
 * the outcome docs/LIBRARY_SCAN_CONTRACT.md exists to prevent.
 *
 * The class is not `final`, and not for extension either. A dozen collaborators reach it
 * through {@see ScanExclusionPolicyFactory}, their own tests have no interest in exclusions,
 * and a doubled policy answering false to everything is the neutral default all of them want.
 * The constructor is private, so real instances come only from {@see none()} and
 * {@see fromLists()}.
 */
class ScanExclusionPolicy
{
    /**
     * @param array<string, true> $ignoreExtensions      Lowercase, dot-less; Tier A.
     * @param list<string>        $ignoreRegexes         Compiled from Tier A globs.
     * @param array<string, true> $noEnrichExtensions    Lowercase, dot-less; Tier B.
     * @param list<string>        $noEnrichRegexes       Compiled from Tier B globs.
     * @param list<string>        $noEnrichGlobs         Tier B globs in SQLite `GLOB` form.
     * @param array<string, true> $indexOnlyExtensions   Lowercase, dot-less; Tier A only-list. Empty = every extension.
     * @param array<string, true> $enrichOnlyExtensions  Lowercase, dot-less; Tier B only-list. Empty = every extension.
     * @param list<string>        $ignoreGlobs           Tier A globs in SQLite `GLOB` form.
     * @param AppFolderRule|null  $appFolders            The app's own folders a person chose at or in a library.
     */
    private function __construct(
        private readonly array $ignoreExtensions,
        private readonly array $ignoreRegexes,
        private readonly array $noEnrichExtensions,
        private readonly array $noEnrichRegexes,
        private readonly array $noEnrichGlobs,
        private readonly array $indexOnlyExtensions,
        private readonly array $enrichOnlyExtensions,
        private readonly array $ignoreGlobs,
        private readonly ?AppFolderRule $appFolders = null,
    ) {}

    /** The policy of an install that has configured nothing, where every question is false. */
    public static function none(): self
    {
        return new self([], [], [], [], [], [], [], []);
    }

    /**
     * Builds a policy from already-parsed lists.
     *
     * A malformed glob is dropped here rather than reported, because a pattern is validated
     * when it is saved and a scan must not die on a bad one. The factory logs what it dropped.
     *
     * The two only-lists are appended rather than paired with their tier's exclude lists, so
     * every existing caller keeps its four-argument shape.
     *
     * @param list<string> $ignoreExtensions
     * @param list<string> $ignorePatterns
     * @param list<string> $noEnrichExtensions
     * @param list<string> $noEnrichPatterns
     * @param list<string> $indexOnlyExtensions
     * @param list<string> $enrichOnlyExtensions
     */
    public static function fromLists(
        array $ignoreExtensions,
        array $ignorePatterns,
        array $noEnrichExtensions,
        array $noEnrichPatterns,
        array $indexOnlyExtensions = [],
        array $enrichOnlyExtensions = [],
    ): self {
        $keptNoEnrichGlobs = [];
        $noEnrichRegexes = [];
        foreach ($noEnrichPatterns as $pattern) {
            $compiled = GlobPattern::compile($pattern);
            if ($compiled === null) {
                continue;
            }
            $noEnrichRegexes[] = $compiled;
            $keptNoEnrichGlobs[] = GlobPattern::toSqliteGlob($pattern);
        }

        $keptIgnoreGlobs = [];
        $ignoreRegexes = [];
        foreach ($ignorePatterns as $pattern) {
            $compiled = GlobPattern::compile($pattern);
            if ($compiled !== null) {
                $ignoreRegexes[] = $compiled;
                $keptIgnoreGlobs[] = GlobPattern::toSqliteGlob($pattern);
            }
        }

        return new self(
            self::toSet($ignoreExtensions),
            $ignoreRegexes,
            self::toSet($noEnrichExtensions),
            $noEnrichRegexes,
            $keptNoEnrichGlobs,
            self::toSet($indexOnlyExtensions),
            self::toSet($enrichOnlyExtensions),
            $keptIgnoreGlobs,
        );
    }

    /** This policy with the app's own chosen folders left out too, or itself when none lies at or in a library. */
    public function withAppFolders(?AppFolderRule $appFolders): self
    {
        return $appFolders === null ? $this : clone($this, ['appFolders' => $appFolders]);
    }

    /**
     * Whether the path is one of the app's own files in a library: anything in its trash, temp, or
     * transcode folders, a trashed copy, a write probe's file, or a file that waits while files trade
     * names. No setting indexes one.
     */
    public function isAppFile(string $path): bool
    {
        return TempDirectoryNames::isInsideOutputTemp($path)
            || TrashDirectoryNames::isInsideTrash($path)
            || TrashDirectoryNames::isTrashedCopy($path)
            || TempDirectoryNames::isWriteProbe($path)
            || TempDirectoryNames::isInTradingNamesFolder($path)
            || $this->isAppFolder($path);
    }

    /** Whether the path is a trash, temp, or transcode folder a person chose inside a library, or lies in one. */
    public function isAppFolder(string $path): bool
    {
        return $this->appFolders !== null && $this->appFolders->covers($path);
    }

    /** Tier A: the file is not indexed, and an indexed one is retired by the scan pipeline. */
    public function isIgnored(string $path): bool
    {
        // Built in, ahead of every user rule and independent of whether any exist. A path
        // inside the app's own output temp directory is a file the app is in the middle of
        // writing, and indexing one produces a library row for something that will not exist
        // in a minute. A path inside a `.trash` is a copy the app already took out of the
        // library, and indexing it would put the file back in the table as a duplicate. A
        // path inside a NAS recycle bin or snapshot is a copy too, kept by the NAS.
        // Being first also means it holds on an install with no exclusion rules configured,
        // and returning true here retires an indexed row that pointed inside one.
        if ($this->isAppFile($path) || SystemFolderNames::isInsideSystemFolder($path)) {
            return true;
        }

        if ($this->indexOnlyExtensions === [] && $this->ignoreExtensions === [] && $this->ignoreRegexes === []) {
            return false;
        }

        // The only-list first, because it is a single hash lookup and an extension outside it
        // is settled without consulting the exclude rules.
        if ($this->indexOnlyExtensions !== [] && !isset($this->indexOnlyExtensions[self::extensionOf($path)])) {
            return true;
        }

        return $this->matches($path, $this->ignoreExtensions, $this->ignoreRegexes);
    }

    /**
     * Tier A for a path that is a directory rather than a file, applying the path rules
     * alone.
     *
     * A directory has no extension, and {@see extensionOf()} answers `''` for almost every
     * folder name. Under an exclude list that is harmless, because `''` is never a key in one
     * either. Under an only-list it is not: `''` is not in the only-list, so {@see isIgnored()}
     * would call every directory ignored, and the one caller that asks about a directory,
     * {@see \App\Library\Watch\WatchDuty} on an inotify `ISDIR` event, would drop the
     * arrival of a whole season folder. That event is the only one a `mv` of a tree produces,
     * so the folder would never be scanned.
     *
     * A directory is therefore judged by the path globs alone. Those are the tier's rules
     * written with a folder in mind, such as a pattern naming `Extras` or `.trash`, and they
     * work here unchanged.
     *
     * The disk walk needs none of this, because {@see \App\Library\Scanner\FileSearch} skips
     * directories before {@see \App\Library\Exclusions\FileFilter::accepts()} sees them, so an
     * only-list cannot prune the tree.
     */
    public function isIgnoredDirectory(string $path): bool
    {
        // The same built-in rule as isIgnored(), about the directory itself, so an inotify
        // ISDIR event for a `.tmp/` or `.trash/` the app just created does not become a scan.
        // A folder is never a trashed copy or a write probe's file.
        if (TempDirectoryNames::isInsideOutputTemp($path)
            || TrashDirectoryNames::isInsideTrash($path)
            || TempDirectoryNames::isInTradingNamesFolder($path)
            || $this->isAppFolder($path)
            || SystemFolderNames::isInsideSystemFolder($path)) {
            return true;
        }

        if ($this->ignoreRegexes === []) {
            return false;
        }

        return $this->matches($path, [], $this->ignoreRegexes);
    }

    /** Tier B: the file is indexed and visible, and never gets a satellite row. */
    public function suppressesEnrichment(string $path): bool
    {
        if ($this->enrichOnlyExtensions === [] && $this->noEnrichExtensions === [] && $this->noEnrichRegexes === []) {
            return false;
        }

        if ($this->enrichOnlyExtensions !== [] && !isset($this->enrichOnlyExtensions[self::extensionOf($path)])) {
            return true;
        }

        return $this->matches($path, $this->noEnrichExtensions, $this->noEnrichRegexes);
    }

    public function hasIgnoreRules(): bool
    {
        return $this->indexOnlyExtensions !== [] || $this->ignoreExtensions !== [] || $this->ignoreRegexes !== [];
    }

    public function hasEnrichmentRules(): bool
    {
        return $this->enrichOnlyExtensions !== [] || $this->noEnrichExtensions !== [] || $this->noEnrichGlobs !== [];
    }

    /**
     * The Tier-B extensions, for the SQL predicate that narrows the mediainfo gap-fill.
     *
     * @return list<string>
     */
    public function noEnrichExtensions(): array
    {
        // PHP turns an all-digit array key into an int, so without the cast an extension
        // like `.1` reaches the query as an integer binding and never equals the TEXT column
        // it is compared against.
        return array_map(static fn(int|string $ext): string => (string) $ext, array_keys($this->noEnrichExtensions));
    }

    /**
     * The Tier-B only-list, for the same predicate's `IN` clause.
     *
     * @return list<string>
     */
    public function enrichOnlyExtensions(): array
    {
        // The same int-key cast as noEnrichExtensions(), for the same reason.
        return array_map(static fn(int|string $ext): string => (string) $ext, array_keys($this->enrichOnlyExtensions));
    }

    /**
     * The Tier-A only-list, for the count of the files a change of the rules retires.
     *
     * @return list<string>
     */
    public function indexOnlyExtensions(): array
    {
        return array_map(static fn(int|string $ext): string => (string) $ext, array_keys($this->indexOnlyExtensions));
    }

    /**
     * The Tier-A extensions, for the same count.
     *
     * @return list<string>
     */
    public function ignoreExtensions(): array
    {
        return array_map(static fn(int|string $ext): string => (string) $ext, array_keys($this->ignoreExtensions));
    }

    /**
     * The Tier-A path globs in SQLite `GLOB` form, for the same count.
     *
     * @return list<string>
     */
    public function ignoreGlobs(): array
    {
        return $this->ignoreGlobs;
    }

    /**
     * The Tier-B path globs in SQLite `GLOB` form, for the same predicate.
     *
     * @return list<string>
     */
    public function noEnrichGlobs(): array
    {
        return $this->noEnrichGlobs;
    }

    /**
     * The extension a path is judged by: lowercase, dot-less, and empty for a dot-file such
     * as `.nfo` or for a trailing dot. It is the rule
     * {@see \App\Library\Scanner\FileChangeClassifier} used to fill
     * `media_files.file_extension`. A dot-file belongs to the hidden-files toggle.
     */
    public static function extensionOf(string $path): string
    {
        $filename = basename($path);
        $lastDot = strrpos($filename, '.');
        if ($lastDot === false || $lastDot === 0 || $lastDot === strlen($filename) - 1) {
            return '';
        }

        return strtolower(substr($filename, $lastDot + 1));
    }

    /**
     * @param array<string, true> $extensions
     * @param list<string>        $regexes
     */
    private function matches(string $path, array $extensions, array $regexes): bool
    {
        if ($extensions !== [] && isset($extensions[self::extensionOf($path)])) {
            return true;
        }

        if ($regexes === []) {
            return false;
        }

        $subject = strtolower(PathNormalizer::toUnix($path));
        foreach ($regexes as $regex) {
            if (preg_match($regex, $subject) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Normalizes here rather than trusting the caller.
     *
     * {@see ExtensionListParser} lowercases and strips the dot, and this class is also built
     * directly by tests and by anything assembling a policy from another source. An unfolded
     * entry fails without a symptom: the in-memory check stops matching, because it compares
     * against an already-lowercased extension, while the SQL clause carries `'NFO'` into a
     * `lower(...) NOT IN (...)` that can never be true.
     *
     * The only-lists run the same risk with the polarity reversed and a wider blast radius. An
     * un-lowercased `'MKV'` in an only-list makes the in-memory check exclude every real
     * `.mkv` while the SQL `IN` clause never matches one, so most of a library stops being
     * enriched at once.
     *
     * @param list<string> $values
     * @return array<string, true>
     */
    private static function toSet(array $values): array
    {
        $set = [];
        foreach ($values as $value) {
            $value = ltrim(strtolower(trim($value)), '.');
            if ($value !== '') {
                $set[$value] = true;
            }
        }

        return $set;
    }
}
