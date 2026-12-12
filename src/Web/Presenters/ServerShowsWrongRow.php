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
 * Any other file the server does not show by the ID a proved match of that provider names is one
 * Tabularr cannot tell too, even where the server shows it as the episode its file name gives,
 * because nothing compared what the server shows with what Tabularr knows the file holds. The cell
 * counts these files and no special, so the dialog lists the same files.
 */
final readonly class ServerShowsWrongRow
{
    /** What the Shown As column says of a file whose episode Tabularr cannot tell. */
    public const string NOT_KNOWN = 'Not known';

    /**
     * @param string $code The episode code of the file, such as S01E07.
     * @param string $holds The episode title of the episode the file holds, or ''.
     * @param string $shows What the server shows for the file.
     * @param string $shownAs Wrong episode, Missing, or Not known.
     * @param string $library The server's library that lists the file.
     * @param string $why Why Tabularr cannot tell a Not known file, {@see HeldEpisode::TO_CHECK},
     *                    {@see HeldEpisode::BY_NUMBER}, or {@see HeldEpisode::UNCOMPARED}, or ''
     *                    where the server tells too little.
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
     * The dialog's title, which says what its list holds: the files the server shows as the wrong
     * episode or as none, such as Files Plex Shows Wrong, the files whose episode Tabularr cannot
     * check there, or both, because a file that is not known is not one the server is known to show
     * wrong.
     *
     * @param list<self> $rows
     */
    public static function title(array $rows, string $typeLabel): string
    {
        $wrong = array_any($rows, static fn(self $row): bool => $row->shownAs !== self::NOT_KNOWN);
        $notKnown = array_any($rows, static fn(self $row): bool => $row->shownAs === self::NOT_KNOWN);

        return match (true) {
            $wrong && $notKnown => 'Files ' . $typeLabel . ' Shows Wrong or Tabularr Cannot Check',
            $notKnown           => 'Files Tabularr Cannot Check in ' . $typeLabel,
            default             => 'Files ' . $typeLabel . ' Shows Wrong',
        };
    }

    /**
     * The files the sentence under the list speaks of, which are the ones the server shows as the
     * wrong episode or as none: "these files" where the list holds no other, else the files by
     * their mark, such as "the files marked Wrong episode or Missing", because the sentence was
     * worked out for them and says nothing of a file that is not known. '' where the list holds
     * none of them, so no sentence stands under it.
     *
     * @param list<self> $rows
     */
    public static function shownWrongFiles(array $rows): string
    {
        $marks = array_values(array_unique(array_filter(array_map(static fn(self $row): string => $row->shownAs, $rows), static fn(string $mark): bool => $mark !== self::NOT_KNOWN)));
        if ($marks === []) {
            return '';
        }

        return count($marks) === count(array_unique(array_map(static fn(self $row): string => $row->shownAs, $rows)))
            ? 'these files'
            : 'the files marked ' . implode(' or ', $marks);
    }

    /**
     * What the Shown As column says of a file the cell counts, with why a Not known file is not
     * known, or '' for a file shown right or a special.
     *
     * @return array{string, string}
     */
    private static function shownAs(PlannedEpisode $episode): array
    {
        $why = $episode->held === null ? HeldEpisode::TO_CHECK : $episode->held->whyNotKnown($episode->now->ids);

        return match (true) {
            $episode->now->season === 0 => ['', ''],
            $episode->shownNow === ShownAs::Another => ['Wrong episode', ''],
            $episode->shownNow === ShownAs::Unmatched => ['Missing', ''],
            $why !== null => [self::NOT_KNOWN, $why],
            $episode->shownNow === ShownAs::Unknown => [self::NOT_KNOWN, $episode->held->unproved ?? ''],
            default => ['', ''],
        };
    }
}
