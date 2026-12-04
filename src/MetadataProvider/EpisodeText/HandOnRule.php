<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeText;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\Json;
use App\Library\Merge\MergeExplanation;
use App\Library\Merge\PickedRow;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\Nfo\Source\NfoOwnRow;

/**
 * Decides, for one field of a title, a season, or an episode, whether the value Tabularr shows may
 * be handed to another program, and as whose.
 *
 * The value and the source that won it are the merge's own, from {@see PickedRow}, so this rule
 * ranks nothing itself. A winner may be handed on unless one of three things holds. A metadata
 * provider whose descriptor sets `textNeedsOwnKey`, which TheTVDB's does, may be handed on only from
 * a row the connection's own key fetched while the connection still holds that key. A metadata
 * provider's row of a match Tabularr is not sure of, a match found by name alone or one whose ids
 * disagree, is not handed on, and neither is its episode where the episode map is not sure of it.
 * And a value no source holds any longer, or one only a file Tabularr wrote holds, is not, because
 * where it came from is not known. Where the winner may not be handed on and a source that may holds
 * the identical value, trimmed of spaces at its ends, the value goes as that source's. Otherwise the
 * field stays out with the winner's reason, and another source's different value never takes its place.
 */
final readonly class HandOnRule
{
    /** The field of a summary, which holds the id of a shared text. */
    private const string SUMMARY = 'summary_id';

    /** The fields that hold a JSON list, which are the same when they list the same names. */
    private const array LISTS = ['genres_json', 'countries_json'];

    /**
     * @param array<string, bool> $ownKeys Whether each connection holds a key of the person's own, by its config key.
     * @param array<string, array{title: ?ProviderRowFacts, episodes: ?ProviderRowFacts}> $providers The title's provider rows, by provider type.
     * @param array<int, string> $texts The summaries the rows name, by shared text id.
     */
    public function __construct(
        private array $ownKeys,
        private array $providers,
        private array $texts,
    ) {}

    /** What of a title's own field is handed on. */
    public function ofTitle(PickedRow $row, string $field): HandedOn
    {
        return $this->decide($row, $field, 'title', null);
    }

    /** What of a season's field is handed on. */
    public function ofSeason(PickedRow $row, string $field): HandedOn
    {
        return $this->decide($row, $field, 'episodes', null);
    }

    /**
     * What of an episode's field is handed on.
     *
     * @param array<string, string> $states How sure the episode map is of each provider's episode of it, by provider type.
     */
    public function ofEpisode(PickedRow $row, string $field, array $states): HandedOn
    {
        return $this->decide($row, $field, 'episodes', $states);
    }

    /**
     * Why a title's credits from `$source` are not handed on, or null when they are. A media server's
     * cast that only repeats what Tabularr gave the server, `$echo`, has no source of its own.
     */
    public function ofCredits(string $source, bool $echo): ?LeftOutReason
    {
        return $echo ? LeftOutReason::NoSource : $this->reasonAgainst($source, 'title', null);
    }

    /**
     * @param 'title'|'episodes' $rowOf Which of the provider's rows the field comes from.
     * @param array<string, string>|null $states An episode's match states, null for a title or a season.
     */
    private function decide(PickedRow $row, string $field, string $rowOf, ?array $states): HandedOn
    {
        $picked = $row->fields[$field] ?? null;
        if ($picked === null || $this->shown($field, $picked['value']) === null) {
            return HandedOn::nothing();
        }
        $reason = $this->reasonAgainst($picked['source'], $rowOf, $states);
        if ($reason === null) {
            return HandedOn::value($this->shown($field, $picked['value']), $picked['source']);
        }
        foreach ($row->holdersOf($field) as $holder) {
            if ($holder['source'] !== $picked['source'] && $this->reasonAgainst($holder['source'], $rowOf, $states) === null && $this->same($field, $holder['value'], $picked['value'])) {
                return HandedOn::value($this->shown($field, $picked['value']), $holder['source']);
            }
        }

        return HandedOn::leftOut($reason);
    }

    /**
     * Why a source's value may not be handed on, or null when it may.
     *
     * @param 'title'|'episodes' $rowOf
     * @param array<string, string>|null $states
     */
    private function reasonAgainst(string $source, string $rowOf, ?array $states): ?LeftOutReason
    {
        if ($source === MergeExplanation::STORED || $source === NfoOwnRow::SOURCE || $source === '') {
            return LeftOutReason::NoSource;
        }
        if (!in_array($source, ConnectionRole::MetadataProvider->types(), true)) {
            return null;
        }
        $facts = $this->providers[$source][$rowOf] ?? null;
        if ($facts === null || !$facts->sure) {
            return LeftOutReason::NotSure;
        }
        if ($states !== null && !in_array($states[$source] ?? '', [EpisodeMatchState::Sure->value, EpisodeMatchState::Person->value], true)) {
            return LeftOutReason::EpisodeNotSure;
        }
        if (ConnectionTypes::find($source)?->textNeedsOwnKey === true) {
            $fetched = $rowOf === 'title' ? $facts->ownKey : $facts->episodesOwnKey;
            if (!($this->ownKeys[$facts->connectionKey] ?? false) || !$fetched) {
                return LeftOutReason::OwnKey;
            }
        }

        return null;
    }

    /** The value as it is handed on: a summary's text, a list as it is, or the value trimmed, and null for nothing. */
    private function shown(string $field, mixed $value): mixed
    {
        if ($field === self::SUMMARY) {
            $text = trim($this->texts[is_numeric($value) ? (int) $value : 0] ?? '');

            return $text === '' ? null : $text;
        }
        if (in_array($field, self::LISTS, true)) {
            return self::names($value) === [] ? null : $value;
        }
        $text = is_scalar($value) ? trim((string) $value) : '';

        return $text === '' ? null : (is_string($value) ? $text : $value);
    }

    /** Whether two sources hold the identical value of a field, trimmed of spaces at its ends. */
    private function same(string $field, mixed $one, mixed $other): bool
    {
        if (in_array($field, self::LISTS, true)) {
            $a = self::names($one);
            $b = self::names($other);
            sort($a);
            sort($b);

            return $a !== [] && $a === $b;
        }
        $a = $this->shown($field, $one);
        $b = $this->shown($field, $other);

        return is_scalar($a) && is_scalar($b) && (string) $a === (string) $b;
    }

    /**
     * The names a JSON list holds, each trimmed and none empty.
     *
     * @return list<string>
     */
    public static function names(mixed $json): array
    {
        $decoded = is_string($json) ? Json::decodeArrayOrEmpty($json) : (is_array($json) ? $json : []);

        return array_values(array_filter(array_map(static fn(mixed $name): string => is_string($name) ? trim($name) : '', $decoded), static fn(string $name): bool => $name !== ''));
    }
}
