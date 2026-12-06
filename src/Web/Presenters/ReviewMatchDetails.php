<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\MetadataProvider\Matching\MatchCandidate;
use App\MetadataProvider\Matching\MatchEvidence;
use App\MetadataProvider\Matching\MatchScorer;
use App\MetadataProvider\Matching\MatchSignal;
use App\MetadataProvider\Matching\TitleSimilarity;
use App\MetadataProvider\Models\ProviderRecordFacts;
use App\MetadataProvider\Support\MetadataProviderTitlePage;
use App\MetadataProvider\Support\ProviderEditPage;
use App\Web\Config\DetailPanelLink;

/**
 * Metadata Matches' Details for one title on one provider: each signal of a candidate with this
 * title's side, the candidate's side and the value it scored, and after a person confirms a
 * candidate, where its record and what Tabularr knows of the title disagree.
 *
 * This title's side comes from its files. The candidate's side is what the matcher kept with the
 * candidate, so a candidate stored without it shows none until it is searched again.
 */
final readonly class ReviewMatchDetails
{
    /** The name of the row that lists the IDs each side holds on TMDB, TheTVDB, and IMDb. */
    public const string IDS = 'IDs on Other Sites';

    /**
     * Whether the values of a row wrap in their column rather than end in an ellipsis: a title, an
     * other name, or an ID, which a person needs whole. Every other value is short, so the rare one
     * longer than its column is cut, with its whole text in the tooltip, and the columns of every
     * Details table stay where they are.
     */
    public static function wraps(string $row): bool
    {
        return in_array($row, ['Title', 'Other Name', self::IDS], true) || str_ends_with($row, ' ID');
    }

    /**
     * @param array<string, string> $ids The ids the title holds, keyed by column, such as `tvdb_id`.
     * @param array<string, string> $idLabels The provider whose id each column holds, such as `tvdb_id` => TheTVDB.
     * @param string $idColumn The column of this provider's own id, such as `tmdb_id`.
     * @param array<string, string> $goneIds The title's IDs whose own provider answered it no longer holds them, keyed by column, which each link of such an ID marks.
     * @param array<string, int> $sources How many of the title's details each source gave in its last merge, the most first, which the heading of Tabularr's column names.
     */
    public function __construct(
        public string $service,
        public string $label,
        public MediaKind $kind,
        public MatchEvidence $evidence,
        public array $ids,
        public array $idLabels,
        public string $idColumn,
        public array $goneIds = [],
        public array $sources = [],
    ) {}

    /** The heading of the column of what Tabularr knows of the title, which names where it came from. */
    public function inTabularr(): InTabularrHeading
    {
        return InTabularrHeading::of($this->sources);
    }

    /**
     * Each signal's row, null when the candidate was stored without what it was scored on.
     * `match` is '' for a row that is no signal. `state` is `same` when both sides agree,
     * `differs` when they do not, and '' when a side is missing or was not read.
     *
     * The last row, {@see self::IDS}, also lists each side's IDs as links to their sites, one ID on
     * each line, in `titleLinks` and `candidateLinks`, which every other row leaves empty. The
     * Seasons row of a series says in `candidateNote` how many of the episodes on disk the record
     * holds, which is what its score measures, and every other row leaves it empty.
     *
     * @return list<array{signal: string, title: string, candidate: string, match: string, state: string, candidateNote?: string, titleLinks?: list<array{label: string, id: string, url: string, gone: bool}>, candidateLinks?: list<array{label: string, id: string, url: string, gone: bool}>}>|null
     */
    public function rows(MatchCandidate $candidate): ?array
    {
        $facts = $candidate->facts;
        if ($facts === null) {
            return null;
        }
        $notRead = 'Not read';
        $ourSeasons = self::seasons($this->evidence->seasonEpisodes);
        $theirSeasons = $facts->detailsRead ? self::seasons($facts->seasonEpisodes) : null;
        $ourRuntime = self::runtime($this->evidence->runtimeSeconds);
        $theirRuntime = $facts->detailsRead ? self::runtime($facts->runtimeSeconds) : null;
        $closest = self::closestName($facts->searchedName, $facts->names);
        $rows = [
            self::row(MatchSignal::Title, $candidate, $facts->searchedName, $closest ?? 'None', trim($facts->searchedName) !== '' && $closest !== null),
            self::row(MatchSignal::Year, $candidate, self::orNone($facts->searchedYear), self::orNone($candidate->year), $facts->searchedYear !== null && $candidate->year !== null),
        ];
        if ($this->kind === MediaKind::Series) {
            $rows[] = self::row(
                MatchSignal::Seasons,
                $candidate,
                $ourSeasons ?? 'None',
                $facts->detailsRead ? $theirSeasons ?? 'None' : $notRead,
                $ourSeasons !== null && $theirSeasons !== null,
            ) + ['candidateNote' => $ourSeasons !== null && $theirSeasons !== null ? self::heldLine($this->evidence->seasonEpisodes, $facts->seasonEpisodes) : ''];
        }
        $rows[] = self::row(
            MatchSignal::Runtime,
            $candidate,
            $ourRuntime ?? 'Unknown',
            $facts->detailsRead ? $theirRuntime ?? 'Unknown' : $notRead,
            $ourRuntime !== null && $theirRuntime !== null,
        );
        $rows[] = self::row(
            MatchSignal::Language,
            $candidate,
            $this->evidence->audioLanguages === [] ? 'None' : implode(', ', array_map(strtoupper(...), array_slice($this->evidence->audioLanguages, 0, 3))),
            $candidate->originalLanguageCode === '' ? 'None' : strtoupper($candidate->originalLanguageCode),
            $this->evidence->audioLanguages !== [] && $candidate->originalLanguageCode !== '',
        );
        $rows[] = self::row(MatchSignal::Rank, $candidate, '', 'Place ' . ($candidate->rank + 1), false);
        $theirIds = self::columns($candidate->externalIds);
        $rows[] = [
            'signal'    => self::IDS,
            'title'     => $this->links($this->ids),
            'candidate' => $facts->detailsRead ? $this->links($theirIds) : $notRead,
            'match'     => '',
            'state'     => $facts->detailsRead ? $this->linksAgree($theirIds, $this->service) : '',
            'titleLinks'     => $this->idLinks($this->ids),
            'candidateLinks' => $facts->detailsRead ? $this->idLinks($theirIds) : [],
        ];

        return $rows;
    }

    /**
     * The comparison a title of a Matched view opens with its Details: what Tabularr knows of the
     * title, from its name, its year, and its files, beside what TheTVDB's and TMDB's records say,
     * one row for each kind of data. A provider cell is `differs` where both sides hold a value and
     * it is not Tabularr's, `same` where it is, and '' where a side holds none, so a person sees at
     * once where a record is wrong. A provider that has not matched the title says so in each of its
     * cells. The last row lists each side's IDs on other sites as links, one on each line.
     *
     * @param array<string, ?ProviderRecordFacts> $records Each provider's record, or null when it has not matched the title, keyed by service in the order of the columns.
     * @return list<array{what: string, cells: list<array{text: string, links: list<array{label: string, id: string, url: string, gone: bool}>, state: string}>}>
     */
    public function comparison(array $records, string $title, ?int $year): array
    {
        $none = 'Not matched';
        $ours = [
            'Title'   => trim($title),
            'Year'    => $year === null ? '' : (string) $year,
            'Seasons' => self::seasons($this->evidence->seasonEpisodes) ?? '',
            'Runtime' => self::runtime($this->evidence->runtimeSeconds) ?? '',
            'Language' => implode(', ', array_map(strtoupper(...), array_slice($this->evidence->audioLanguages, 0, 3))),
        ];
        if ($this->kind !== MediaKind::Series) {
            unset($ours['Seasons']);
        }
        $out = [];
        foreach ($ours as $what => $text) {
            $cells = [['text' => $text === '' ? 'Unknown' : $text, 'links' => [], 'state' => '']];
            foreach ($records as $record) {
                $theirs = $record === null ? null : match ($what) {
                    'Title'   => trim($record->title),
                    'Year'    => $record->year === null ? '' : (string) $record->year,
                    'Seasons' => self::seasons($record->seasonEpisodes) ?? '',
                    'Runtime' => self::runtime($record->runtimeSeconds) ?? '',
                    default   => self::languageCode($record->languageCode),
                };
                // A runtime the record takes from its episodes says so, after the value it is compared by.
                $shown = $what === 'Runtime' && $theirs !== null && $theirs !== '' && $record?->runtimeOfEpisodes === true ? $theirs . ', the median of its episodes' : $theirs;
                $cells[] = [
                    'text'  => $shown === null ? $none : ($shown === '' ? 'Unknown' : $shown),
                    'links' => [],
                    'state' => match (true) {
                        $theirs === null || $theirs === '' || $text === '' => '',
                        $what === 'Title' => self::nameKey($text) === self::nameKey($theirs) ? 'same' : 'differs',
                        $what === 'Language' => match (MatchScorer::language($this->evidence->audioLanguages, $record->languageCode)) {
                            1.0 => 'same',
                            0.0 => 'differs',
                            default => '',
                        },
                        default => $text === $theirs ? 'same' : 'differs',
                    },
                ];
            }
            $out[] = ['what' => $what, 'cells' => $cells];
        }
        $cells = [['text' => $this->links($this->ids), 'links' => $this->idLinks($this->ids), 'state' => '']];
        foreach ($records as $service => $record) {
            $cells[] = $record === null
                ? ['text' => $none, 'links' => [], 'state' => '']
                : ['text' => $this->links($record->ids), 'links' => $this->idLinks($record->ids), 'state' => $this->linksAgree($record->ids, $service)];
        }
        $out[] = ['what' => self::IDS, 'cells' => $cells];

        return $out;
    }

    /**
     * Where the candidate's record and what Tabularr knows of the title disagree, which the row
     * shows after a person confirms the candidate, or null when the candidate was stored without
     * what it was scored on. Each row holds what the title says, what the record says, the score
     * of its signal or '', and the part of the provider's edit page that holds that kind of data.
     *
     * A row is listed for the title's name and each other name the record does not hold, each
     * signal whose sides both hold a value and differ, the episodes and the seasons of a series,
     * and each id of another site that the title holds and the record does not hold or holds
     * another of, each on a row of its own. A record whose details were not read holds no other
     * names, seasons, or ids, so none of those is compared. An id of a site that a record of the
     * title's kind can never hold, which the provider's descriptor says in `takesIds`, is not
     * compared either, because None is no disagreement there, as a TMDB movie has no TheTVDB ID.
     *
     * An id row lists each side's id as a link to its site in `titleLinks` and `candidateLinks`,
     * and the Seasons row says in `note` how many of the episodes on disk the record holds. Every
     * other row leaves them empty.
     *
     * @param list<string> $otherNames The other names Tabularr has for the title.
     * @return list<array{what: string, title: string, candidate: string, match: string, fix: string, note: string, titleLinks: list<array{label: string, id: string, url: string, gone: bool}>, candidateLinks: list<array{label: string, id: string, url: string, gone: bool}>}>|null
     */
    public function differences(MatchCandidate $candidate, string $title, ?int $year, array $otherNames): ?array
    {
        $facts = $candidate->facts;
        $signals = $this->rows($candidate);
        if ($facts === null || $signals === null) {
            return null;
        }
        $signals = array_column($signals, null, 'signal');
        $fix = fn(ProviderEditPage $page): string => MetadataProviderTitlePage::editUrl($this->service, $this->kind->value, $candidate->providerId, $facts->slug, $page);
        $theirNames = array_map(self::nameKey(...), [...$facts->names, $candidate->title, $candidate->originalTitle]);
        $out = [];
        if (trim($title) !== '' && !in_array(self::nameKey($title), $theirNames, true)) {
            $out[] = ['what' => 'Title', 'title' => $title, 'candidate' => $candidate->title, 'match' => $signals['Title']['match'] ?? '', 'fix' => $fix(ProviderEditPage::Names)];
        }
        if ($facts->detailsRead) {
            $seen = [self::nameKey($title)];
            foreach ($otherNames as $name) {
                $key = self::nameKey($name);
                if ($key === '' || in_array($key, $seen, true) || in_array($key, $theirNames, true)) {
                    continue;
                }
                $seen[] = $key;
                $out[] = ['what' => 'Other Name', 'title' => $name, 'candidate' => 'Not listed', 'match' => '', 'fix' => $fix(ProviderEditPage::Names)];
            }
        }
        if ($year !== null && $candidate->year !== null && $year !== $candidate->year) {
            $out[] = ['what' => 'Year', 'title' => (string) $year, 'candidate' => (string) $candidate->year, 'match' => $signals['Year']['match'] ?? '', 'fix' => $fix(ProviderEditPage::Facts)];
        }
        if ($this->kind === MediaKind::Series && $facts->detailsRead) {
            array_push($out, ...$this->seasonDifferences($facts->seasonEpisodes, $signals['Seasons']['match'] ?? '', $fix));
        }
        foreach (['Runtime', 'Language'] as $signal) {
            $row = $signals[$signal] ?? null;
            if ($row !== null && $row['state'] === 'differs') {
                $out[] = ['what' => $signal, 'title' => $row['title'], 'candidate' => $row['candidate'], 'match' => $row['match'], 'fix' => $fix(ProviderEditPage::Facts)];
            }
        }
        $out = array_map(static fn(array $row): array => $row + ['note' => '', 'titleLinks' => [], 'candidateLinks' => []], $out);
        if ($facts->detailsRead) {
            foreach ([DetailPanelLink::Tmdb, DetailPanelLink::Tvdb, DetailPanelLink::Imdb] as $site) {
                $column = $site->value . '_id';
                $ours = trim($this->ids[$column] ?? '');
                $theirs = trim($candidate->externalIds[$site->value] ?? '');
                if ($column === $this->idColumn || $ours === '' || $ours === '0' || $ours === $theirs || !$this->recordTakes($this->service, $site)) {
                    continue;
                }
                $out[] = [
                    'what' => $site->label() . ' ID', 'title' => $ours, 'candidate' => $theirs === '' ? 'None' : $theirs, 'match' => '', 'fix' => $fix(ProviderEditPage::Ids), 'note' => '',
                    'titleLinks' => $this->idLinks([$column => $ours], [$site]),
                    'candidateLinks' => $theirs === '' ? [] : $this->idLinks([$column => $theirs], [$site]),
                ];
            }
        }

        return $out;
    }

    /**
     * Whether a record of the provider holds an ID of the site for a title of this kind, as its
     * descriptor's `takesIds` says. A provider whose descriptor names none is taken to hold every
     * site's ID, so nothing is left out where nothing is known.
     */
    private function recordTakes(string $service, DetailPanelLink $site): bool
    {
        $takes = ConnectionTypes::find($service)->takesIds ?? [];
        if ($takes === []) {
            return true;
        }

        return in_array($site->value, $takes[$this->kind->value] ?? [], true);
    }

    /**
     * The line under the record's side of the Seasons row, which says how many of the episodes on
     * disk the record holds, counted season by season as {@see MatchScorer::seasons()} scores them,
     * because two totals beside a full score do not say what was compared.
     *
     * @param array<int, int> $onDisk Episodes on disk per season.
     * @param array<int, int> $record Episodes per season in the record.
     */
    public static function heldLine(array $onDisk, array $record): string
    {
        $total = 0;
        $held = 0;
        foreach ($onDisk as $season => $episodes) {
            if ($season <= 0 || $episodes <= 0) {
                continue;
            }
            $total += $episodes;
            $held += min($episodes, max(0, $record[$season] ?? 0));
        }
        if ($total === 0) {
            return '';
        }
        $onDiskWords = CountFormatter::withNoun($total, 'episode', 'episodes') . ' on disk';

        return match (true) {
            $total === 1 => $held === 1 ? 'Holds the 1 episode on disk' : 'Does not hold the 1 episode on disk',
            $held === $total => 'Holds all ' . $onDiskWords,
            $held === 0 => 'Holds none of the ' . $onDiskWords,
            default => 'Holds ' . CountFormatter::format($held) . ' of the ' . $onDiskWords,
        };
    }

    /**
     * The Episodes row when the files and the record count other numbers of episodes, which the
     * record's seasons hold, and the Seasons row when they split them in other numbers of
     * seasons, which an episode group can give the series in the split of the files.
     *
     * @param array<int, int> $theirs Episodes per season in the record.
     * @param callable(ProviderEditPage): string $fix
     * @return list<array{what: string, title: string, candidate: string, match: string, fix: string, note?: string}>
     */
    private function seasonDifferences(array $theirs, string $match, callable $fix): array
    {
        [$ourSeasons, $ourEpisodes] = self::seasonCount($this->evidence->seasonEpisodes);
        [$theirSeasons, $theirEpisodes] = self::seasonCount($theirs);
        if ($ourSeasons === 0 || $theirSeasons === 0) {
            return [];
        }
        $out = [];
        if ($ourEpisodes !== $theirEpisodes) {
            $out[] = ['what' => 'Episodes', 'title' => CountFormatter::withNoun($ourEpisodes, 'episode', 'episodes'), 'candidate' => CountFormatter::withNoun($theirEpisodes, 'episode', 'episodes'), 'match' => '', 'fix' => $fix(ProviderEditPage::Seasons)];
        }
        if ($ourSeasons !== $theirSeasons) {
            $out[] = ['what' => 'Seasons', 'title' => CountFormatter::withNoun($ourSeasons, 'season', 'seasons'), 'candidate' => CountFormatter::withNoun($theirSeasons, 'season', 'seasons'), 'match' => $match, 'fix' => $fix(ProviderEditPage::EpisodeGroups), 'note' => self::heldLine($this->evidence->seasonEpisodes, $theirs)];
        }

        return $out;
    }

    /**
     * How many seasons hold an episode, and how many episodes they hold, specials left out.
     *
     * @param array<int, int> $seasonEpisodes
     * @return array{0: int, 1: int}
     */
    private static function seasonCount(array $seasonEpisodes): array
    {
        $seasons = array_filter($seasonEpisodes, static fn(int $episodes, int $season): bool => $season > 0 && $episodes > 0, ARRAY_FILTER_USE_BOTH);

        return [count($seasons), array_sum($seasons)];
    }

    /** A name as two names are compared: its letters in lowercase, with the spaces around it trimmed. */
    /**
     * A name as the differences compare it: in lower case, and without a year in parentheses or
     * square brackets at its end, because the scanner keeps the year of a folder named "Mommy
     * Dearest (2025)" in the title's name while the record names the title without it.
     */
    private static function nameKey(string $name): string
    {
        $bare = preg_replace('/\s*(?:\(\d{4}\)|\[\d{4}\])$/u', '', trim($name));

        return mb_strtolower(trim($bare ?? $name));
    }

    /**
     * One signal's row. Its sides agree when the signal scored in full, and differ when it scored
     * less while both sides hold a value. `$bothKnown` says from the data whether both sides hold
     * one, because a side's text cannot: a film is named Unknown, and another None.
     *
     * @return array{signal: string, title: string, candidate: string, match: string, state: string}
     */
    private static function row(MatchSignal $signal, MatchCandidate $candidate, string $title, string $theirs, bool $bothKnown): array
    {
        $value = $candidate->signal($signal);

        return [
            'signal'    => ucfirst($signal->value),
            'title'     => $title,
            'candidate' => $theirs,
            'match'     => $value === null ? 'Unknown' : (int) round($value * 100) . '%',
            'state'     => match (true) {
                $value === null || !$bothKnown => '',
                (int) round($value * 100) === 100 => 'same',
                default => 'differs',
            },
        ];
    }

    /**
     * Whether the ids this title and the candidate both hold a provider for agree: `same` when
     * every shared provider has one id, `differs` when one has two, and '' when none is shared.
     * A site whose ID a record of the provider and the title's kind can never hold is passed by,
     * as the differences pass it by.
     *
     * @param array<string, string> $theirs The candidate's ids keyed by column.
     */
    private function linksAgree(array $theirs, string $service): string
    {
        $shared = 0;
        foreach ([DetailPanelLink::Tmdb, DetailPanelLink::Tvdb, DetailPanelLink::Imdb] as $site) {
            if (!$this->recordTakes($service, $site)) {
                continue;
            }
            $column = $site->value . '_id';
            $ours = trim($this->ids[$column] ?? '');
            $their = trim($theirs[$column] ?? '');
            if ($ours === '' || $ours === '0' || $their === '' || $their === '0') {
                continue;
            }
            if ($ours !== $their) {
                return 'differs';
            }
            $shared++;
        }

        return $shared > 0 ? 'same' : '';
    }

    /**
     * The candidate's name the searched name is closest to, or null when it has none. A name
     * written exactly as searched wins a tie, so "Shogun" is shown over "Shōgun" for a search of
     * Shogun.
     *
     * @param list<string> $names
     */
    private static function closestName(string $searched, array $names): ?string
    {
        $best = '';
        $bestScore = -1.0;
        foreach ($names as $name) {
            $score = TitleSimilarity::best($searched, $name);
            if ($score > $bestScore || ($score === $bestScore && $name === $searched)) {
                [$best, $bestScore] = [$name, $score];
            }
        }

        return $best === '' ? null : $best;
    }

    /**
     * A record's original language as the comparison shows it, in the two letters the files' audio
     * languages are shown in, so TheTVDB's `deu` and TMDB's `de` both read DE and are not taken
     * for two languages.
     */
    private static function languageCode(string $code): string
    {
        $code = trim($code);
        $short = strlen($code) === 3 ? (new LanguageUtils())->normalizeToIso2($code) : null;

        return strtoupper($short ?? $code);
    }

    private static function orNone(?int $year): string
    {
        return $year === null ? 'None' : (string) $year;
    }

    /** A runtime as the table shows it, or null when it is unknown. */
    private static function runtime(?float $seconds): ?string
    {
        $runtime = MediaComparisonTable::runtime($seconds);

        return $runtime === '' ? null : $runtime;
    }

    /**
     * The seasons and episodes as the table shows them, or null when no season holds an episode.
     *
     * @param array<int, int> $seasonEpisodes
     */
    private static function seasons(array $seasonEpisodes): ?string
    {
        $seasons = array_filter($seasonEpisodes, static fn(int $episodes, int $season): bool => $season > 0 && $episodes > 0, ARRAY_FILTER_USE_BOTH);
        if ($seasons === []) {
            return null;
        }

        return CountFormatter::withNoun(count($seasons), 'season', 'seasons') . ', ' . CountFormatter::withNoun(array_sum($seasons), 'episode', 'episodes');
    }

    /**
     * Ids keyed by scheme, such as `imdb`, keyed by column instead.
     *
     * @param array<string, string> $byScheme
     * @return array<string, string>
     */
    private static function columns(array $byScheme): array
    {
        $out = [];
        foreach ($byScheme as $scheme => $id) {
            $out[$scheme . '_id'] = $id;
        }

        return $out;
    }

    /**
     * Each ID the given ones hold on TMDB, TheTVDB, and IMDb, with the provider's name, the
     * address of the title's page on that site, and whether the ID is one of the title's that its
     * provider answered it no longer holds, which the Details draw as one link on each line.
     *
     * @param array<string, string> $ids The IDs keyed by column, such as `imdb_id`.
     * @param list<DetailPanelLink> $sites
     * @return list<array{label: string, id: string, url: string, gone: bool}>
     */
    private function idLinks(array $ids, array $sites = [DetailPanelLink::Tmdb, DetailPanelLink::Tvdb, DetailPanelLink::Imdb]): array
    {
        $out = [];
        foreach ($sites as $site) {
            $id = $site->shownId($ids);
            if ($id !== '' && $id !== '0') {
                $column = $site->value . '_id';
                $out[] = [
                    'label' => $this->idLabels[$column] ?? $site->label(),
                    'id'    => $id,
                    'url'   => $site->url($ids, $this->kind === MediaKind::Movie),
                    'gone'  => ($this->goneIds[$column] ?? null) === trim($ids[$column] ?? ''),
                ];
            }
        }

        return $out;
    }

    /** @param array<string, string> $ids */
    private function links(array $ids): string
    {
        $out = [];
        foreach ([DetailPanelLink::Tmdb, DetailPanelLink::Tvdb, DetailPanelLink::Imdb] as $site) {
            $column = $site->value . '_id';
            $id = trim($ids[$column] ?? '');
            if ($id !== '' && $id !== '0') {
                $out[] = ($this->idLabels[$column] ?? $site->label()) . ' ' . $id;
            }
        }

        return $out === [] ? 'None' : implode(', ', $out);
    }
}
