<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ShownAs;

/**
 * One file of the dialog of the files a media server shows wrong: a file outside the specials that a media server shows as the wrong
 * episode, as no episode, which the season table's cell counts as missing, or as an episode
 * Tabularr cannot tell, in the order the server shows the series in now. The cell counts these
 * files and no special, so the dialog lists the same files.
 */
final readonly class ServerShowsWrongRow
{
    /**
     * @param string $code The episode code of the file, such as S01E07.
     * @param string $holds The episode title of the episode the file holds, or ''.
     * @param string $shows What the server shows for the file.
     * @param string $shownAs Wrong episode, Missing, or Not known.
     * @param string $library The server's library that lists the file.
     */
    public function __construct(
        public string $code,
        public string $holds,
        public string $shows,
        public string $shownAs,
        public string $library,
    ) {}

    /**
     * The files the server shows wrong, missing, or not known, library by library, each file once
     * by its path, because two libraries over one folder list the same file.
     *
     * @return list<self>
     */
    public static function listOf(OrderPreview $preview): array
    {
        $rows = [];
        $seen = [];
        foreach ($preview->plan->shows ?? [] as $show) {
            foreach ($preview->episodesOf($show) as $episode) {
                $shownAs = self::shownAs($episode);
                $key = $episode->now->paths[0] ?? $show->remoteId . ':' . $episode->now->remoteId;
                if ($shownAs === '' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $rows[] = new self($episode->now->fileCode(), $episode->held->name ?? '', $episode->now->shownName(), $shownAs, $show->libraryName);
            }
        }

        return $rows;
    }

    /** What the Shown As column says of a file the cell counts, or '' for a file shown right or a special. */
    private static function shownAs(PlannedEpisode $episode): string
    {
        if ($episode->now->season === 0) {
            return '';
        }

        return match ($episode->shownNow) {
            ShownAs::Another   => 'Wrong episode',
            ShownAs::Unmatched => 'Missing',
            ShownAs::Unknown   => 'Not known',
            ShownAs::Right     => '',
        };
    }
}
