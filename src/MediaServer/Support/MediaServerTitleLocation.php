<?php

declare(strict_types=1);

namespace App\MediaServer\Support;

use App\Config\Model\PathMapper;
use App\Core\Utils\PathNormalizer;
use App\Library\Scanner\FolderIdParser;
use App\Library\Scanner\TitleMetadataParser;

/** Compares a server's title folders with the canonical local title path. */
final class MediaServerTitleLocation
{
    /**
     * The fewest characters a word of the name needs before it is searched for on its own, so a
     * word such as "1" or "of", which a great many names in a library hold, is never a term.
     */
    private const int MIN_WORD_LENGTH = 3;

    /**
     * How many of the name's longest words are searched for on their own. One word misses when
     * the folder name dropped an apostrophe inside it, as `Angels` in `Angels Egg` misses
     * `Angel's Egg`, and the second word, `Egg`, finds it. On the lab's 1,142 Jellyfin titles the
     * longest word alone left 48 unfound and the two longest left 14, none of which a part of
     * Tabularr's name can find, for 42 more searches in all.
     */
    private const int WORD_TERMS = 2;

    /**
     * Accepts any mapped route whose normalized path equals the title's path.
     * @param list<string> $paths
     */
    public static function matches(PathMapper $mapper, array $paths, string $titlePath): bool
    {
        $target = PathNormalizer::normalize($titlePath);
        if ($target === '') {
            return false;
        }
        foreach ($paths as $path) {
            if (PathNormalizer::normalize($path) === '') {
                continue;
            }
            foreach ($mapper->toLocalCandidates($path) as $candidate) {
                if (PathNormalizer::normalize($candidate) === $target) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The places a server's movie file can stand for a title: the folder the file sits in, which is
     * the title of a film kept in a folder of its own, and the file itself, which is the title of a
     * film kept loose in the path or in a folder that holds several films. A loose film's folder is
     * never a title path, so it matches nothing, and a film in a title folder never has a file path
     * as its title, so neither place claims another title. See docs/MEDIA_SERVERS.md "How the app
     * reads a server", where a movie that a search finds is placed through this method.
     *
     * @return list<string>
     */
    public static function moviePlaces(string $file): array
    {
        $normalized = PathNormalizer::normalize($file);

        return $normalized === '' ? [] : [dirname($normalized), $normalized];
    }

    /**
     * The name a title is searched for under, which is the name Tabularr stores and shows for it.
     * Only a title with no stored name is searched for under its folder's name, read the way a
     * scan reads it, so the folder's year and its `{tmdb-…}` and `[imdbid-…]` tokens are left
     * out. Null means the title has neither a name nor a folder, so it cannot be searched for.
     */
    public static function searchName(?string $title, string $titlePath): ?string
    {
        $name = trim($title ?? '');
        if ($name !== '') {
            return $name;
        }
        $folder = basename(PathNormalizer::normalize($titlePath));
        if ($folder === '' || $folder === '.' || $folder === '/') {
            return null;
        }
        $parsed = trim(TitleMetadataParser::folderTitleAndYear($folder)['title']);

        return $parsed === '' ? null : $parsed;
    }

    /**
     * The terms a title is searched under, the closest first. Every later term is a part of the
     * first, so it finds what the first finds and more. The caller reads the terms in order and
     * stops at the first whose answer holds the title's folder, and the folder, never the name,
     * proves the match, so a looser term costs only a longer list of candidates.
     *
     * The first term is the name without a trailing year and without any `{tmdb-…}` or
     * `[imdbid-…]` token, because no server keeps either in its name. The second is the part of
     * the name before its first colon or spaced dash. The last two are the name's two longest
     * words, where every character that is not a letter or a digit ends a word, each with at
     * least {@see MIN_WORD_LENGTH} characters.
     *
     * The servers search in two ways, measured on the lab's Jellyfin 10.11.11 and Emby 4.9.5 on
     * 2026-11-29 and on its Plex 1.43.3 on 2026-10-16. Jellyfin and Plex match the term as a
     * substring of their own name, punctuation included. A folder name loses the colons, slashes,
     * and ampersands of the name the server holds, so `13 The Musical`, which the folder
     * `13 The Musical (2022)` gives, misses Jellyfin's `13: The Musical`, and `9-1-1 - Lone Star`
     * misses `9-1-1: Lone Star`, while `Musical` and `Lone` find them, because a single word is
     * the part of a folder name that the server's name most often still holds unchanged. Emby matches the
     * start of each word and splits words at punctuation itself, so it finds `13 The Musical`,
     * but it finds nothing for a term that still holds `(2018) {tmdb-413576}`. Neither Jellyfin
     * nor Plex keeps a series year in its name, so `Scrubs (2026)` finds nothing where `Scrubs`
     * finds both series.
     *
     * @return list<string>
     */
    public static function searchTerms(string $title): array
    {
        $title = trim($title);
        $withoutIds = trim(preg_replace('/\s+/u', ' ', FolderIdParser::stripTokens($title)) ?? $title);
        $name = trim(preg_replace('/\s*\((?:19|20)\d{2}\)$/', '', $withoutIds) ?? $withoutIds);
        if ($name === '') {
            $name = $withoutIds !== '' ? $withoutIds : $title;
        }
        $terms = [$name];
        $segment = trim(preg_split('/\s*:\s*|\s+[-–]\s+/u', $name, 2)[0] ?? '');
        if (mb_strlen($segment) >= self::MIN_WORD_LENGTH && $segment !== $name) {
            $terms[] = $segment;
        }
        foreach (self::longestWords($name, self::WORD_TERMS) as $word) {
            if (!in_array($word, $terms, true)) {
                $terms[] = $word;
            }
        }
        return $terms;
    }

    /**
     * The longest words of the name, at most `$count` of them, the longest first and the earlier
     * one first when two are as long. A word is a run of letters and digits, and one shorter than
     * {@see MIN_WORD_LENGTH} or one that repeats is left out.
     *
     * @return list<string>
     */
    private static function longestWords(string $name, int $count): array
    {
        $words = [];
        foreach (preg_split('/[^\p{L}\p{N}\p{M}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (mb_strlen($word) >= self::MIN_WORD_LENGTH && !in_array($word, $words, true)) {
                $words[] = $word;
            }
        }
        // A stable sort, so of two words as long the earlier one stays first.
        usort($words, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return array_slice($words, 0, $count);
    }
}
