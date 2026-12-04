<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

use App\Library\Merge\PickedRow;
use App\Library\Merge\PickedTitle;

/** Everything a title's NFO files are written from, each value with its source. */
final readonly class NfoSheet
{
    /**
     * @param array<int, string> $summaries The plots, by the id the merge picks.
     * @param list<array{role: string, name: string, character: string, source: string}> $credits In billing order.
     * @param array<int, array{directors: list<string>, writers: list<string>, source: string}> $crews By media entry id.
     * @param array<int, array<string, array{id: string, source: string}>> $entryIds By media entry id and kind, such as `tvdb`. An id two episodes hold is none's.
     * @param NfoPosters $posters The public poster addresses, where a run writes them.
     */
    public function __construct(
        public PickedTitle $picked,
        public array $summaries,
        public array $credits,
        public array $crews,
        public array $entryIds,
        public NfoPosters $posters = new NfoPosters(),
    ) {}

    /** The plot the merge picked for the row, or ''. */
    public function plot(PickedRow $row): string
    {
        return trim($this->summaries[$row->integer('summary_id') ?? 0] ?? '');
    }

    /**
     * The sources that name people of an episode, or of the title for 0.
     *
     * @return list<string>
     */
    public function peopleSources(int $entryId): array
    {
        $sources = $entryId === 0 ? array_column($this->credits, 'source') : [$this->crews[$entryId]['source'] ?? ''];

        return array_values(array_unique(array_filter($sources, static fn(string $source): bool => $source !== '')));
    }

    /** The names of a source, as a person reads them. The media managers are told apart. */
    public function sourceName(string $source): string
    {
        return $source === \App\Config\Model\MetadataSource::SERVARR && $this->picked->mediaManager !== '' ? $this->picked->mediaManager : $source;
    }
}
