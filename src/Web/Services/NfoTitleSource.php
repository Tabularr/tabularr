<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\Cast;
use App\Core\Utils\DateFormatterFactory;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\Merge\MetadataMergeService;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\MetadataProvider\MetadataProviderAnchors;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\NfoIds\NfoAlbumIdConflicts;
use App\MetadataProvider\NfoIds\NfoUnheldIds;
use App\Nfo\Scan\NfoRole;
use App\Nfo\Source\NfoSource;
use App\Nfo\Source\NfoTitleValues;
use App\Web\Presenters\NfoSourceText;
use App\Web\Presenters\StatusTone;
use App\Web\Repositories\NfoDetailRepository;

/** What a title's NFO files give the Sources tab, while NFO files are a source or Tabularr wrote some. */
class NfoTitleSource
{
    /** The values shown as they are stored, by the key the panel reads. */
    private const array TEXTS = [
        'title', 'original_title', 'english_title', 'local_title', 'title_sort', 'release_date', 'studio', 'tagline',
        'summary', 'edition', 'release_source', 'original_file_name', 'user_note', 'tvdb_id', 'tmdb_id', 'imdb_id', 'tvmaze_id',
        'artist', 'record_label', 'album_type', 'musicbrainz_artist_id', 'musicbrainz_release_group_id', 'musicbrainz_release_id',
    ];

    private const array RATINGS = ['rating_imdb', 'rating_tmdb', 'rating_rt_critic', 'rating_rt_audience', 'rating_metacritic'];

    /** The IDs a metadata provider can answer it holds nothing under, by the file's column, with their names. */
    private const array PROVIDER_IDS = ['tvdb_id' => [ExternalIdScheme::Tvdb, 'TVDB'], 'tmdb_id' => [ExternalIdScheme::Tmdb, 'TMDB'], 'imdb_id' => [ExternalIdScheme::Imdb, 'IMDb']];

    public function __construct(
        private readonly NfoDetailRepository $details,
        private readonly NfoSource $source,
        private readonly MetadataChoiceResolver $choices,
        private readonly NfoAlbumIdConflicts $albumIds,
        private readonly MetadataMergeService $merge,
        private readonly ResultHandler $resultHandler,
        private readonly NfoUnheldIds $unheldIds,
        private readonly DateFormatterFactory $dates,
    ) {}

    /**
     * The values of the file that speaks for the title, and the sentences of the Sources tab, or null
     * when there is nothing to say.
     *
     * @return array{lines: list<array{tone: StatusTone, text: string, href: string}>, file: array{name: string, read_at: string, media_file_id: int}, details: array<string, mixed>}|null
     */
    public function forTitle(?int $titleId, ?int $mediaFileId = null): ?array
    {
        $isRead = $this->source->isRead();
        if ($titleId === null || $titleId < 1 || (!$isRead && !$this->source->isWritten())) {
            return null;
        }
        $own = $this->merge->fromOwnFiles($titleId)->log($this->resultHandler, __METHOD__);
        $tags = $own->isSuccess() ? $own->getValue() : ['title' => [], 'entries' => []];
        $title = $this->details->titleFile($titleId)->log($this->resultHandler, __METHOD__);
        $counts = $this->details->episodeCounts($titleId)->log($this->resultHandler, __METHOD__);
        $file = $title->isSuccess() ? $title->getValue() : null;
        $lines = $file === null ? [] : [...NfoSourceText::file($file, $tags['title']), ...$this->unheldLines($file)];
        if ($mediaFileId !== null) {
            $episode = $this->details->episodeFile($mediaFileId)->log($this->resultHandler, __METHOD__);
            $row = $episode->isSuccess() ? $episode->getValue() : null;
            // A file of several episodes names the tags that any of them takes from it.
            $taken = $row === null ? [] : array_map(static fn(array $held): array => $tags['entries'][$held[2]] ?? [], NfoSourceText::episodes($row));
            $lines = [...$lines, ...($row === null ? [] : NfoSourceText::file($row, array_values(array_unique(array_merge(...$taken)))))];
        }
        if ($counts->isSuccess()) {
            $lines = [...$lines, ...NfoSourceText::series($counts->getValue(), $titleId, count($tags['entries']))];
        }
        if ($file !== null && Cast::toString($file['role_kind'] ?? '') === NfoRole::Album->value) {
            $conflicts = $this->albumIds->of([$titleId])->log($this->resultHandler, __METHOD__);
            $lines = [...$lines, ...NfoSourceText::albumIds(Cast::toString($file['file_name'] ?? ''), $conflicts->isSuccess() ? $conflicts->getValue()[$titleId] ?? [] : [])];
        }
        $artist = $this->details->artistFile($titleId)->log($this->resultHandler, __METHOD__);
        $lines = [...$lines, ...($artist->isFailure() || $artist->getValue() === null ? [] : NfoSourceText::artist($artist->getValue()))];
        if ($file === null && $lines === []) {
            return null;
        }

        return [
            'lines'   => $lines,
            'file'    => [
                'name'          => Cast::toString($file['file_name'] ?? ''),
                'read_at'       => Cast::toString($file['read_at'] ?? ''),
                'media_file_id' => Cast::toInt($file['media_file_id'] ?? 0),
            ],
            // A file that speaks for nothing shows its sentence and no value.
            'details' => $file !== null && Cast::toInt($file['speaks'] ?? 0) === 1 ? $this->valuesOf($titleId, $file) : [],
        ];
    }

    /**
     * A line for each ID of the title's file that its provider answered it holds nothing under,
     * which the merge leaves out.
     *
     * @param array<string, mixed> $file a row of `NfoDetailRepository::titleFile()`
     * @return list<array{tone: StatusTone, text: string, href: string}>
     */
    private function unheldLines(array $file): array
    {
        $kind = match (Cast::toString($file['role_kind'] ?? '')) {
            NfoRole::Movie->value  => MediaKind::Movie,
            NfoRole::Series->value => MediaKind::Series,
            default                => null,
        };
        $ids = [];
        foreach (self::PROVIDER_IDS as $column => [$scheme]) {
            $id = strtolower(trim(Cast::toString($file[$column] ?? '')));
            if ($kind !== null && $id !== '') {
                $ids[$column] = ['kind' => $kind, 'scheme' => $scheme, 'id' => $id];
            }
        }
        $read = $ids === [] ? null : $this->unheldIds->among(array_values($ids))->log($this->resultHandler, __METHOD__);
        if ($read === null || $read->isFailure()) {
            return [];
        }
        $answers = $read->getValue();
        $dates = $this->dates->create();
        $lines = [];
        foreach ($ids as $column => $named) {
            $answer = $answers[MetadataProviderAnchors::conversionKey($named['kind'], $named['scheme'], $named['id'])] ?? null;
            if ($answer !== null) {
                $provider = ConnectionTypes::find($answer['type'])->label ?? $answer['type'];
                $lines[] = NfoSourceText::unheldId(Cast::toString($file['file_name'] ?? ''), self::PROVIDER_IDS[$column][1], $named['id'], $provider, $dates->absolute($answer['asked_at']));
            }
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $file
     * @return array<string, mixed>
     */
    private function valuesOf(int $titleId, array $file): array
    {
        $values = [];
        foreach (self::TEXTS as $key) {
            $values[$key] = Cast::toString($file[$key] ?? '');
        }
        foreach (self::RATINGS as $key) {
            $values[$key] = $file[$key] ?? null;
        }
        foreach (['genres', 'countries', 'tags', 'languages', 'styles'] as $key) {
            $values[$key] = Cast::toUniqueTrimmedNonEmptyStringList(Json::decodeArrayOrEmpty(Cast::toString($file[$key . '_json'] ?? '')));
        }
        $choices = $this->choices->forTitles([$titleId])->log($this->resultHandler, __METHOD__);
        $status = Cast::toString($file['status'] ?? '');

        return [
            ...$values,
            'year'          => isset($file['year']) ? Cast::toInt($file['year']) : null,
            'duration'      => isset($file['duration']) ? Cast::toFloat($file['duration']) : null,
            'collection'    => Cast::toString($file['collection_title'] ?? ''),
            // The name an alternate has, else the order's own.
            'episode_order' => Cast::toString($file['episode_group_name'] ?? '') ?: EpisodeOrder::fromNfoGroup(Cast::toString($file['episode_group'] ?? ''))?->label() ?? '',
            'status'        => NfoTitleValues::status($status, Cast::toString($file['role_kind'] ?? '')) ?? $status,
            'certification' => NfoTitleValues::certification(
                isset($file['certifications_json']) ? Cast::toString($file['certifications_json']) : null,
                $choices->isSuccess() ? $choices->getValue()->for($titleId)->certificationCountry : '',
            ) ?? '',
        ];
    }
}
