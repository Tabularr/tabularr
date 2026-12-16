<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Library\EpisodeGuard\HeldEpisode;
use App\MediaServer\EpisodeOrders\PlannedEpisode;
use App\MediaServer\EpisodeOrders\ServerEpisode;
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
 * Problem, and under All Files every file the server holds, each with its mark. A file on disk that
 * the server holds no episode of is listed as Missing, as the cell counts it, and a file the server
 * lists at a path that is no longer on disk is listed as Not on disk under Files with a Problem,
 * though the cell counts it nowhere, because the file it held is on disk under another path.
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

    /** What the Shown As column says of a file the server shows as no episode, or a file on disk it holds no episode of. */
    public const string MISSING = 'Missing';

    /** What the Shown As column says of a file the server lists at a path that is no longer on disk. */
    public const string NOT_ON_DISK = 'Not on disk';

    /** What the server's column says of a file on disk the server holds no episode of. */
    public const string NO_EPISODE = 'No episode';

    /** The sentence under the list where some files' names give other episode titles or numbers than Sonarr's, beside Rename in Sonarr. */
    public const string OUT_OF_DATE = 'Some of these files have out-of-date file names, which give other episode titles or numbers than the ones Sonarr has for them. Rename in Sonarr gives each file the file name Sonarr gives its episode.';

    /**
     * @param string $code The episode code of the file, such as S01E07.
     * @param string $fileTitle The episode title the file's own name gives, or '' where it gives none.
     * @param string|null $sonarr The episode title of the episode Sonarr has the file under, '' where
     *                            Sonarr gives it none, or null where Sonarr has no record of the file.
     * @param string $shows What the server shows for the file, "Not matched", or "No episode" for a file
     *                      the server holds no episode of.
     * @param string $shownAs Wrong episode, Missing, Not known, Not on disk, or Right episode.
     * @param string $library The server's library that lists the file, '' for a file the server holds no episode of.
     * @param string $why Why Tabularr cannot tell a Not known file, {@see HeldEpisode::TO_CHECK},
     *                    {@see HeldEpisode::BY_NUMBER}, {@see HeldEpisode::UNCOMPARED}, or
     *                    {@see HeldEpisode::SEVERAL}, or ''
     *                    where the server tells too little.
     * @param bool $problem Whether the cell counts the file, so Files with a Problem lists it.
     * @param int $entryId The media entry of the file's episode, which Choose Episodes opens on, or 0.
     * @param bool $identified Whether the server tells which episode it shows, so `$shows` is a title.
     * @param bool $special Whether the file holds a special, which no order puts right and the cell does not count.
     * @param list<string> $sonarrTitles Sonarr's title of each episode the file holds, in their order, which
     *                                   the file name's title is compared with, or none to compare with
     *                                   `$sonarr` alone.
     * @param bool $onServer Whether the server holds an episode of the file, which is false for a file
     *                       on disk the server holds no episode of.
     * @param bool $numberedOther Whether the file's name numbers another episode than the one Sonarr has it on.
     * @param bool $byAirDate Whether the file is named by its air date and no number, so the server finds its episode by that date.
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
        public bool $onServer = true,
        public bool $numberedOther = false,
        public bool $byAirDate = false,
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
     * path and by the worst of what the server shows for it, as the cell counts it, the specials
     * included, each with its mark: the files {@see listOf()} lists and the
     * files the server shows as the right episode. Each file on disk the server holds no episode of
     * stands after the files of its episode number, so a renamed file stands beside the old path the
     * server still lists it at.
     *
     * @return list<self>
     */
    public static function allOf(OrderPreview $preview): array
    {
        $rows = [];
        /** @var array<string, PlannedEpisode> $listed The item each file is listed by, by the file's key. */
        $listed = [];
        $sonarrTitles = self::sonarrTitlesByPath($preview);
        foreach ($preview->plan->shows ?? [] as $show) {
            foreach ($preview->episodesOf($show) as $item) {
                foreach ($item->asFiles() as $episode) {
                    $path = $episode->now->paths[0] ?? '';
                    $key = $path !== '' ? $path : $show->remoteId . ':' . $episode->now->remoteId;
                    if (isset($listed[$key]) && !$episode->isShownWorseThan($listed[$key])) {
                        continue;
                    }
                    $listed[$key] = $episode;
                    // A file of several episodes the server shows as fewer holds none the server's one can be compared with, and Sonarr's titles of it are still known.
                    $held = $episode->held ?? $episode->fileHolds[0] ?? null;
                    [$shownAs, $why] = self::shownAs($episode);
                    $rows[$key] = new self(
                        $episode->now->fileCode(),
                        $path === '' ? '' : EpisodeMatchRun::titleText(basename(str_replace('\\', '/', $path))),
                        $held?->sonarrName,
                        $episode->now->shownName(),
                        $shownAs,
                        $show->libraryName,
                        $why,
                        !$episode->isSpecial() && $shownAs !== self::RIGHT,
                        $held->entryId ?? 0,
                        $episode->now->identified(),
                        $episode->isSpecial(),
                        $path === '' ? [] : $sonarrTitles[$path] ?? self::titlesIn($episode->fileHolds),
                        numberedOther: $held->numberedOther ?? false,
                        byAirDate: ServerEpisode::isNamedByAirDate($path),
                    );
                }
            }
        }
        $rows = array_values($rows);
        $missing = self::notHeld($preview);
        usort($missing, static fn(self $a, self $b): int => strnatcmp($a->code, $b->code));
        foreach ($missing as $row) {
            $rows = self::placed($rows, $row);
        }

        return $rows;
    }

    /**
     * A row for each file on disk the server holds no episode of, marked Missing, with Sonarr's title
     * of each episode the file holds.
     *
     * @return list<self>
     */
    private static function notHeld(OrderPreview $preview): array
    {
        $rows = [];
        foreach ($preview->plan->notHeldFiles ?? [] as $path => $held) {
            $path = (string) $path;
            $first = $held[0] ?? null;
            $rows[] = new self(
                ServerEpisode::codeInFileName($path),
                EpisodeMatchRun::titleText(basename(str_replace('\\', '/', $path))),
                $first?->sonarrName,
                self::NO_EPISODE,
                self::MISSING,
                '',
                entryId: $first->entryId ?? 0,
                identified: false,
                sonarrTitles: self::titlesIn($held),
                onServer: false,
                numberedOther: $first->numberedOther ?? false,
            );
        }

        return $rows;
    }

    /**
     * The rows with `$missing` after the last row of the same episode number or an earlier one, or
     * at the end where its file name gives no number.
     *
     * @param list<self> $rows
     * @return list<self>
     */
    private static function placed(array $rows, self $missing): array
    {
        $at = count($rows);
        if ($missing->code !== '') {
            $at = 0;
            foreach ($rows as $index => $row) {
                $at = $row->code !== '' && strnatcmp($row->code, $missing->code) <= 0 ? $index + 1 : $at;
            }
        }
        array_splice($rows, $at, 0, [$missing]);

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
     * Whether the file's own name gives other episode titles than Sonarr's or numbers another episode
     * than the one Sonarr has it on, so its name is out of date and Rename in Sonarr puts it right, by
     * the rule Rename in Sonarr and the card's warning count such a file by,
     * {@see \App\MetadataProvider\EpisodeMap\FileNamedOtherwise}.
     */
    public function sonarrDiffers(): bool
    {
        return $this->sonarr !== null && ($this->numberedOther || EpisodeTitleAgreement::differs($this->fileTitle, $this->titlesOfSonarr()));
    }

    /** @return list<string> Sonarr's titles of the file's episodes, or its one title where no other is known. */
    private function titlesOfSonarr(): array
    {
        return $this->sonarrTitles !== [] ? $this->sonarrTitles : [(string) $this->sonarr];
    }

    /**
     * @param list<HeldEpisode> $held
     * @return list<string> Sonarr's title of each of these episodes of one file, a file Sonarr has no record of giving none.
     */
    private static function titlesIn(array $held): array
    {
        return array_values(array_filter(array_map(static fn(HeldEpisode $episode): ?string => $episode->sonarrName, $held), is_string(...)));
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
            foreach ($preview->episodesOf($show) as $item) {
                foreach ($item->asFiles() as $episode) {
                    $path = $episode->now->paths[0] ?? '';
                    $entry = $episode->held->entryId ?? 0;
                    if ($path === '' || $episode->held?->sonarrName === null || isset($seen[$path][$entry])) {
                        continue;
                    }
                    $seen[$path][$entry] = true;
                    $titles[$path][] = $episode->held->sonarrName;
                }
            }
        }

        return $titles;
    }

    /**
     * The dialog's title, which is true in every state the dialog opens in. While the list holds
     * files it says what they are: the files the server shows as the wrong episode or as none, such
     * as Files Plex Shows Wrong, the files whose episode Tabularr cannot check there, or both,
     * because a file that is not known is not one the server is known to show wrong. Where every
     * file listed is one the server holds no episode of or lists at a path that is no longer on disk,
     * it says Files Missing in Plex, or, where the server holds an episode of every file on disk,
     * Plex Lists Files That Are Not on Disk. With no file listed it says what the body says: that the
     * server shows every file right, such as Plex Shows Every File Right, and where the read failed
     * only What Plex Shows, because nothing is known then. A file on disk the server holds no episode
     * of is always listed, so no title with an empty list speaks of one.
     *
     * @param list<self> $rows The files with a problem, {@see listOf()}.
     */
    public static function title(array $rows, string $typeLabel, ?OrderPreview $preview = null): string
    {
        if ($rows === [] && $preview !== null) {
            return $preview->problem !== '' || $preview->plan === null ? 'What ' . $typeLabel . ' Shows' : $typeLabel . ' Shows Every File Right';
        }
        $wrong = array_any($rows, static fn(self $row): bool => $row->shownAs !== self::NOT_KNOWN);
        $notKnown = array_any($rows, static fn(self $row): bool => $row->shownAs === self::NOT_KNOWN);
        $notOnDisk = $rows !== [] && array_all($rows, static fn(self $row): bool => $row->shownAs === self::NOT_ON_DISK);
        $missing = $rows !== [] && array_all($rows, static fn(self $row): bool => $row->shownAs === self::NOT_ON_DISK || !$row->onServer);

        return match (true) {
            $notOnDisk          => $typeLabel . ' Lists Files That Are Not on Disk',
            $missing            => 'Files Missing in ' . $typeLabel,
            $wrong && $notKnown => 'Files ' . $typeLabel . ' Shows Wrong or Tabularr Cannot Check',
            $notKnown           => 'Files Tabularr Cannot Check in ' . $typeLabel,
            default             => 'Files ' . $typeLabel . ' Shows Wrong',
        };
    }

    /**
     * The sentence under the list that says what to do where the server's own list of the series is
     * out of date: it lists files at paths that are no longer on disk, such as their old file names
     * after Rename in Sonarr, holds no episode of files on disk, or both, and a scan of its library
     * in the server finds them. '' where the list holds neither.
     *
     * @param list<self> $rows The files with a problem, {@see listOf()}.
     * @param string $server The name of the server's connection, such as Lab Jellyfin.
     */
    public static function scanText(array $rows, string $server): string
    {
        $gone = count(array_filter($rows, static fn(self $row): bool => $row->shownAs === self::NOT_ON_DISK));
        $absent = count(array_filter($rows, static fn(self $row): bool => !$row->onServer));
        $parts = array_values(array_filter([
            $gone === 0 ? '' : 'lists ' . ($gone === 1 ? '1 file at a path that is' : CountFormatter::format($gone) . ' files at paths that are') . ' no longer on disk',
            $absent === 0 ? '' : 'holds no episode of ' . CountFormatter::withNoun($absent, 'file', 'files') . ' on disk',
        ], static fn(string $part): bool => $part !== ''));

        return $parts === [] ? '' : $server . ' ' . implode(', and ', $parts) . '. Scan the library in ' . $server . '.';
    }

    /**
     * The files the sentence under the list speaks of, which are the ones the server shows as the
     * wrong episode or as none: "these files" where the list holds no other, else the files by
     * their mark, such as "the files marked Wrong episode or Missing", because the sentence was
     * worked out for them and says nothing of a file that is not known, a file the server holds no
     * episode of, or a file at a path that is no longer on disk, which no order puts right. A file
     * the server holds no episode of is marked Missing too, so where the list holds one, the files
     * the server shows as no episode are named as the files it has not matched, such as "the files
     * Plex has not matched", which its column says of them, and never by the mark they share. ''
     * where the list holds none of them, so no sentence stands under it.
     *
     * @param list<self> $rows
     * @param string $typeLabel The type of the server, such as Plex.
     */
    public static function shownWrongFiles(array $rows, string $typeLabel = ''): string
    {
        $others = array_map(static fn(self $row): string => $row->shownAs, array_filter($rows, static fn(self $row): bool => !$row->isShownWrong()));
        if ($others === [] && $rows !== []) {
            return 'these files';
        }
        $marks = array_values(array_unique(array_map(static fn(self $row): string => $row->shownAs, array_filter($rows, static fn(self $row): bool => $row->isShownWrong()))));
        $shared = array_values(array_intersect($marks, $others));
        $named = array_values(array_diff($marks, $shared));
        $parts = $named === [] ? [] : ['the files marked ' . implode(' or ', $named)];
        if (in_array(self::MISSING, $shared, true) && $typeLabel !== '') {
            $parts[] = 'the files ' . $typeLabel . ' has not matched';
        }

        return implode(' and ', $parts);
    }

    /**
     * Whether one of the files {@see shownWrongFiles()} names is named by its air date. The server finds the
     * episode of such a file by that date, so an order with every file at its own number need not put it
     * right, as of two episodes of one day.
     *
     * @param list<self> $rows
     */
    public static function namesAFileByItsAirDate(array $rows): bool
    {
        return array_any($rows, static fn(self $row): bool => $row->byAirDate && $row->isShownWrong());
    }

    /** Whether the server holds the file and shows it as another episode than its own, or as none. */
    private function isShownWrong(): bool
    {
        return $this->onServer && $this->shownAs !== self::RIGHT && $this->shownAs !== self::NOT_KNOWN && $this->shownAs !== self::NOT_ON_DISK;
    }

    /**
     * What the Shown As column says of a file, with why a Not known file is not known. A special
     * the server shows wrong is marked so too, though the cell does not count it. A file the server
     * lists at a path that is no longer on disk is Not on disk, whatever the server shows for it.
     *
     * @return array{string, string}
     */
    private static function shownAs(PlannedEpisode $episode): array
    {
        $why = match (true) {
            // The server gives no ID to compare, whatever Tabularr knows of the file.
            $episode->now->tellsNothing() => '',
            $episode->held !== null     => $episode->held->whyNotKnown($episode->now->ids, $episode->now->title),
            $episode->fileHolds !== [] => HeldEpisode::SEVERAL,
            default                    => HeldEpisode::TO_CHECK,
        };

        return match (true) {
            !$episode->onDisk => [self::NOT_ON_DISK, ''],
            $episode->shownNow === ShownAs::Another => ['Wrong episode', ''],
            $episode->shownNow === ShownAs::Unmatched => [self::MISSING, ''],
            $why !== null => [self::NOT_KNOWN, $why],
            $episode->shownNow === ShownAs::Unknown => [self::NOT_KNOWN, $episode->held->unproved ?? ''],
            default => [self::RIGHT, ''],
        };
    }
}
