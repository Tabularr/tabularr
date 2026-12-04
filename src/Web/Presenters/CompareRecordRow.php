<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Core\Utils\TitleYear;

/**
 * One row of Unlinked Records in Compare Providers: a title both sites have a record of, where the
 * lacking site's record names no record of the other site or names another one. The row shows each
 * site's id and the id each record names of the other site, as two links, the TMDB record's to
 * TheTVDB and the TheTVDB record's to TMDB, with the button that opens the page for editing the
 * lacking site's record.
 */
final readonly class CompareRecordRow
{
    public function __construct(
        public int $titleId,
        public ?MediaKind $kind,
        public string $title,
        public ?int $year,
        public string $lacksId,
        public string $lacksUrl,
        public string $lacksNames,
        public string $hasId,
        public string $hasUrl,
        public string $hasNames,
        public string $editUrl,
    ) {}

    /** The title with its year, as every row of Metadata Matches names it. */
    public function name(): string
    {
        return TitleYear::name($this->title, $this->year);
    }

    /**
     * The two links of the row, in the order the table shows them: the TMDB record's link to
     * TheTVDB, then the TheTVDB record's link to TMDB. Each holds the record's id and address, the
     * id it names on the other site, '' for none, and whether the record it names is the one Tabularr
     * matched and names it back, so the link goes both ways.
     *
     * @return array{0: array{fromId: string, fromUrl: string, to: string, both: bool}, 1: array{fromId: string, fromUrl: string, to: string, both: bool}}
     */
    public function links(CompareSide $side): array
    {
        $lacks = ['id' => $this->lacksId, 'url' => $this->lacksUrl, 'names' => $this->lacksNames];
        $has = ['id' => $this->hasId, 'url' => $this->hasUrl, 'names' => $this->hasNames];
        [$tmdb, $tvdb] = $side === CompareSide::Tvdb ? [$lacks, $has] : [$has, $lacks];

        return [self::link($tmdb, $tvdb), self::link($tvdb, $tmdb)];
    }

    /**
     * @param array{id: string, url: string, names: string} $from
     * @param array{id: string, url: string, names: string} $other
     * @return array{fromId: string, fromUrl: string, to: string, both: bool}
     */
    private static function link(array $from, array $other): array
    {
        return [
            'fromId'  => $from['id'],
            'fromUrl' => $from['url'],
            'to'      => $from['names'],
            'both'    => $from['names'] !== '' && $from['names'] === $other['id'] && $other['names'] === $from['id'],
        ];
    }

    /** The kind in the Kind column: Movie or Series. */
    public function kindLabel(): string
    {
        return $this->kind === MediaKind::Movie ? 'Movie' : 'Series';
    }
}
