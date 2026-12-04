<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

/**
 * Gathers the tags of one `album` or `artist` root that no other root has. Tools differ in the case
 * of a tag's name, so each is compared in lower case.
 */
final class NfoMusicReader
{
    /** The tags that hold one value each. */
    private const array SINGLE = ['type', 'releasetype', 'born', 'formed', 'died', 'disbanded'];

    /** The tags of a MusicBrainz ID, by what each one names. */
    private const array IDS = [
        'musicbrainzartistid'       => 'artist',
        'musicbrainzalbumartistid'  => 'album_artist',
        'musicbrainzreleasegroupid' => 'release_group',
        'musicbrainzalbumid'        => 'release',
    ];

    /** The tags that name an artist of an album. */
    private const array ARTISTS = ['artist', 'albumartist', 'albumartistcredits'];

    /** The other tags that repeat. */
    private const array LISTS = ['style', 'label'];

    /** The release type Kodi writes where it knows none. */
    private const string UNSAID_RELEASE_TYPE = 'album';

    /** @var array<string, string> tag name => its text */
    private array $values = [];

    /** @var array<string, array<string, string>> tag name => its texts, keyed by their folded form */
    private array $lists = [];

    /** @var array<string, string|null> what an id names => the id, null once two differ */
    private array $ids = [];

    /** Whether the app keeps anything of a tag of this name, in lower case. */
    public static function keeps(string $name): bool
    {
        return isset(self::IDS[$name]) || in_array($name, [...self::SINGLE, ...self::ARTISTS, ...self::LISTS], true);
    }

    /** Takes a tag of a name that is kept, in lower case. The first tag of a name wins. */
    public function add(string $name, NfoElement $element): void
    {
        if (in_array($name, self::SINGLE, true)) {
            if (trim($element->text) !== '') {
                $this->values[$name] ??= $element->text;
            }
        } elseif (isset(self::IDS[$name])) {
            $this->addId(self::IDS[$name], $element->text);
        } elseif ($name === 'albumartistcredits') {
            $this->addCredit($element);
        } elseif ($name === 'artist' || $name === 'albumartist') {
            $this->addToList($name, NfoBlockReader::name($element->text));
        } else {
            foreach (explode(' / ', $element->text, NfoLimits::LIST_ENTRIES + 1) as $part) {
                $value = NfoBlockReader::short($part);
                // Lidarr 3 writes the labels of an album's releases with nothing between them.
                $this->addToList($name, $value === null || $name !== 'label' ? $value : preg_replace('/^(.{4,}?)\1+$/uD', '$1', $value) ?? $value);
            }
        }
    }

    public function music(NfoRoot $root): NfoMusic
    {
        $styles = $this->listOf('style');
        if ($root === NfoRoot::Artist) {
            return new NfoMusic(
                styles: $styles,
                artistId: $this->ids['artist'] ?? null,
                born: $this->text('born'),
                formed: $this->text('formed'),
                died: $this->text('died'),
                disbanded: $this->text('disbanded'),
            );
        }
        $artists = $this->artists();
        $groupId = $this->ids['release_group'] ?? null;

        return new NfoMusic(
            artists: $artists,
            styles: $styles,
            labels: $this->listOf('label'),
            albumType: $this->albumType(),
            artistId: $this->albumArtistId($artists),
            releaseGroupId: $groupId,
            // An old Lidarr wrote the release group's ID in this tag, and no other.
            releaseId: $groupId === null ? null : $this->ids['release'] ?? null,
        );
    }

    /** One artist Kodi credits the album to, with their ID. */
    private function addCredit(NfoElement $credit): void
    {
        $this->addToList('albumartistcredits', NfoBlockReader::name($credit->childText('artist')));
        foreach ($credit->children as $child) {
            if (strtolower($child->name) === 'musicbrainzartistid') {
                $this->addId('album_artist', $child->text);
            }
        }
    }

    private function addToList(string $name, ?string $value): void
    {
        if ($value !== null && count($this->lists[$name] ?? []) < NfoLimits::LIST_ENTRIES) {
            $this->lists[$name][mb_strtolower($value)] ??= $value;
        }
    }

    private function addId(string $of, string $raw): void
    {
        $id = strtolower(trim($raw));
        if (preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $id) === 1) {
            $this->ids[$of] = array_key_exists($of, $this->ids) && $this->ids[$of] !== $id ? null : $id;
        }
    }

    /**
     * The artists of the album. A plain `artist` may be a track's, so it goes last.
     *
     * @return list<string>
     */
    private function artists(): array
    {
        foreach (['albumartistcredits', 'albumartist', 'artist'] as $name) {
            if (isset($this->lists[$name])) {
                return $this->listOf($name);
            }
        }

        return [];
    }

    /**
     * The ID of the album's one artist. Several artists have several, and then none is the album's.
     *
     * @param list<string> $artists
     */
    private function albumArtistId(array $artists): ?string
    {
        if (count($artists) > 1) {
            return null;
        }

        return array_key_exists('album_artist', $this->ids) ? $this->ids['album_artist'] : $this->ids['artist'] ?? null;
    }

    /** The type of the album. The default release type says nothing. */
    private function albumType(): ?string
    {
        $releaseType = $this->text('releasetype');

        return $this->text('type') ?? ($releaseType === null || strcasecmp($releaseType, self::UNSAID_RELEASE_TYPE) === 0 ? null : $releaseType);
    }

    private function text(string $name): ?string
    {
        return NfoBlockReader::short($this->values[$name] ?? '');
    }

    /** @return list<string> */
    private function listOf(string $name): array
    {
        return array_values($this->lists[$name] ?? []);
    }
}
