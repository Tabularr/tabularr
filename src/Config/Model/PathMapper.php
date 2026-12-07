<?php

declare(strict_types=1);

namespace App\Config\Model;

use App\Config\LibraryPathSpelling;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;

/**
 * Translates a path as a remote source reports it into the local path this application
 * indexes, using an ordered set of prefix rules from remote to local. A Plex `Part.file`, a
 * Jellyfin or Emby `MediaSources[].Path` and a Servarr path are all remote paths, and the
 * rules live in `connections.<key>.path_mappings` in config.json;
 * {@see \App\Connections\Registry\ConnectionPathMappingStore} says why they sit beside their
 * connection rather than in a table of their own.
 *
 * The longest remote prefix wins, so nested mappings resolve deterministically. Both slash
 * styles are tolerated on input, and the output keeps the local prefix's style. A remote
 * prefix with a drive letter or a UNC share matches in any case, and any other remote prefix
 * matches byte for byte. With no rules the mapper is the identity function, which is the case
 * when the app and the media server see the same absolute paths, as on the development host.
 *
 * One remote prefix may have several local answers. A server exports one tree, the machine
 * running this app may reach that tree by more than one route, and the remote path does not
 * say which route a given file is under. A library split across `Z:`, `V:` and a UNC share,
 * all served from `/srv/library/media`, is three rules with an identical remote prefix and
 * three different local prefixes, each correct for part of the library.
 *
 * {@see toLocal()} answers with the first, which is all a caller that must produce exactly
 * one path can use. A caller asking a question about a remote path, such as whether this
 * library overlaps its own or whether it indexed this file, uses
 * {@see toLocalCandidates()} and accepts a hit on any of them. Answering such a question
 * from `toLocal()` alone discards the other rules, so the extra mappings look configured
 * and never match anything.
 *
 * A local prefix compares the way this host's filesystem compares names, so on Windows a
 * rule typed `Z:/TV` covers a library stored as `z:/tv`. A mapper built with the library
 * paths it serves gives each local candidate under one of them that path's configured
 * spelling, which is the spelling `media_files.file_path` stores.
 */
final class PathMapper
{
    /** @var list<array{remote: string, local: string}> ordered longest-remote-first */
    private readonly array $rules;

    /** @var list<array{remote: string, local: string}> the same rules, longest local first */
    private readonly array $inverseRules;

    /** Where a refused remote path is logged, or null for a mapper whose callers log it. */
    private ResultHandler|LoggerInterface|null $refusalLog = null;

    /** The `__METHOD__` of the place that gave the refusal log, which each line names. */
    private string $refusalOrigin = '';

    /** @var array<string, true> the remote paths this mapper refused and logged */
    private array $loggedRefusals = [];

    /**
     * @param list<array{remote: string, local: string}> $mappings as stored under a
     *        connection's `path_mappings` in config.json
     * @param list<string> $localRoots the library paths whose configured spelling a local
     *        candidate under them takes
     */
    public function __construct(array $mappings, private readonly array $localRoots = [])
    {
        $rules = [];
        foreach ($mappings as $mapping) {
            $remote = self::normalizeSlashes($mapping['remote'] ?? '');
            $local = trim($mapping['local'] ?? '');
            if ($remote === '' || $local === '') {
                continue;
            }
            $rules[] = ['remote' => $remote, 'local' => $local];
        }
        // Stable since PHP 8.0, so rules of equal prefix length keep the order they were
        // configured in, which is the order the candidate lists come back in.
        $inverse = $rules;
        usort($rules, static fn(array $a, array $b): int => strlen($b['remote']) <=> strlen($a['remote']));
        usort($inverse, static fn(array $a, array $b): int => strlen($b['local']) <=> strlen($a['local']));
        $this->rules = $rules;
        $this->inverseRules = $inverse;
    }

    /**
     * Maps a remote path to its local equivalent, or returns the input unchanged
     * when no rule matches.
     *
     * The first of {@see toLocalCandidates()}, for a caller that must name exactly one path,
     * such as a display string or a path to hand to the filesystem. A caller deciding
     * whether a remote path corresponds to something it holds wants the full list. Null for a
     * path the mapper refuses, as {@see localCandidatesOf()} says.
     */
    public function toLocal(string $remotePath): ?string
    {
        return $this->toLocalCandidates($remotePath)[0] ?? null;
    }

    /**
     * Every local path this remote path could name, or an empty list for a path the mapper
     * refuses. A mapper given {@see withRefusalLog()} logs the refusal the first time it meets
     * the path, and {@see localCandidatesOf()} gives the same list with the reason for a
     * refusal, for a caller that logs it itself.
     *
     * @return list<string>
     * @phpstan-impure
     */
    public function toLocalCandidates(string $remotePath): array
    {
        $candidates = $this->localCandidatesOf($remotePath);
        if ($candidates->isSuccess()) {
            return $candidates->getValue();
        }
        if ($this->refusalLog === null || isset($this->loggedRefusals[$remotePath])) {
            return [];
        }
        $this->loggedRefusals[$remotePath] = true;
        if ($this->refusalLog instanceof ResultHandler) {
            $candidates->log($this->refusalLog, $this->refusalOrigin);
        } else {
            $this->refusalLog->log($candidates->getLogLevel(), $candidates->getMessage(), $candidates->getCategory() ?? LogCategory::forClass(self::class), $this->refusalOrigin);
        }

        return [];
    }

    /**
     * A copy of this mapper that logs each remote path it refuses, once, at Warning.
     *
     * The place that builds a mapper for a connection gives it the refusal log, so every helper
     * the mapper is handed to logs a refusal without a logger of its own, and a sync that asks
     * about one location many times logs it once. {@see toLocalCandidates()} and
     * {@see toLocal()} log through it, and {@see localCandidatesOf()} never does, because its
     * caller gets the refusal and logs it itself.
     *
     * A class that holds a logger and no result handler, such as a probe that builds its
     * mapper in a closure, hands the logger, and the line is written at the refusal's level.
     *
     * @param string $origin the `__METHOD__` of the place that built the mapper
     */
    public function withRefusalLog(ResultHandler|LoggerInterface $results, string $origin): self
    {
        $copy = clone $this;
        $copy->refusalLog = $results;
        $copy->refusalOrigin = $origin;
        $copy->loggedRefusals = [];

        return $copy;
    }

    /**
     * Every local path this remote path could name, one per matching rule, ordered
     * longest-remote-prefix-first and then by the order the rules were configured.
     *
     * Never empty on success. With no matching rule the only candidate is the input itself,
     * which keeps the identity case, where the app and the server see the same paths, a
     * one-element list rather than a special case every caller writes out.
     *
     * A remote path is text the service chose, and one that holds a NUL byte names no file and
     * would make PHP 8.6 throw at the first stat call, so it is refused as a failed Result at
     * Warning, rules or none, and no local path is made from it.
     *
     * @return Result<non-empty-list<string>>
     */
    public function localCandidatesOf(string $remotePath): Result
    {
        $checked = PathNormalizer::refuseNulByte($remotePath, 'The path a connection sent');
        if ($checked->isFailure()) {
            return $checked;
        }

        return Result::successWithArray($this->mappedCandidates($remotePath), '', LogLevel::Debug);
    }

    /** @return non-empty-list<string> */
    private function mappedCandidates(string $remotePath): array
    {
        $normalized = PathNormalizer::toUnix($remotePath);
        $candidates = [];
        foreach ($this->rules as $rule) {
            $remote = $rule['remote'];
            // A Windows remote prefix matches in any case, as the service's own filesystem
            // compares names.
            if (PathNormalizer::isUnderRemoteRoot($normalized, $remote)) {
                // The match is made against the rtrimmed prefix, so the cut is made at the
                // same place. Cutting at strlen($remote) agrees with it for every prefix
                // carrying at most one trailing separator and eats one character of the
                // suffix for every prefix carrying two. The inverse direction below cuts at
                // the rtrimmed length.
                $suffix = substr($normalized, strlen(rtrim($remote, '/')));
                $candidate = $this->spelledLocally(rtrim($rule['local'], '/\\') . '/' . ltrim($suffix, '/'));
                // Two rules can translate to the same place, through a duplicate row or two
                // remote prefixes that share a local root. The caller runs a query or a
                // comparison per candidate, so the de-duplication is paid once here.
                if (!in_array($candidate, $candidates, true)) {
                    $candidates[] = $candidate;
                }
            }
        }

        return $candidates === [] ? [$this->spelledLocally($remotePath)] : $candidates;
    }

    /**
     * The mirror image: every path the remote side could be calling one of this app's local
     * paths, ordered longest local prefix first.
     *
     * It lets a caller ask a question of a remote catalog keyed by the remote's own paths
     * without rebuilding that catalog. Radarr's bulk endpoint answers with tens of thousands
     * of items keyed by its paths, and re-keying them all into this app's vocabulary costs a
     * second index over the whole library, where translating the one path being asked about
     * costs nothing and answers the same question.
     *
     * Never empty, for the same reason {@see toLocalCandidates()} is not.
     *
     * @return non-empty-list<string>
     */
    public function toRemoteCandidates(string $localPath): array
    {
        $normalized = PathNormalizer::toUnix($localPath);
        $candidates = [];
        foreach ($this->inverseRules as $rule) {
            $suffix = self::suffixUnderLocal($normalized, $rule['local']);
            if ($suffix !== null) {
                $candidate = rtrim($rule['remote'], '/') . '/' . ltrim($suffix, '/');
                if (!in_array($candidate, $candidates, true)) {
                    $candidates[] = $candidate;
                }
            }
        }

        return $candidates === [] ? [$localPath] : $candidates;
    }

    /** Returns the sole normalized remote path, or null when several destinations remain. */
    public function toUniqueRemote(string $localPath): ?string
    {
        $candidates = $this->toNormalizedRemoteCandidates($localPath);

        return count($candidates) === 1 ? $candidates[0] : null;
    }

    /**
     * Returns the distinct remote candidates in canonical storage form, for destination checks
     * and refusal logs.
     *
     * @return non-empty-list<string>
     */
    public function toNormalizedRemoteCandidates(string $localPath): array
    {
        return array_values(array_unique(array_map(
            PathNormalizer::normalize(...),
            $this->toRemoteCandidates($localPath),
        )));
    }

    /**
     * Whether $localPath sits under one of this connection's mapped local roots.
     *
     * It is the question "did the person point this connection at the tree this path is in",
     * and it is true for every path when the connection has no rules, because a mapper with no
     * rules is the identity function and states no root to narrow by. A caller using this to
     * refuse a match therefore refuses nothing on an install where the app and the service see
     * the same absolute paths, which is the honest answer: nothing was configured to say
     * otherwise.
     *
     * {@see \App\Connections\Servarr\Services\ServarrSyncService} uses it on its external-id fallback,
     * which asks the service for whatever item carries the id in a title's folder name and
     * would otherwise bind a title in a tree this connection was never pointed at.
     */
    public function coversLocalPath(string $localPath): bool
    {
        if ($this->inverseRules === []) {
            return true;
        }

        $normalized = self::normalizeSlashes($localPath);
        foreach ($this->inverseRules as $rule) {
            if (rtrim(self::normalizeSlashes($rule['local']), '/') !== ''
                && self::suffixUnderLocal($normalized, $rule['local']) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The part of a slash-normalized local path below a rule's local prefix, or null when the
     * prefix does not hold it. The prefix compares as this host's filesystem compares names,
     * and the cut is verified on the unfolded strings, because the fold may change length.
     */
    private static function suffixUnderLocal(string $normalized, string $local): ?string
    {
        $local = self::normalizeSlashes($local);
        if ($local === '') {
            return null;
        }
        $prefix = rtrim($local, '/');
        $length = strlen($prefix);
        if (strlen($normalized) < $length) {
            return null;
        }
        $rest = substr($normalized, $length);
        if ($rest !== '' && $rest[0] !== '/') {
            return null;
        }
        $head = substr($normalized, 0, $length);

        return $head === $prefix || PathNormalizer::equalsOnDisk($head, $prefix) ? $rest : null;
    }

    /** A local candidate in the configured spelling of the library path that holds it. */
    private function spelledLocally(string $candidate): string
    {
        if ($this->localRoots === []) {
            return $candidate;
        }

        return LibraryPathSpelling::respellUnderRoots($this->localRoots, $candidate) ?? $candidate;
    }

    /**
     * The one canonical spelling of a mapping prefix, applied before a rule is stored.
     *
     * Matching is tolerant, because {@see normalizeSlashes()} accepts either separator and
     * both directions `rtrim` a trailing slash, so this changes no lookup's answer. What it
     * changes is the stored value, which matters twice.
     *
     * Two rows that differ only in spelling, such as `Z:` and `Z:/` or `Z:\Videos` and
     * `Z:/Videos`, are one rule. The duplicate check compares the stored pair, so without
     * this the same route is saved twice and every lookup asks the same question twice.
     *
     * The value is shown back to the user in the editor, and a field that keeps whatever was
     * pasted teaches nothing about which forms are equivalent.
     *
     * The rules are to trim, turn backslashes into forward slashes, collapse repeated
     * separators and drop the trailing one. A leading `//` survives, because that is a UNC
     * root such as `//RaiDrive-Administrator/media` rather than a doubled separator, and a
     * prefix that is nothing but a root, `/` or `//`, is returned unchanged rather than
     * emptied, since the constructor drops an empty prefix.
     */
    public static function normalizePrefix(string $prefix): string
    {
        $normalized = self::normalizeSlashes($prefix);
        if ($normalized === '') {
            return '';
        }

        $leadingUnc = str_starts_with($normalized, '//');
        // Collapse interior runs on the remainder, so the UNC root is never one of them.
        $body = $leadingUnc ? substr($normalized, 2) : $normalized;
        $body = (string) preg_replace('#/{2,}#', '/', $body);
        $normalized = ($leadingUnc ? '//' : '') . $body;

        $trimmed = rtrim($normalized, '/');

        // "/" and "//" trim to nothing and are kept, because the caller asked for a root.
        return $trimmed === '' ? $normalized : $trimmed;
    }

    private static function normalizeSlashes(string $path): string
    {
        return PathNormalizer::toUnix(trim($path));
    }
}
