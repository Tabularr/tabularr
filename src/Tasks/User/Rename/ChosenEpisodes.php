<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * What Reorder Files hands Rename Files in Media Manager for the files of a series Sonarr
 * manages: the Sonarr episodes each file moves to before the rename, by the file's library id, and the
 * groups of files a person chose as the parts of one episode, part 1 first. Part 1 of a group moves to
 * the episode, and every later part is named from part 1's new name with its own ending and is left to
 * Sonarr, which manages one file of an episode.
 *
 * It travels as the run's {@see RenameFilesInMediaManager::OPTION_CHOSEN_EPISODES}, as JSON, and an
 * empty text is an ordinary run. For a series no media manager manages it holds the groups of parts
 * alone and travels as {@see RenameToEpisodeOrder::CHOSEN_PARTS}, because the choices of episodes are
 * kept where Choose Episodes keeps them.
 */
final readonly class ChosenEpisodes
{
    /**
     * @param array<int, list<int>> $moves The Sonarr episode ids by the file's library id.
     * @param list<list<int>> $parts Library ids of each group of parts, part 1 first.
     * @param array<int, array{0: int, 1: int}> $numbers The season and episode number of the episode each moved file goes to, by its library id, which Tabularr gives the file once Sonarr moved it.
     * @param bool $join Whether the rename queues Join Video Parts on part 1 of each group once it has named the parts, which Join into One File asks for.
     */
    public function __construct(
        public array $moves = [],
        public array $parts = [],
        public array $numbers = [],
        public bool $join = false,
    ) {}

    public static function fromText(string $text): self
    {
        $decoded = trim($text) === '' ? [] : Json::decodeObjectOrEmpty($text);
        $moves = [];
        foreach (is_array($decoded['moves'] ?? null) ? $decoded['moves'] : [] as $fileId => $episodes) {
            $ids = is_array($episodes) ? array_values(array_filter(array_map(Cast::toInt(...), $episodes), static fn(int $id): bool => $id > 0)) : [];
            if ((int) $fileId > 0 && $ids !== []) {
                $moves[(int) $fileId] = $ids;
            }
        }
        $parts = [];
        foreach (is_array($decoded['parts'] ?? null) ? $decoded['parts'] : [] as $group) {
            $ids = is_array($group) ? array_values(array_filter(array_map(Cast::toInt(...), $group), static fn(int $id): bool => $id > 0)) : [];
            if (count($ids) > 1) {
                $parts[] = $ids;
            }
        }

        $numbers = [];
        foreach (is_array($decoded['numbers'] ?? null) ? $decoded['numbers'] : [] as $fileId => $number) {
            if ((int) $fileId > 0 && is_array($number) && count($number) === 2) {
                $numbers[(int) $fileId] = [Cast::toInt($number[0] ?? 0), Cast::toInt($number[1] ?? 0)];
            }
        }

        return new self($moves, $parts, $numbers, ($decoded['join'] ?? false) === true);
    }

    public function toText(): string
    {
        return $this->moves === [] && $this->parts === [] ? '' : (Json::encodeValue(['moves' => (object) $this->moves, 'parts' => $this->parts, 'numbers' => (object) $this->numbers, 'join' => $this->join]) ?? '');
    }

    /** Whether the run moves no file and names no parts, as an ordinary run. */
    public function none(): bool
    {
        return $this->moves === [] && $this->parts === [];
    }
}
