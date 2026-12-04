<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;

/**
 * The folder-header path breadcrumb of the folder and tree views and the media grid's rows.
 *
 * Each segment becomes a clickable span (`path-crumb--clickable`) when it falls within a
 * configured library path, or a plain span otherwise. `data-path` is always the server path,
 * whatever the display setting says, because it is what a crumb click navigates to and what
 * the library-path match is tested against. `ui.path_display` changes the crumb labels alone.
 */
final class FolderBreadcrumb
{
    /**
     * @param PathDisplay|null $pathDisplay Without it, labels render in server form.
     * @param array<array-key, mixed> $libraryPaths Library root paths; a crumb within one is clickable.
     */
    public static function html(string $folderPath, array $libraryPaths, ?PathDisplay $pathDisplay): string
    {
        $parts = [];

        // Server-form crumbs are joined with the separator the path implies, so a
        // Windows-hosted deployment reads "C:\Media\Movies" rather than a POSIX-styled walk
        // over a drive-rooted path. Client-form crumbs use the configured client
        // filesystem's separator instead, because there the client machine rather than the
        // server path decides. See PathNormalizer::forDisplay().
        $serverSeparator = PathNormalizer::displaySeparator($folderPath);
        $clientSeparator = $pathDisplay !== null ? $pathDisplay->clientSeparator() : '/';

        // Whether a crumb for the path's root has already been emitted, so the loop knows
        // its first segment needs a separator in front of it.
        $rootEmitted = false;

        // In client-display mode the whole mount root collapses into a single crumb
        // ("z:" for "/srv/library/media"), so the crumb count differs from the segment
        // count, which is why this cannot be "translate, then explode". `$prefix` keeps
        // accumulating the server path underneath.
        $clientMount = $pathDisplay?->clientMountFor($folderPath);
        if ($clientMount !== null) {
            $prefix = $clientMount[1];
            $segments = array_values(array_filter(
                explode('/', substr($folderPath, strlen($clientMount[1]))),
                static fn(string $s): bool => $s !== '',
            ));
            $parts[] = '<span class="path-crumb path-crumb--clickable" data-path="'
                . ViewEscape::path($prefix)
                . '" role="button" tabindex="0">'
                . ViewEscape::escape($clientMount[0]) . '</span>';
            $rootEmitted = true;
        } else {
            [$prefix, $rootLabel, $rest] = self::rootOf($folderPath);
            $segments = array_values(array_filter(
                explode('/', $rest),
                static fn(string $s): bool => $s !== '',
            ));
            if ($prefix !== '') {
                // A drive or a share carries its root in its first characters rather than in
                // a leading separator, so the walk starts from it. Walked as a POSIX path,
                // `//host/share/Movies` became `/host/share/Movies` and `D:/Media` became
                // `/D:/Media`, which match no library path, so no crumb could be clicked and
                // each `data-path` named a folder that does not exist.
                $parts[] = self::crumb($rootLabel, $prefix, $libraryPaths);
                $rootEmitted = true;
            } elseif (str_starts_with($folderPath, '/') || str_starts_with($folderPath, '\\')) {
                $parts[] = '<span class="path-crumb path-sep">'
                    . ViewEscape::escape($serverSeparator) . '</span>';
            }
        }

        foreach ($segments as $i => $seg) {
            if ($i > 0 || $rootEmitted) {
                $separator = $clientMount === null ? $serverSeparator : $clientSeparator;
                $parts[] = '<span class="path-crumb path-sep">'
                    . ViewEscape::escape($separator) . '</span>';
            }
            $prefix .= '/' . $seg;
            $parts[] = self::crumb($seg, $prefix, $libraryPaths);
        }

        return implode('', $parts);
    }

    /**
     * The root of a server path, as its stored form, its label, and the rest of the path after
     * it: `//host/share` for a share, spelled with backslashes when the path is, `D:` for a
     * drive, and an empty root for a POSIX path. A Windows-form path is walked in its
     * forward-slash form, because that is the form {@see PathNormalizer::normalize()} stores
     * and a library path is matched against. A POSIX path keeps its backslashes, which are
     * legal in its names.
     *
     * @return array{string, string, string}
     */
    private static function rootOf(string $path): array
    {
        $unix = PathNormalizer::toUnix($path);
        if (preg_match('#^//[^/]+/[^/]+#', $unix, $share) === 1) {
            return [$share[0], PathNormalizer::forDisplay(substr($path, 0, strlen($share[0]))), substr($unix, strlen($share[0]))];
        }
        if (preg_match('#^[A-Za-z]:(?=/|$)#', $unix, $drive) === 1) {
            return [$drive[0], $drive[0], substr($unix, 2)];
        }

        return ['', '', $path];
    }

    /**
     * A crumb labeled `$label` for the server path `$path`, clickable with that path when it
     * falls within one of `$libraryPaths`, and plain otherwise.
     *
     * @param array<array-key, mixed> $libraryPaths
     */
    private static function crumb(string $label, string $path, array $libraryPaths): string
    {
        $normalized = PathNormalizer::normalize($path);
        foreach ($libraryPaths as $libPath) {
            $normalizedLib = PathNormalizer::normalize(Cast::toString($libPath));
            if ($normalizedLib !== '' && ($normalized === $normalizedLib || str_starts_with($normalized, $normalizedLib . '/'))) {
                return '<span class="path-crumb path-crumb--clickable" data-path="' . ViewEscape::path($path)
                    . '" role="button" tabindex="0">' . ViewEscape::escape($label) . '</span>';
            }
        }

        return '<span class="path-crumb">' . ViewEscape::escape($label) . '</span>';
    }
}
