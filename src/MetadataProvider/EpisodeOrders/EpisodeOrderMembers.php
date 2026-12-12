<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeOrders;

use App\Core\Utils\Json;
use App\MetadataProvider\EpisodeMap\FileEpisode;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderEpisode;

/**
 * The episodes of one order by their places in it, as `metadataprovider_episode_orders` stores
 * them: `[season, number, absolute, id]`, with the name and the date after the id where the row
 * keeps them, which an Aired row does for each episode and any other row for an episode whose title
 * Tabularr holds nowhere else.
 */
final readonly class EpisodeOrderMembers
{
    /** @param list<array{season: int, number: int, absolute: int|null, id: string, name: string, date: string|null}> $members By season and number. */
    public function __construct(public bool $absolute, public array $members) {}

    /** @param list<MetadataProviderEpisode> $episodes */
    public static function of(EpisodeOrder $order, array $episodes): self
    {
        return new self($order === EpisodeOrder::Absolute, array_map(static fn(MetadataProviderEpisode $episode): array => [
            'season'   => $episode->seasonNumber,
            'number'   => $episode->episodeNumber,
            'absolute' => $episode->absoluteNumber,
            'id'       => $episode->providerId,
            'name'     => $episode->name,
            'date'     => $episode->airDate,
        ], $episodes));
    }

    public static function fromJson(EpisodeOrder $order, string $json): self
    {
        $members = [];
        foreach (Json::decodeArrayOrEmpty($json) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $absolute = $row[2] ?? null;
            $date = $row[5] ?? null;
            $members[] = [
                'season'   => is_int($row[0] ?? null) ? $row[0] : 0,
                'number'   => is_int($row[1] ?? null) ? $row[1] : 0,
                'absolute' => is_int($absolute) ? $absolute : null,
                'id'       => is_string($row[3] ?? null) ? $row[3] : '',
                'name'     => is_string($row[4] ?? null) ? $row[4] : '',
                'date'     => is_string($date) ? $date : null,
            ];
        }

        return new self($order === EpisodeOrder::Absolute, $members);
    }

    /**
     * The members as stored, with the names and the dates where `$named`, and else with those of a
     * member whose id is not among `$titled`, the episodes Tabularr holds a title of elsewhere.
     *
     * @param array<array-key, true>|null $titled By episode id, which PHP keys as an int where it is numeric. Null to keep no name.
     */
    public function toJson(bool $named, ?array $titled = null): string
    {
        return Json::encodeValue(array_map(static fn(array $member): array => $named || ($titled !== null && $member['name'] !== '' && !isset($titled[$member['id']]))
            ? [$member['season'], $member['number'], $member['absolute'], $member['id'], $member['name'], $member['date']]
            : [$member['season'], $member['number'], $member['absolute'], $member['id']], $this->members)) ?? '[]';
    }

    /**
     * How many episodes each season lists, keyed by season number.
     *
     * @return array<int, int>
     */
    public function seasons(): array
    {
        $seasons = [];
        foreach ($this->members as $member) {
            $seasons[$member['season']] = ($seasons[$member['season']] ?? 0) + 1;
        }
        ksort($seasons);

        return $seasons;
    }

    /**
     * Every place of each episode id. An order may list one episode twice.
     *
     * @return array<string, list<string>>
     */
    public function places(): array
    {
        $places = [];
        foreach ($this->members as $member) {
            if ($member['id'] !== '') {
                $places[$member['id']][] = $this->absolute && $member['absolute'] !== null
                    ? 'a' . $member['absolute']
                    : $member['season'] . ':' . $member['number'];
            }
        }

        return $places;
    }

    /** The place a file's own number names in this order, or null when the file has none. */
    public function placeOf(FileEpisode $file): ?string
    {
        if ($this->absolute) {
            return $file->absoluteNumber === null ? null : 'a' . $file->absoluteNumber;
        }

        return $file->seasonNumber === null ? null : $file->seasonNumber . ':' . $file->number;
    }
}
