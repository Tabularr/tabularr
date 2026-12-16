<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\ListWords;
use App\Library\Scanner\FolderIdParser;
use App\MediaServer\MediaServerFolderIds;

/**
 * Whether a title folder may get a name with a shorter title, which it may only when the name
 * holds an ID tag that every media server showing its library reads.
 *
 * A media server matches a folder with no such tag by its name, and a shorter title can be the
 * title of another work: Plex matched "Garden... (2019)" to Hatton Garden. Shorten the Title Folder
 * of Shorten Long Paths for Windows and Shorten Long Titles of the two tasks that rename title
 * folders all ask here.
 */
readonly class ShorterFolderNameId
{
    public function __construct(private MediaServerFolderIds $folderIds) {}

    /**
     * Why the folder at `$folderPath` may not have a shorter title, worded to follow "because", or
     * null when its name holds an ID tag each media server reads. A library no media server shows
     * needs any ID tag {@see FolderIdParser} reads, because the next media server added, and
     * Tabularr's own scan, would otherwise match the shorter name by its words.
     */
    public function missing(string $folderPath, ?MediaKind $kind): ?string
    {
        $names = array_column($kind === null ? [] : $this->folderIds->serversWithoutAnId($folderPath, $kind), 'name');
        if ($names === []) {
            return FolderIdParser::carriesId($folderPath)
                ? null
                : 'its folder name holds no ID, so a media server could match the shorter folder name to another work';
        }

        return sprintf(
            'its folder name holds no ID that %s %s, so %s could match the shorter folder name to another work',
            ListWords::bounded($names),
            count($names) === 1 ? 'reads' : 'read',
            match (count($names)) {
                1       => $names[0],
                2       => 'either',
                default => 'any of them',
            },
        );
    }

    /**
     * Where a person adds the missing ID through the folder format of the media manager that
     * holds the title, as "Add the ID to the Series Folder Format in Sonarr's Media Management
     * settings, such as {tvdb-{TvdbId}}", or null when its format has no token for any ID the
     * media servers read.
     */
    public function adviceFor(string $folderPath, string $managerType, string $manager): ?string
    {
        $descriptor = ConnectionTypes::find($managerType);
        if ($descriptor?->folderFormatName === null) {
            return null;
        }
        $kind = $descriptor->libraryKind;
        $servers = $kind === null ? [] : $this->folderIds->serversWithoutAnId($folderPath, $kind);
        if ($servers === []) {
            $servers = [['name' => '', 'tags' => ['{tvdb-', '{tmdb-', '{imdb-']]];
        }
        $examples = [];
        foreach ($servers as $server) {
            $example = self::idTagExample($server['tags'], $descriptor->folderIdTokens);
            if ($example !== null) {
                $examples[$example][] = $server['name'];
            }
        }
        if ($examples === []) {
            return null;
        }
        $shown = [];
        foreach ($examples as $example => $names) {
            $shown[] = count($examples) === 1 || $names === [''] ? $example : $example . ' for ' . ListWords::bounded($names);
        }

        return sprintf('Add the ID to the %s in %s\'s Media Management settings, such as %s', $descriptor->folderFormatName, $manager, ListWords::bounded($shown));
    }

    /**
     * The ID tag a media server reads, in the first of its spellings that the media manager has a
     * token for, as the folder format writes it, such as `{tvdb-{TvdbId}}`, or null when the media
     * manager has no token for any ID the server reads. The manager's tokens come in the order a
     * folder's name best carries them.
     *
     * @param list<string> $tags
     * @param array<string, string> $tokens
     */
    private static function idTagExample(array $tags, array $tokens): ?string
    {
        foreach ($tokens as $provider => $token) {
            foreach ($tags as $tag) {
                if (preg_match('/^[\[{]' . preg_quote($provider, '/') . '(id)?[-=]$/', $tag) === 1) {
                    return $tag . $token . ($tag[0] === '{' ? '}' : ']');
                }
            }
        }

        return null;
    }
}
