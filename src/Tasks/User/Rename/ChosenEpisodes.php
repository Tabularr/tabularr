<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * What Choose Episodes and Rename hands Rename Files in Media Manager for the files of a series Sonarr
 * manages: the Sonarr episodes each file moves to before the rename, by the file's library id, and the
 * groups of files a person chose as the parts of one episode, part 1 first. Part 1 of a group moves to
 * the episode, and every later part is named from part 1's new name with its own ending and is left to
 * Sonarr, which manages one file of an episode.
 *
 * It travels as the run's {@see RenameFilesInMediaManager::OPTION_CHOSEN_EPISODES}, as JSON, and an
 * empty text is an ordinary run.
 */
final readonly class ChosenEpisodes
{
    /**
     * @param array<int, list<int>> $moves The Sonarr episode ids by the file's library id.
     * @param list<list<int>> $parts Library ids of each group of parts, part 1 first.
     */
    public function __construct(
        public array $moves = [],
        public array $parts = [],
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

        return new self($moves, $parts);
    }

    public function toText(): string
    {
        return $this->moves === [] && $this->parts === [] ? '' : (Json::encodeValue(['moves' => (object) $this->moves, 'parts' => $this->parts]) ?? '');
    }

    /** Whether the run moves no file and names no parts, as an ordinary run. */
    public function none(): bool
    {
        return $this->moves === [] && $this->parts === [];
    }
}
