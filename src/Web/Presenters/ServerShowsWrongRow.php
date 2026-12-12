<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Library\EpisodeGuard\HeldEpisode;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ShownAs;

/**
 * One file of the dialog of the files a media server shows wrong: a file outside the specials that
 * a media server shows as the wrong episode, as no episode, which the season table's cell counts as
 * missing, or as an episode Tabularr cannot tell, in the order the server shows the series in now.
 * Any other file whose episode no match proves is one Tabularr cannot tell too, even where the
 * server shows it as the episode its file name gives, because Tabularr does not know which episode
 * it holds. The cell counts these files and no special, so the dialog lists the same files.
 */
final readonly class ServerShowsWrongRow
{
    /**
     * @param string $code The episode code of the file, such as S01E07.
     * @param string $holds The episode title of the episode the file holds, or ''.
     * @param string $shows What the server shows for the file.
     * @param string $shownAs Wrong episode, Missing, or Not known.
     * @param string $library The server's library that lists the file.
     * @param string $why Why Tabularr cannot tell a Not known file, {@see HeldEpisode::TO_CHECK} or
     *                    {@see HeldEpisode::BY_NUMBER}, or '' where the server tells too little.
     */
    public function __construct(
        public string $code,
        public string $holds,
        public string $shows,
        public string $shownAs,
        public string $library,
        public string $why = '',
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
                [$shownAs, $why] = self::shownAs($episode);
                $key = $episode->now->paths[0] ?? $show->remoteId . ':' . $episode->now->remoteId;
                if ($shownAs === '' || isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $rows[] = new self($episode->now->fileCode(), $episode->held->name ?? '', $episode->now->shownName(), $shownAs, $show->libraryName, $why);
            }
        }

        return $rows;
    }

    /**
     * What the Shown As column says of a file the cell counts, with why a Not known file is not
     * known, or '' for a file shown right or a special.
     *
     * @return array{string, string}
     */
    private static function shownAs(PlannedEpisode $episode): array
    {
        $unproved = $episode->held === null ? HeldEpisode::TO_CHECK : $episode->held->unproved;

        return match (true) {
            $episode->now->season === 0 => ['', ''],
            $episode->shownNow === ShownAs::Another => ['Wrong episode', ''],
            $episode->shownNow === ShownAs::Unmatched => ['Missing', ''],
            $unproved !== '' => ['Not known', $unproved],
            $episode->shownNow === ShownAs::Unknown => ['Not known', ''],
            default => ['', ''],
        };
    }
}
