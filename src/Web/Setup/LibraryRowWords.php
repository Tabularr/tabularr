<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\Model\Library;
use App\Config\Model\MediaKind;
use App\Web\Config\Icon;

/** The icon, the kind, and the lists a Libraries step row shows. */
final class LibraryRowWords
{
    /** @param list<MediaKind> $kinds */
    public static function icon(array $kinds): Icon
    {
        if (count($kinds) !== 1) {
            return Icon::LibrariesPage;
        }

        return match ($kinds[0]) {
            MediaKind::Movie  => Icon::MovieType,
            MediaKind::Series => Icon::SeriesType,
            MediaKind::Music  => Icon::MusicLibraryType,
        };
    }

    /**
     * The kinds as the row's badge names them, such as Series and Movie, or Other for none, as the
     * Media Type of a library path calls a folder with no kind.
     *
     * @param list<MediaKind> $kinds
     */
    public static function kind(array $kinds): string
    {
        return $kinds === [] ? MediaKind::UNKNOWN_PATH_LABEL : self::sentence(array_map(static fn(MediaKind $kind): string => $kind->label(), $kinds));
    }

    /**
     * Names joined as a sentence lists them, with a serial comma before the last of three.
     *
     * @param list<string> $words
     */
    public static function sentence(array $words): string
    {
        $count = count($words);

        return match (true) {
            $count <= 1 => implode('', $words),
            $count === 2 => $words[0] . ' and ' . $words[1],
            default => implode(', ', array_slice($words, 0, -1)) . ', and ' . $words[$count - 1],
        };
    }

    /**
     * A configured library's kinds and linked connections, in path order, each once.
     *
     * @return array{kinds: list<MediaKind>, apps: list<string>}
     */
    public static function ofLibrary(Library $library): array
    {
        $kinds = [];
        $apps = [];
        foreach ($library->paths as $path) {
            $kind = MediaKind::fromPathType($path->mediaType);
            if ($kind !== null && !in_array($kind, $kinds, true)) {
                $kinds[] = $kind;
            }
            foreach ([...$path->mediaServers, ...($path->connectionId === null ? [] : [$path->connectionId])] as $id) {
                if (!in_array($id, $apps, true)) {
                    $apps[] = $id;
                }
            }
        }

        return ['kinds' => $kinds, 'apps' => $apps];
    }
}
