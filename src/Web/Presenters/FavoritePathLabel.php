<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\PathNormalizer;
use App\Library\Paths\TitlePathResolver;

/** Names favorite folders with their show's name when the folder represents a season. */
final class FavoritePathLabel
{
    /** Suggests a folder label without changing the saved path. */
    public static function suggest(string $path): string
    {
        $segments = explode('/', PathNormalizer::normalize($path));
        $name = array_pop($segments);
        if (!TitlePathResolver::isSeasonFolder($name)) {
            return $name;
        }

        $parent = array_pop($segments) ?? '';
        if ($parent === '' || $parent === '.' || preg_match('/^[A-Za-z]:$/D', $parent) === 1) {
            return $name;
        }

        return $parent . ' / ' . $name;
    }
}
