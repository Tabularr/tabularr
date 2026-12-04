<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

/**
 * The comment that says which Tabularr installation wrote a file and from which home, with the hash of
 * every other byte of it.
 *
 * It stands after the declaration, where Plex, Kodi, Jellyfin, and Emby pass it over. A file whose hash
 * still fits is the installation's of its home, even when the database that recorded it is lost, so a
 * reinstall on the same server keeps its files. One somebody changed is theirs, and so is one another
 * home wrote. A mark that names no home, as written on 2026-11-26, is the named installation's. One that
 * names no installation, as builds of 2026-11-24 to 26 wrote, is the reader's, which writes it again.
 */
final class NfoMark
{
    private const string START = '<!-- Written by Tabularr installation ';

    private const string MIDDLE = ', which writes it again while nobody changes it. ';

    /** The mark of the builds before installations had names, whose hash covers the declaration and the body. */
    private const string NAMELESS = '<!-- Written by Tabularr, which writes it again while nobody changes it. ';

    /** The bytes of a file the installation writes: the declaration, the comment, and what follows. */
    public static function marked(string $declaration, string $body, string $installation, string $place = ''): string
    {
        $lead = self::START . $installation . ($place === '' ? '' : ' at ' . $place) . self::MIDDLE;

        return $declaration . "\n" . $lead . self::hash($declaration . "\n" . $lead . $body) . " -->\n" . $body;
    }

    /** The installation that wrote the bytes, while nobody changed them since, or null, also for a mark that names none. */
    public static function writer(string $bytes): ?string
    {
        $installation = self::read($bytes)['installation'] ?? '';

        return $installation === '' ? null : $installation;
    }

    /** The home the bytes were written from, '' where the mark names none, or null where none holds. */
    public static function place(string $bytes): ?string
    {
        return self::read($bytes)['place'] ?? null;
    }

    /** Whether the installation of this name and home wrote the bytes, or another of its home, and nobody changed them since. */
    public static function holds(string $bytes, string $installation, string $place = ''): bool
    {
        $mark = self::read($bytes);
        if ($mark === null || $installation === '') {
            return false;
        }

        return match (true) {
            $mark['installation'] === '' => true,
            $mark['place'] === ''        => $mark['installation'] === $installation,
            default                      => $place !== '' && $mark['place'] === $place,
        };
    }

    /** @return array{installation: string, place: string}|null the installation is '' for a mark that names none */
    private static function read(string $bytes): ?array
    {
        if (preg_match('~\A(<\?xml[^\r\n]{0,200}\?>\n)' . preg_quote(self::NAMELESS, '~') . '([0-9a-f]{32}) -->\n~', $bytes, $old) === 1) {
            return hash_equals(self::hash($old[1] . substr($bytes, strlen($old[0]))), $old[2]) ? ['installation' => '', 'place' => ''] : null;
        }
        $pattern = '~\A(<\?xml[^\r\n]{0,200}\?>\n)(' . preg_quote(self::START, '~') . '([0-9a-f]{16})(?: at ([0-9a-f]{16}))?' . preg_quote(self::MIDDLE, '~') . ')([0-9a-f]{32}) -->\n~';
        if (preg_match($pattern, $bytes, $match) !== 1 || !hash_equals(self::hash($match[1] . $match[2] . substr($bytes, strlen($match[0]))), $match[5])) {
            return null;
        }

        return ['installation' => $match[3], 'place' => $match[4]];
    }

    private static function hash(string $bytes): string
    {
        return hash('xxh128', $bytes);
    }
}
