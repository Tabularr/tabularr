<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Utils\TitleYear;
use App\MetadataProvider\Models\PersonDecision;

/**
 * One row of Your Matches on Metadata Matches: a title match a person decided on one provider,
 * the record they confirmed or that the provider does not hold the title, and when.
 */
final readonly class YourMatchRow
{
    /**
     * @param string $label The provider's name, such as `TMDB`.
     * @param string $poster The address of the title's poster.
     */
    public function __construct(
        public PersonDecision $decision,
        public string $label,
        public string $poster,
    ) {}

    /** The title with its year, as every view of Title Matching names it. */
    public function name(): string
    {
        return TitleYear::name($this->decision->title, $this->decision->year);
    }

    /** What the person decided, as the bar above the row says it. */
    public function stateLabel(): string
    {
        return $this->decision->notOn ? 'Not on ' . $this->label : 'Matched on ' . $this->label;
    }

    public function kindLabel(): string
    {
        return $this->decision->kind === MediaKind::Movie->value ? 'Movie' : 'Series';
    }

    /**
     * The record confirmed, with its page on the provider's site, or null for a Not on choice. The
     * address is '' for a provider whose descriptor names no page for a title of this kind.
     *
     * @return array{label: string, id: string, url: string}|null
     */
    public function record(): ?array
    {
        if ($this->decision->notOn || $this->decision->providerId === '') {
            return null;
        }
        $page = ConnectionTypes::find($this->decision->service)->titlePages[$this->decision->kind] ?? '';
        $url = $page === '' ? '' : str_replace('{id}', rawurlencode($this->decision->providerId), $page);

        return ['label' => $this->label, 'id' => $this->decision->providerId, 'url' => $url];
    }
}
