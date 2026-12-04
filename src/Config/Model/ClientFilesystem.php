<?php

declare(strict_types=1);

namespace App\Config\Model;

use App\Core\Utils\PathNormalizer;

/**
 * Filesystem rules for paths on the machine browsing the web UI.
 *
 * The browser's operating system is not a reliable authority: the same deployment
 * may be opened remotely, user-agent data can be reduced, and Windows accepts both
 * slash directions. Path Translation therefore stores this choice explicitly and
 * uses it for client-root validation, case matching, and native path presentation.
 */
enum ClientFilesystem: string
{
    case Windows = 'windows';
    case Posix = 'posix';

    /** Normalize a configured client mount root to the map's internal slash form. */
    public function normalizeRoot(string $root): string
    {
        $normalized = PathNormalizer::normalize($root);
        if ($this === self::Windows && preg_match('/^[a-z]:/i', $normalized) === 1) {
            return strtoupper($normalized[0]) . substr($normalized, 1);
        }

        return $normalized;
    }

    /** Whether a normalized value is an absolute mount root for this filesystem. */
    public function acceptsRoot(string $root): bool
    {
        if ($this === self::Windows) {
            return preg_match('#^[A-Z]:(?:/.*)?$#', $root) === 1
                || preg_match('#^//[^/]+/[^/]+(?:/.*)?$#', $root) === 1;
        }

        return str_starts_with($root, '/') && !str_starts_with($root, '//');
    }

    /** Compare canonical client paths with the filesystem's case semantics. */
    public function comparisonKey(string $path): string
    {
        return $this === self::Windows ? strtolower($path) : $path;
    }

    /** Render a canonical client path with its native separator convention. */
    public function display(string $path): string
    {
        return $this === self::Windows ? str_replace('/', '\\', $path) : $path;
    }

    public function separator(): string
    {
        return $this === self::Windows ? '\\' : '/';
    }
}
