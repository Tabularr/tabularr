<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Core\Utils\CountFormatter;
use App\MetadataProvider\Matching\MatchCandidate;
use App\MetadataProvider\Matching\MatchEvidence;
use App\MetadataProvider\MetadataProviderGoneMatches;
use App\MetadataProvider\Models\ProviderRecordFacts;
use App\Web\Config\DetailPanelLink;

/**
 * One title on Metadata Matches for one provider: what the files say of it, the ids it holds,
 * what keeps it unmatched, and its candidates.
 *
 * `state` is a key of {@see self::STATES}. No Match lists `review` under With Candidates and
 * `not_found` under No Candidates.
 */
final readonly class ReviewMatchRow
{
    /**
     * The states a row can be in, with the badge each shows on a Missing view. A title that waits
     * on No Match is marked with the half of it that lists the title.
     */
    public const array STATES = [
        'review'          => 'With Candidates',
        'not_found'       => 'No Candidates',
        'not_on_provider' => 'Not on Provider',
        'confirmed'       => 'Confirmed',
        'matched'         => 'Matched',
        'record_gone'     => 'Record Gone',
        'fetch_failed'    => 'Fetch Failed',
        'pending'         => 'Fetch Pending',
        'none'            => 'Not Searched',
    ];

    /**
     * @param array<string, string> $ids The ids the title holds, keyed by column, such as `tvdb_id`.
     * @param list<string> $otherNames Original and alternate names the sources give the title.
     * @param list<MatchCandidate> $candidates
     * @param array<string, string> $idLabels The name of the provider whose id each column holds, such as `tvdb_id` => TheTVDB.
     * @param string $idColumn The column of this provider's own id, such as `tmdb_id`.
     * @param string $titlePath The title's folder in the server's spelling, which the row menu's Copy copies.
     * @param array<string, ?ProviderRecordFacts> $records What each provider's record says of the title, or null where it has not matched it, keyed by service in the order a Matched view's comparison shows them.
     * @param array<string, string> $goneIds The title's IDs whose own provider answered it no longer holds them, keyed by column, which the card and the Details mark.
     * @param array<string, int> $sources How many of the title's details each source gave in its last merge, the most first.
     * @param array{label: string, type: string, url: string}|null $managerLink The title's page in the media manager in use that holds it, or null where none holds it.
     */
    public function __construct(
        public int $titleId,
        public string $service,
        public string $label,
        public string $title,
        public string $folder,
        public MediaKind $kind,
        public ?int $year,
        public string $poster,
        public MatchEvidence $evidence,
        public array $ids,
        public array $otherNames,
        public string $state,
        public bool $posters,
        public array $candidates,
        public array $idLabels = [],
        public string $idColumn = '',
        public string $titlePath = '',
        public array $records = [],
        public array $goneIds = [],
        public array $sources = [],
        public ?array $managerLink = null,
    ) {}


    /**
     * The comparison of what Tabularr knows of the title with TheTVDB's and TMDB's records, which a
     * Matched view opens with Details, with a column only for each record Tabularr holds.
     *
     * @return list<array{what: string, cells: list<array{text: string, links: list<array{label: string, id: string, url: string, gone: bool}>, state: string}>}>
     */
    public function comparison(): array
    {
        return $this->details()->comparison(array_filter($this->records, static fn(?ProviderRecordFacts $record): bool => $record !== null), $this->title, $this->year);
    }

    /**
     * The providers whose record of the title Tabularr holds, which the comparison draws a column
     * for each, in the order of its columns.
     *
     * @return list<string>
     */
    public function recordedServices(): array
    {
        return array_keys(array_filter($this->records, static fn(?ProviderRecordFacts $record): bool => $record !== null));
    }

    /**
     * The providers whose record of the title Tabularr does not hold, which the comparison names in
     * a line under its table instead of drawing a column that says Not matched in every cell.
     *
     * @return list<string>
     */
    public function unrecordedServices(): array
    {
        return array_keys(array_filter($this->records, static fn(?ProviderRecordFacts $record): bool => $record === null));
    }

    /** The row's Details: each candidate's signals with both sides, and the provider's edit page. */
    public function details(): ReviewMatchDetails
    {
        return new ReviewMatchDetails($this->service, $this->label, $this->kind, $this->evidence, $this->ids, $this->idLabels, $this->idColumn, $this->goneIds, $this->sources);
    }

    /** `Movie` or `Series`. */
    public function kindLabel(): string
    {
        return $this->kind === MediaKind::Series ? 'Series' : 'Movie';
    }

    /** Whether a person's decision stands for this provider, so Clear Decision replaces Not on Provider. */
    public function decided(): bool
    {
        return in_array($this->state, ['not_on_provider', 'confirmed', 'record_gone'], true);
    }

    /** Whether the row says Needs a match: a title with no decision that the provider does not hold yet. */
    public function needsMatch(): bool
    {
        return !$this->decided() && $this->state !== 'matched';
    }

    /**
     * The sentence a row shows in the warning color when the provider no longer holds the record a
     * person confirmed, else ''. {@see self::goneAdvice()} follows it in the text color.
     */
    public function goneText(): string
    {
        return $this->state === 'record_gone' ? MetadataProviderGoneMatches::gist($this->label) : '';
    }

    /** What to do when the provider no longer holds the record a person confirmed, else ''. */
    public function goneAdvice(): string
    {
        return $this->state === 'record_gone' ? MetadataProviderGoneMatches::ADVICE : '';
    }

    /** The badge a Missing view shows, with the provider named where the state is about it. */
    public function stateLabel(): string
    {
        return $this->state === 'not_on_provider' ? 'Not on ' . $this->label : (self::STATES[$this->state] ?? self::STATES['none']);
    }

    /**
     * What the files on disk say of the title, as short facts: runtime, audio languages, and a
     * series' seasons and episodes.
     *
     * @return list<string>
     */
    public function facts(): array
    {
        $facts = [];
        $runtime = MediaComparisonTable::runtime($this->evidence->runtimeSeconds);
        if ($runtime !== '') {
            $facts[] = $runtime;
        }
        if ($this->evidence->audioLanguages !== []) {
            $facts[] = implode(', ', array_map(strtoupper(...), array_slice($this->evidence->audioLanguages, 0, 3)));
        }
        if ($this->kind === MediaKind::Series && $this->evidence->seasonEpisodes !== []) {
            $facts[] = CountFormatter::withNoun(count($this->evidence->seasonEpisodes), 'season', 'seasons')
                . ', ' . CountFormatter::withNoun(array_sum($this->evidence->seasonEpisodes), 'episode', 'episodes');
        }

        return $facts;
    }

    /**
     * The title's ids as links to each site, TMDB, TheTVDB and IMDb, for the ids it holds. A
     * provider's id carries the provider's own name, as its candidates and views do, and `gone`
     * says whether that provider answered it no longer holds the id.
     *
     * @return list<array{label: string, id: string, url: string, gone: bool}>
     */
    public function idLinks(): array
    {
        $links = [];
        foreach ([DetailPanelLink::Tmdb, DetailPanelLink::Tvdb, DetailPanelLink::Imdb] as $site) {
            $id = $site->shownId($this->ids);
            if ($id !== '') {
                $column = $site->value . '_id';
                $label = $this->idLabels[$column] ?? $site->label();
                $links[] = ['label' => $label, 'id' => $id, 'url' => $site->url($this->ids, $this->kind === MediaKind::Movie), 'gone' => isset($this->goneIds[$column])];
            }
        }

        return $links;
    }
}
