<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Library\EpisodeGuard\HeldEpisode;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ShownAs;
use App\MetadataProvider\EpisodeMap\EpisodeMatchRun;
use App\MetadataProvider\EpisodeMap\EpisodeTitleAgreement;

/**
 * One file of the dialog of the files a media server shows wrong: a file outside the specials that
 * a media server shows as the wrong episode, as no episode, which the season table's cell counts as
 * missing, or as an episode Tabularr cannot tell, in the order the server shows the series in now.
 * Any other file the server does not show by the ID a proved match of that provider names is one
 * Tabularr cannot tell too, even where the server shows it as the episode its file name gives,
 * because nothing compared what the server shows with what Tabularr knows the file holds. The cell
 * counts these files and no special, so the dialog lists the same files under Files with a
 * Problem, and under All Files every file the server holds, each with its mark.
 *
 * The file name is the point every other column is compared with: Title in Filename is the episode
 * title the file's own name gives, and the Sonarr and server columns say Same where they give the
 * same episode title, by the rule the card's warning and Rename in Sonarr count a file by,
 * {@see EpisodeTitleAgreement}, so letter case, punctuation, spacing, and a title cut short do not
 * count and a word does. A cell that reads Same therefore never stands beside an offer to rename
 * the file, and a title in either column always differs from the file name's by its words.
 */
final readonly class ServerShowsWrongRow
{
    /** What the Shown As column says of a file whose episode Tabularr cannot tell. */
    public const string NOT_KNOWN = 'Not known';

    /** What the Shown As column says of a file the server shows as its right episode, which only All Files lists. */
    public const string RIGHT = 'Right episode';

    /** The sentence under the list where some files' names give other episode titles than Sonarr's, beside Rename in Sonarr. */
    public const string OUT_OF_DATE = 'Some of these files have out-of-date file names, which give other episode titles than the ones Sonarr has for them. Rename in Sonarr gives each file the file name Sonarr gives its episode.';

    /**
     * @param string $code The episode code of the file, such as S01E07.
     * @param string $fileTitle The episode title the file's own name gives, or '' where it gives none.
     * @param string|null $sonarr The episode title of the episode Sonarr has the file under, '' where
     *                            Sonarr gives it none, or null where Sonarr has no record of the file.
     * @param string $shows What the server shows for the file, or "Not matched".
     * @param string $shownAs Wrong episode, Missing, Not known, or Right episode.
     * @param string $library The server's library that lists the file.
     * @param string $why Why Tabularr cannot tell a Not known file, {@see HeldEpisode::TO_CHECK},
     *                    {@see HeldEpisode::BY_NUMBER}, or {@see HeldEpisode::UNCOMPARED}, or ''
     *                    where the server tells too little.
     * @param bool $problem Whether the cell counts the file, so Files with a Problem lists it.
     * @param int $entryId The media entry of the file's episode, which Choose Episodes opens on, or 0.
     * @param bool $identified Whether the server tells which episode it shows, so `$shows` is a title.
     * @param bool $special Whether the file holds a special, which no order puts right and the cell does not count.
     * @param list<string> $sonarrTitles Sonarr's title of each episode the file holds, in their order, which
     *                                   the file name's title is compared with, or none to compare with
     *                                   `$sonarr` alone.
     */
    public function __construct(
        public string $code,
        public string $fileTitle,
        public ?string $sonarr,
        public string $shows,
        public string $shownAs,
        public string $library,
        public string $why = '',
        public bool $problem = true,
        public int $entryId = 0,
        public bool $identified = true,
        public bool $special = false,
        public array $sonarrTitles = [],
    ) {}

    /**
     * The files the server shows wrong, missing, or not known, library by library, each file once
     * by its path, because two libraries over one folder list the same file.
     *
     * @return list<self>
     */
    public static function listOf(OrderPreview $preview): array
    {
        return array_values(array_filter(self::allOf($preview), static fn(self $row): bool => $row->problem));
    }

    /**
     * Every file the server holds of the series, library by library and each file once by its
     * path, the specials included, each with its mark: the files {@see listOf()} lists and the
     * files the server shows as the right episode.
     *
     * @return list<self>
     */
    public static function allOf(OrderPreview $preview): array
    {
        $rows = [];
        $seen = [];
        $sonarrTitles = self::sonarrTitlesByPath($preview);
        foreach ($preview->plan->shows ?? [] as $show) {
            foreach ($preview->episodesOf($show) as $episode) {
                $key = $episode->now->paths[0] ?? $show->remoteId . ':' . $episode->now->remoteId;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                [$shownAs, $why] = self::shownAs($episode);
                $path = $episode->now->paths[0] ?? '';
                $rows[] = new self(
                    $episode->now->fileCode(),
                    $path === '' ? '' : EpisodeMatchRun::titleText(basename(str_replace('\\', '/', $path))),
                    $episode->held?->sonarrName,
                    $episode->now->shownName(),
                    $shownAs,
                    $show->libraryName,
                    $why,
                    $episode->now->season !== 0 && $shownAs !== self::RIGHT,
                    $episode->held->entryId ?? 0,
                    $episode->now->identified(),
                    $episode->now->season === 0,
                    $path === '' ? [] : $sonarrTitles[$path] ?? [],
                );
            }
        }

        return $rows;
    }

    /** Whether Sonarr's episode titles are the ones the file's own name gives, so its cell says Same. */
    public function sonarrSame(): bool
    {
        return $this->sonarr !== null && EpisodeTitleAgreement::agrees($this->fileTitle, $this->titlesOfSonarr());
    }

    /** Whether the server shows the episode title the file's own name gives, so its cell says Same. */
    public function serverSame(): bool
    {
        return $this->identified && EpisodeTitleAgreement::agrees($this->fileTitle, [$this->shows]);
    }

    /**
     * Whether the file's own name gives other episode titles than Sonarr's, so its name is out of date
     * and Rename in Sonarr puts it right, by the rule Rename in Sonarr and the card's warning count
     * such a file by, {@see EpisodeTitleAgreement::differs()}.
     */
    public function sonarrDiffers(): bool
    {
        return $this->sonarr !== null && EpisodeTitleAgreement::differs($this->fileTitle, $this->titlesOfSonarr());
    }

    /** @return list<string> Sonarr's titles of the file's episodes, or its one title where no other is known. */
    private function titlesOfSonarr(): array
    {
        return $this->sonarrTitles !== [] ? $this->sonarrTitles : [(string) $this->sonarr];
    }

    /**
     * Sonarr's title of each episode each file holds, by the file's path, in the order the server
     * shows the episodes, so a file of several episodes is compared with Sonarr's titles of all of them.
     * A file Sonarr has no record of has none.
     *
     * @return array<string, list<string>>
     */
    private static function sonarrTitlesByPath(OrderPreview $preview): array
    {
        $titles = [];
        $seen = [];
        foreach ($preview->plan->shows ?? [] as $show) {
            foreach ($preview->episodesOf($show) as $episode) {
                $path = $episode->now->paths[0] ?? '';
                $entry = $episode->held->entryId ?? 0;
                if ($path === '' || $episode->held?->sonarrName === null || isset($seen[$path][$entry])) {
                    continue;
                }
                $seen[$path][$entry] = true;
                $titles[$path][] = $episode->held->sonarrName;
            }
        }

        return $titles;
    }

    /**
     * The dialog's title, which is true in every state the dialog opens in. While the list holds
     * files it says what they are: the files the server shows as the wrong episode or as none, such
     * as Files Plex Shows Wrong, the files whose episode Tabularr cannot check there, or both,
     * because a file that is not known is not one the server is known to show wrong. With no file
     * listed it says what the body says: that the server shows every file right, such as Plex Shows
     * Every File Right, or, where the server holds no episode of some files on disk, Files Missing in
     * Plex, and where the read failed only What Plex Shows, because nothing is known then.
     *
     * @param list<self> $rows The files with a problem, {@see listOf()}.
     */
    public static function title(array $rows, string $typeLabel, ?OrderPreview $preview = null): string
    {
        if ($rows === [] && $preview !== null) {
            return match (true) {
                $preview->problem !== '' || $preview->plan === null => 'What ' . $typeLabel . ' Shows',
                $preview->plan->notHeld > 0                         => 'Files Missing in ' . $typeLabel,
                default                                             => $typeLabel . ' Shows Every File Right',
            };
        }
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
     * What the Shown As column says of a file, with why a Not known file is not known. A special
     * the server shows wrong is marked so too, though the cell does not count it.
     *
     * @return array{string, string}
     */
    private static function shownAs(PlannedEpisode $episode): array
    {
        $why = $episode->held === null ? HeldEpisode::TO_CHECK : $episode->held->whyNotKnown($episode->now->ids, $episode->now->title);

        return match (true) {
            $episode->shownNow === ShownAs::Another => ['Wrong episode', ''],
            $episode->shownNow === ShownAs::Unmatched => ['Missing', ''],
            $why !== null => [self::NOT_KNOWN, $why],
            $episode->shownNow === ShownAs::Unknown => [self::NOT_KNOWN, $episode->held->unproved ?? ''],
            default => [self::RIGHT, ''],
        };
    }
}
