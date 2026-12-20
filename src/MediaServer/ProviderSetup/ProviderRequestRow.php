<?php

declare(strict_types=1);

namespace App\MediaServer\ProviderSetup;

use App\Config\Model\MediaKind;
use App\Core\Utils\EpisodeCode;

/** One row of the Recent Requests list, with the title the app has for what was asked. */
final readonly class ProviderRequestRow
{
    public function __construct(
        public int $askedAt,
        public string $server,
        public string $kind,
        public ?string $title,
        public ?int $season,
        public ?int $episode,
        public ?string $askedName,
        public ProviderRequestOutcome $outcome,
        public int $items,
        /** The key of the Plex connection whose address the request came from, or '' for any other caller. */
        public string $connection = '',
        public int $leftOutOwnKey = 0,
        /** The ID Plex asked by, or null, which {@see nameOrId()} shows where Plex gave no name. */
        public ?string $askedId = null,
        /** @var list<array{int, int}> Every episode of a file of more than one, each as its season and number, or none. */
        public array $episodes = [],
    ) {}

    /**
     * The name Plex asked for, or where it gave none, the ID it asked by. The key of an item reads as
     * its kind and numbers, such as "Show 12, Season 3, Episode 4", and any other ID shows as Plex
     * sent it. It is '' when Plex gave neither.
     */
    public function nameOrId(): string
    {
        if ($this->askedName !== null) {
            return $this->askedName;
        }
        if ($this->askedId === null) {
            return '';
        }
        if (preg_match('/\A(movie|show|season|episode)-(\d+)(?:-(\d+))?(?:-(\d+))?\z/', $this->askedId, $parts) !== 1) {
            return $this->askedId;
        }
        $words = [($parts[1] === MediaKind::Movie->value ? 'Movie ' : 'Show ') . $parts[2]];
        if (($parts[3] ?? '') !== '') {
            $words[] = 'Season ' . $parts[3];
        }
        if (($parts[4] ?? '') !== '') {
            $words[] = 'Episode ' . $parts[4];
        }

        return implode(', ', $words);
    }

    /**
     * What Tabularr answered or why it answered nothing, and how many fields it left out because
     * TheTVDB's text needs the user's own key, as whole sentences.
     */
    public function answer(): string
    {
        $sentence = $this->outcome->sentence($this->items);
        if ($this->leftOutOwnKey === 0 || $this->outcome === ProviderRequestOutcome::OwnKeyNeeded) {
            return $sentence;
        }

        return $sentence . ' ' . ($this->leftOutOwnKey === 1 ? '1 field was' : number_format($this->leftOutOwnKey) . ' fields were')
            . " left out, because TVDB's text needs a key of your own in the TVDB connection.";
    }

    /**
     * What Plex asked, as a noun phrase. A refusal for the rate or for a body too large comes before
     * the request is read, so it does not know, but an answer too large was read first.
     */
    public function asked(): string
    {
        if ($this->outcome->refused() && $this->kind === ProviderRequest::KIND_OTHER) {
            return 'Not read, because it was refused';
        }

        return match ($this->kind) {
            ProviderRequest::KIND_PROVIDER      => 'The provider',
            ProviderRequest::KIND_MATCH_MOVIE   => 'A match for a movie',
            ProviderRequest::KIND_MATCH_SHOW    => 'A match for a show',
            ProviderRequest::KIND_MATCH_SEASON  => 'A match for a season',
            ProviderRequest::KIND_MATCH_EPISODE => 'A match for an episode',
            ProviderRequest::KIND_MOVIE         => 'A movie',
            ProviderRequest::KIND_ITEM          => $this->episode !== null ? 'An episode' : ($this->season !== null ? 'A season' : 'A show'),
            ProviderRequest::KIND_CHILDREN      => $this->season !== null ? 'The episodes of a season' : 'The seasons of a show',
            ProviderRequest::KIND_GRANDCHILDREN => 'Every episode of a show',
            ProviderRequest::KIND_IMAGES        => 'The pictures of an item',
            ProviderRequest::KIND_EXTRAS        => 'The extras of an item',
            default                             => 'A page the provider does not have',
        };
    }

    /** The title Tabularr has and the numbers, such as "Firefly S01E02" or "Firefly S01E02-E03", or '' when it has none. */
    public function item(): string
    {
        $numbers = match (true) {
            count($this->episodes) > 1                        => EpisodeCode::ofFile($this->episodes),
            $this->season !== null && $this->episode !== null => EpisodeCode::episode($this->season, $this->episode),
            $this->season !== null                            => 'Season ' . $this->season,
            default                                           => '',
        };

        return trim(($this->title ?? '') . ' ' . $numbers);
    }
}
