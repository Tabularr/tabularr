<?php

declare(strict_types=1);

namespace App\Library\EpisodeGuard;

use App\MetadataProvider\EpisodeMap\EpisodeName;

/**
 * One file's episode as a media server shows it, beside what the episode map is sure the file
 * holds. See docs/METADATA_PROVIDERS.md "The wrong episode guard".
 */
final readonly class ShownEpisode
{
    /** Days a server's date may lie from a known one. */
    private const int NEAR_DAYS = 2;

    /** The least similarity of two names of one episode. */
    private const float ALIKE = 0.6;

    /**
     * @param bool $idContradicts Whether an id the server gives names another episode than a sure match.
     * @param bool $unidentified Whether the server matched the file to no episode.
     * @param list<string> $names The episode's known names, the media manager's first.
     * @param list<string> $dates The episode's known dates.
     * @param int $entryId The episode's media_entries row.
     * @param bool $titleNamed Whether the file's own name names the episode, where Sonarr's names another.
     * @param int $titleId The series.
     * @param int $connectionId The media server's connection.
     * @param string $markedAt When the stored mark was set, '' without one.
     */
    public function __construct(
        public int $rowId,
        public bool $idContradicts,
        public bool $unidentified,
        public string $title,
        public ?string $date,
        public array $names,
        public array $dates,
        public ?ShownEpisodeKind $stored,
        public int $entryId = 0,
        public bool $titleNamed = false,
        public int $titleId = 0,
        public int $connectionId = 0,
        public string $markedAt = '',
    ) {}

    /**
     * The kind of wrong this is, or null where the server may be right. A server that shows another
     * episode is wrong where its ID, its name, and its date all disagree, because a server's ID alone
     * may be the server's mistake. Where the file's own name names the episode, its name is the
     * proof, so the date need not disagree, because two episodes of a double episode night share it.
     */
    public function kind(): ?ShownEpisodeKind
    {
        if ($this->nameAgrees()) {
            return null;
        }
        if ($this->unidentified) {
            // A server that shows "Episode 4" shows no less than is known of an episode with no name.
            return array_any($this->knownNames(), static fn(EpisodeName $name): bool => !$name->generic) ? ShownEpisodeKind::Unmatched : null;
        }

        return $this->idContradicts && $this->nameContradicts() && ($this->titleNamed || $this->dateContradicts()) ? ShownEpisodeKind::Another : null;
    }

    public function nameAgrees(): bool
    {
        $shown = EpisodeName::read($this->title);
        if ($shown->generic) {
            return false;
        }
        foreach ($this->knownNames() as $name) {
            if (!$name->generic && ($name->key === $shown->key || $name->similarity($shown) >= self::ALIKE)) {
                return true;
            }
        }

        return false;
    }

    /** Two names that say nothing contradict nothing. */
    public function nameContradicts(): bool
    {
        $shown = EpisodeName::read($this->title);
        $known = $this->knownNames();

        return trim($this->title) !== '' && $known !== []
            && (!$shown->generic || array_any($known, static fn(EpisodeName $name): bool => !$name->generic));
    }

    public function dateContradicts(): bool
    {
        $shown = self::day($this->date);
        $known = array_filter(array_map(self::day(...), $this->dates), is_int(...));

        return $shown !== null && $known !== [] && array_all($known, static fn(int $day): bool => abs($day - $shown) > self::NEAR_DAYS);
    }

    /** @return list<EpisodeName> */
    private function knownNames(): array
    {
        $names = [];
        foreach ($this->names as $name) {
            if (trim($name) !== '') {
                array_push($names, EpisodeName::read($name), ...EpisodeName::segments($name));
            }
        }

        return $names;
    }

    private static function day(?string $date): ?int
    {
        if ($date === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $date, $found) !== 1) {
            return null;
        }

        return (int) floor(gmmktime(0, 0, 0, (int) $found[2], (int) $found[3], (int) $found[1]) / 86400);
    }
}
