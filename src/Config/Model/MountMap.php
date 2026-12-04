<?php

declare(strict_types=1);

namespace App\Config\Model;

use App\Core\Utils\PathNormalizer;

/**
 * A typed, validated view of the deployment's client-root to server-path topology.
 *
 * The mapping is the `path_mappings.client_mounts` section of config.json, normalized once
 * at config load by {@see \App\Config\Loading\ConfigNormalizer::normalizeMountMap()} and
 * exposed through {@see \App\Config\Config::getMountMap()}. Changing the Samba topology is
 * therefore a config edit rather than a code change.
 *
 * The section was called `windows_mounts` before the map became direction-neutral. There is
 * deliberately no fallback read of the old key. {@see \App\Config\Writing\ConfigJsonStore}
 * strips it on the next write, so a pre-rename config.json is cleaned up rather than
 * carrying a key nothing reads. An absent `client_mounts` normalizes to the built-in
 * default, so such a file keeps working until then.
 *
 * The vocabulary is deliberately client and server rather than Windows and Linux, because
 * the same table answers both directions: a path pasted the way the client sees it, and the
 * path the client would see. The explicit {@see ClientFilesystem} controls the client-root
 * syntax, the case matching and the native display separators.
 *
 * The two directions, {@see mapClientToServer()} and {@see mapServerToClient()}, are pure
 * functions over the immutable map, so this is a `final readonly` value object with
 * behavior over its own data. The runtime logging of an unmapped prefix lives in the
 * injectable {@see \App\Core\Utils\MountMapResolver}, and this object has no logger.
 */
final readonly class MountMap
{
    /** @var array<string, string> */
    private array $clientMounts;

    /**
     * @param array<string, string> $clientMounts maps a client root onto an absolute server path
     */
    public function __construct(
        array $clientMounts,
        private ClientFilesystem $clientFilesystem = ClientFilesystem::Windows,
    ) {
        $normalized = [];
        foreach ($clientMounts as $root => $mount) {
            $normalized[$this->clientFilesystem->normalizeRoot($root)] = PathNormalizer::normalize($mount);
        }
        $this->clientMounts = $normalized;
    }

    /** @return array<string, string> */
    public function all(): array
    {
        return $this->clientMounts;
    }

    public function isEmpty(): bool
    {
        return $this->clientMounts === [];
    }

    public function clientFilesystem(): ClientFilesystem
    {
        return $this->clientFilesystem;
    }

    /**
     * Map the most-specific leading client root to its server equivalent. Paths
     * outside every mapped root are returned unchanged.
     */
    public function mapClientToServer(string $path): string
    {
        $canonicalPath = $this->clientFilesystem === ClientFilesystem::Windows
            ? PathNormalizer::toUnix($path)
            : $path;
        $pathKey = $this->clientFilesystem->comparisonKey($canonicalPath);
        $bestRoot = null;
        $bestMount = '';
        $bestLength = 0;

        foreach ($this->clientMounts as $root => $mount) {
            $rootKey = $this->clientFilesystem->comparisonKey($root);
            if ($pathKey !== $rootKey && !str_starts_with($pathKey, $rootKey . '/')) {
                continue;
            }
            if (strlen($root) > $bestLength) {
                $bestRoot = $root;
                $bestMount = $mount;
                $bestLength = strlen($root);
            }
        }

        return $bestRoot === null
            ? $path
            : $bestMount . substr($canonicalPath, strlen($bestRoot));
    }

    /**
     * The inverse of {@see mapClientToServer()}. It rewrites the server mount root a path
     * sits under to its client root. It is used when measuring how long a path will be once
     * a client sees it, by the row actions that copy a path as the client sees it, and by
     * every `ui.path_display=client` surface through
     * {@see \App\Web\Presenters\PathDisplay}.
     *
     * Only a leading, segment-aligned mount root translates. `/mnt/media2` under a mount of
     * `z:` to `/mnt/media` stays untouched rather than becoming `z:2`, and a mount root
     * appearing mid-path never rewrites. A bare `str_replace()` over every mount produces
     * those mistranslations. Keep these rules in step with the JavaScript mirror in
     * `web/assets/js/app/client-paths.js`, because both sides are pinned against
     * `tests/Fixtures/path-display-vectors.json`.
     */
    public function mapServerToClient(string $path): string
    {
        $found = $this->serverMountFor($path);
        if ($found === null) {
            return $path;
        }

        [$prefix, $root] = $found;

        $clientPath = $prefix . substr(PathNormalizer::toUnix($path), strlen($root));

        return $this->clientFilesystem->display($clientPath);
    }

    /**
     * The mount `$path` sits under, as a pair of the client root and the server mount root,
     * or null when no configured mount covers it. A mount covers a path only when it is the
     * whole path or a slash-aligned leading prefix of it, and the longest such root wins,
     * so nested mounts resolve to the specific one regardless of config order.
     *
     * This is the one matching rule for the server-to-client direction. Both
     * {@see mapServerToClient()} and the breadcrumb builders, through
     * {@see \App\Web\Presenters\PathDisplay::clientMountFor()}, resolve through it, so a
     * path cell and the breadcrumb above it cannot disagree about which mount a path
     * belongs to.
     *
     * @return array{0: string, 1: string}|null
     */
    public function serverMountFor(string $path): ?array
    {
        $best = null;
        $bestLength = 0;
        foreach ($this->clientMounts as $prefix => $mount) {
            $root = rtrim($mount, '/');
            if ($root === '' || !($path === $root || str_starts_with($path, $root . '/'))) {
                continue;
            }
            if (strlen($root) > $bestLength) {
                $best = [$this->clientFilesystem->display($prefix), $root];
                $bestLength = strlen($root);
            }
        }

        return $best;
    }

    /**
     * The uppercased leading prefix of a client-style path, such as "Z:", when this map has
     * no mapping for it, or null when the path has no prefix or its prefix is mapped. It
     * lets the resolver log an unmapped prefix at debug.
     */
    public function unmappedPrefix(string $path): ?string
    {
        if (preg_match('/^([a-zA-Z]:)/', $path, $matches) !== 1) {
            return null;
        }

        $prefix = strtoupper($matches[1]);
        foreach (array_keys($this->clientMounts) as $root) {
            if ($root === $prefix || str_starts_with($root, $prefix . '/')) {
                return null;
            }
        }

        return $prefix;
    }
}
