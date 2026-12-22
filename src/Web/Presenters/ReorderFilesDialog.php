<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\SentenceEnd;
use App\Library\Scanner\MediaPartParser;
use App\MetadataProvider\EpisodeMap\EpisodeMatchRun;
use App\MetadataProvider\EpisodeMap\EpisodeTitleAgreement;
use App\MetadataProvider\EpisodeMap\FileNamedOtherwise;

/**
 * What Reorder Files shows for one series: each file with the episode it is set to, the episodes to
 * set it to, and what pressing its button does.
 *
 * The dialog never chooses for the person: every file starts on the episode it is on now, and a file
 * whose name gives the title of another episode is marked, so the problem shows first. The person
 * then sets the files one by one, or Auto Match by Title sets each to the episode its name gives and
 * leaves blank the files whose names give no one episode's title. While a list is blank, the button
 * stays off.
 *
 * For a series Sonarr manages, Sonarr moves each file to the episode it is set to, as its Manage
 * Episodes does, and then renames the files by its own naming settings, unless Rename Episodes is
 * unchecked there, which keeps every name. For any other series, Tabularr renames each file to the
 * number of the episode it is set to in the order Tabularr numbers the series by. Two files set to
 * one episode are never renamed without a person's answer, so the dialog then asks whether to keep
 * both as parts, join them into one file, or choose again.
 */
final readonly class ReorderFilesDialog
{
    /** A series its media manager manages, whose files it moves and renames. */
    public const string SONARR = 'managed';
    /** A series no media manager manages, whose files Tabularr renames. */
    public const string TABULARR = 'tabularr';

    /** The answer to two files set to one episode that keeps both, named as its parts. */
    public const string PARTS = 'parts';

    /** The answer that names them as parts and joins them into one file. */
    public const string JOIN = 'join';

    /**
     * @param list<ReorderFilesFile> $files
     * @param list<array{key: string, label: string, title?: string, season?: int, number?: int}> $episodes The episodes to set a file to, with each one's title, and the season and episode number of a Sonarr episode.
     * @param bool|null $renames Whether Sonarr renames files, which its Rename Episodes setting decides, null where Sonarr did not answer.
     * @param string $orderLabel The order Tabularr numbers the series by, for a series Sonarr does not manage.
     * @param string $empty Why the dialog lists no file, '' while it lists some.
     */
    public function __construct(
        public string $mode,
        public array $files,
        public array $episodes,
        public ?bool $renames = null,
        public string $orderLabel = '',
        public string $empty = '',
    ) {}

    /** The sentence above the list, which says what the button does. */
    public function intro(): string
    {
        if ($this->mode === self::TABULARR) {
            return 'Set each file to the episode it really is in ' . $this->orderLabel . '. Tabularr then renames each file to the season and episode number of that episode, and its subtitles and other sidecars follow.';
        }

        return match ($this->renames) {
            true  => 'Set each file to the episode it really is. Sonarr then moves each file to that episode and renames it by its own naming settings.',
            false => 'Set each file to the episode it really is. Sonarr then moves each file to that episode. The files keep their names, because Rename Episodes is unchecked in Sonarr\'s Media Management settings.',
            null  => 'Set each file to the episode it really is. Sonarr then moves each file to that episode and renames it by its own naming settings, unless Rename Episodes is unchecked there, which keeps the names.',
        };
    }

    /**
     * Whether the row of this file needs the person, which its warning icon says in place of the
     * arrow: its list is blank, or it is still set to the episode it is on while its name gives
     * another episode title. A file set to another episode shows its arrow, because that is the
     * person's or Auto Match by Title's answer, and a file that has no list, as a file of two
     * episodes, needs no one.
     */
    public function needsPerson(ReorderFilesFile $file): bool
    {
        return $file->hasList() && ($file->chosen === '' || ($file->chosen === $file->now && $this->namedForAnother($file)));
    }

    /**
     * The files whose names give the title of another episode than the one they are on now, which
     * the card's notice counts for a series no media manager manages, by
     * {@see FileNamedOtherwise::namedForAnother()}.
     *
     * @return list<ReorderFilesFile>
     */
    public function namedOtherwise(): array
    {
        return array_values(array_filter($this->files, fn(ReorderFilesFile $file): bool => $file->hasList() && $file->now !== '' && $this->namedForAnother($file)));
    }

    /**
     * Whether the file's name gives neither the title of the episode it is on now nor the title
     * Tabularr gives that episode.
     */
    private function namedForAnother(ReorderFilesFile $file): bool
    {
        return FileNamedOtherwise::namedForAnother($file->fileName, $this->titleOf($file->now), $file->title);
    }

    /**
     * The dialog with each file set to the episode whose title its name gives, and blank where its
     * name gives no one episode's title, which Auto Match by Title does.
     */
    public function autoMatched(): self
    {
        $titles = [];
        foreach ($this->episodes as $episode) {
            $titles[$episode['key']] = $episode['title'] ?? '';
        }
        // A file named with the title Tabularr gives its own episode stays on it.
        $files = array_map(fn(ReorderFilesFile $file): ReorderFilesFile => !$file->hasList() || ($file->now !== '' && !$this->namedForAnother($file)) ? $file : $file->withChoice(EpisodeTitleAgreement::episodeNamed(EpisodeMatchRun::titleText($file->fileName), $titles, $file->now)), $this->files);

        return new self($this->mode, self::followed($files), $this->episodes, $this->renames, $this->orderLabel, $this->empty);
    }

    /** @return list<ReorderFilesFile> The files whose lists are blank, which keep the button off. */
    public function blank(): array
    {
        return array_values(array_filter($this->files, static fn(ReorderFilesFile $file): bool => $file->hasList() && $file->chosen === ''));
    }

    /** Whether no list is blank, so the button can reorder the files. */
    public function ready(): bool
    {
        return $this->blank() === [];
    }

    /** Why the button is off, the sentence beside it while a list is blank, or '' while none is. */
    public function waiting(): string
    {
        $count = count($this->blank());

        return match ($count) {
            0 => '',
            1 => '1 file is set to no episode. Set it to an episode to reorder the files.',
            default => CountFormatter::format($count) . ' files are set to no episode. Set each to an episode to reorder the files.',
        };
    }

    /** @return list<ReorderFilesFile> The files chosen for another episode than the one they are on. */
    public function moving(): array
    {
        return array_values(array_filter($this->files, static fn(ReorderFilesFile $file): bool => $file->moves()));
    }

    /**
     * The files chosen for one episode with another file, by the episode's key, where any file of
     * them moves. Two files the person left on their own episodes are not asked about.
     *
     * @return array<string, list<ReorderFilesFile>>
     */
    public function sharing(): array
    {
        $byEpisode = [];
        foreach ($this->files as $file) {
            if ($file->chosen !== '' && $file->hasList()) {
                $byEpisode[$file->chosen][] = $file;
            }
        }

        return array_filter($byEpisode, static fn(array $files): bool => count($files) > 1 && array_any($files, static fn(ReorderFilesFile $file): bool => $file->moves()));
    }

    /**
     * Why the button is off while no file moves, the sentence under the list as HTML: the files named
     * for other episodes, which the dialog shows first, with Auto Match by Title marked as the name it
     * is, or that there is nothing to reorder.
     */
    public function nothingMovesHtml(): string
    {
        $count = count($this->namedOtherwise());
        $auto = OptionName::html('Auto Match by Title');

        return match ($count) {
            0 => 'Every file is set to the episode it is on now, so there is nothing to reorder.',
            1 => '1 file is named for another episode than the one it is on. Set it to the episode it really is, or use ' . $auto . '.',
            default => CountFormatter::format($count) . ' files are named for other episodes than the ones they are on. Set each to the episode it really is, or use ' . $auto . '.',
        };
    }

    /** The button's words, such as "Reorder 2 Files", or '' when no file moves. */
    public function buttonLabel(): string
    {
        $count = count($this->moving());

        return $count === 0 ? '' : 'Reorder ' . CountFormatter::withNoun($count, 'File', 'Files');
    }

    /** The title of the episode with this key, '' where the list does not hold it or it has none. */
    public function titleOf(string $key): string
    {
        foreach ($this->episodes as $episode) {
            if ($episode['key'] === $key) {
                return $episode['title'] ?? '';
            }
        }

        return '';
    }

    /**
     * The code and the title of the episode with this key, such as "S01E02" and "The Quicksand
     * Girlfriend", which the Current column shows apart.
     *
     * @return array{code: string, title: string}
     */
    public function episodeParts(string $key): array
    {
        $parts = explode(' ', $this->episodeLabel($key), 2);

        return ['code' => $parts[0], 'title' => $parts[1] ?? ''];
    }

    /**
     * Why the row of this file needs the person, the tooltip of its warning icon, or '' where it does
     * not.
     */
    public function needsPersonWhy(ReorderFilesFile $file): string
    {
        return match (true) {
            !$this->needsPerson($file) => '',
            $file->chosen === '' => 'This file is set to no episode yet. Set it to the episode it really is.',
            default => 'The episode title in the file name is not the title of the episode this file is on.',
        };
    }

    /** Why a file has no list, the line in place of it: it stays where it is, or it moves with the file above. */
    public static function staysLine(ReorderFilesFile $file): string
    {
        if ($file->fixed === '' && $file->follows !== 0) {
            return 'It moves with the file above, because Tabularr keeps the files of one episode together.';
        }

        return match ($file->fixed) {
            ReorderFilesFile::ON_NO_EPISODE => 'It stays where it is, because Sonarr has it on no episode.',
            ReorderFilesFile::NOT_MANAGED => 'It stays where it is, because Sonarr does not manage it.',
            default => 'It stays where it is, because it is on more than one episode.',
        };
    }

    /**
     * The episode a file is on now, as the Current column shows it: its code and its title, "No
     * episode" for a file Sonarr has on none, the codes of a file on several, or nothing where
     * Tabularr is not sure of it.
     *
     * @return array{code: string, title: string}
     */
    public function currentOf(ReorderFilesFile $file): array
    {
        return match (true) {
            $file->fixed === ReorderFilesFile::ON_NO_EPISODE => ['code' => '', 'title' => 'No episode'],
            $file->now !== '' => $this->episodeParts($file->now),
            $file->fixed !== '' && $file->fixed !== ReorderFilesFile::NOT_MANAGED => ['code' => $file->fixed, 'title' => ''],
            default => ['code' => '', 'title' => ''],
        };
    }

    /**
     * A file name split around the episode title it gives, so the dialog can show that title in bold:
     * the text before it, the title, and the text after it. A name that gives no title, or whose title
     * does not stand in it as written, is all in the first part.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function nameParts(string $fileName): array
    {
        $title = EpisodeMatchRun::titleText($fileName);
        $at = $title === '' ? false : strrpos($fileName, $title);
        // A part's title is read with its part ending after the release group, as "Diabolic - part2" of "Diabolic -ECI - part2", so the title alone is bold.
        if ($at === false && MediaPartParser::partEnding($title) !== '') {
            $title = rtrim(substr($title, 0, strlen($title) - strlen(MediaPartParser::partEnding($title))));
            $at = $title === '' ? false : strrpos($fileName, $title);
        }

        return $at === false ? [$fileName, '', ''] : [substr($fileName, 0, $at), $title, substr($fileName, $at + strlen($title))];
    }

    /** The label of the episode with this key, or the key itself where the list does not hold it. */
    public function episodeLabel(string $key): string
    {
        foreach ($this->episodes as $episode) {
            if ($episode['key'] === $key) {
                return $episode['label'];
            }
        }

        return $key;
    }

    /**
     * The sentence of a question about files set to one episode, which names the episode and ends in
     * a colon before the files, or in the mark the episode title ends in, such as "Has Just Begun!".
     */
    public function sharingSentence(string $key, int $count): string
    {
        return SentenceEnd::withMark(($count === 2 ? 'Two files are' : CountFormatter::format($count) . ' files are') . ' set to ' . $this->episodeLabel($key), ':');
    }

    /** The line in the row of each file set to one episode with another file, with one mark after a title that ends in one. */
    public function sharingLine(string $key, int $count): string
    {
        return SentenceEnd::of(($count === 2 ? 'Two files are' : CountFormatter::format($count) . ' files are') . ' set to ' . $this->episodeLabel($key));
    }

    /** What keeping the files as parts does, the tooltip of Keep as Parts. */
    public function partsTip(): string
    {
        return $this->mode === self::SONARR
            ? 'Names them part1 and part2. Sonarr manages one, and Plex shows both as one episode.'
            : 'Names them part1 and part2, and Plex shows both as one episode.';
    }

    /** What a dialog that drew files other than these says, and why nothing was reordered. */
    public const string CHANGED = 'The files of this series changed since the dialog showed them, so nothing was reordered. The dialog now shows where each file is. Check the files, then press the button again.';

    /**
     * What the dialog shows of each file, by its id: the episode it is on now and the line it
     * stands under in place of a list. The dialog sends it back with every change, so a press can
     * tell whether the files changed since, by a scan, a Sonarr refresh, or another tab.
     *
     * @return array<int, string>
     */
    public function seen(): array
    {
        $seen = [];
        foreach ($this->files as $file) {
            $seen[$file->id] = $file->now . '|' . $file->fixed . '|' . $file->follows;
        }

        return $seen;
    }

    /**
     * Whether the files differ from what a dialog showed, {@see seen()}: a file it did not list, a
     * file it listed that is gone, or one on another episode now. None is sent before the dialog
     * first shows, so that is no change.
     *
     * @param array<int, string> $seen
     */
    public function changedSince(array $seen): bool
    {
        if ($seen === []) {
            return false;
        }
        $now = $this->seen();
        ksort($now);
        ksort($seen);

        return $now !== $seen;
    }

    /**
     * The choices of the files that are where the dialog showed them, so a redraw after the files
     * changed keeps what the person set for them and puts every other file on the episode it is on.
     *
     * @param array<int, string> $chosen
     * @param array<int, string> $seen
     * @return array<int, string>
     */
    public function choicesStillMeant(array $chosen, array $seen): array
    {
        $now = $this->seen();

        return array_filter($chosen, static fn(string $choice, int $id): bool => isset($now[$id], $seen[$id]) && $now[$id] === $seen[$id], ARRAY_FILTER_USE_BOTH);
    }

    /**
     * The dialog with every file on the episode it is on now but for these choices, by the file's id.
     *
     * @param array<int, string> $chosen
     */
    public function withOnlyChoices(array $chosen): self
    {
        $files = array_map(static fn(ReorderFilesFile $file): ReorderFilesFile => $file->withChoice($file->now), $this->files);

        return (new self($this->mode, $files, $this->episodes, $this->renames, $this->orderLabel, $this->empty))->withChoices($chosen);
    }

    /**
     * The dialog with these choices, by the file's id, which the dialog sends back with each change.
     *
     * @param array<int, string> $chosen
     */
    public function withChoices(array $chosen): self
    {
        $files = array_map(static fn(ReorderFilesFile $file): ReorderFilesFile => isset($chosen[$file->id]) && $file->hasList() ? $file->withChoice($chosen[$file->id]) : $file, $this->files);

        return new self($this->mode, self::followed($files), $this->episodes, $this->renames, $this->orderLabel, $this->empty);
    }

    /**
     * The files with each file that moves with another set to the episode that one is set to, so it
     * counts as moving with it and its arrow shows.
     *
     * @param list<ReorderFilesFile> $files
     * @return list<ReorderFilesFile>
     */
    private static function followed(array $files): array
    {
        $chosen = [];
        foreach ($files as $file) {
            $chosen[$file->id] = $file->chosen;
        }

        return array_map(static fn(ReorderFilesFile $file): ReorderFilesFile => $file->follows !== 0 && $file->fixed === '' ? $file->withChoice($chosen[$file->follows] ?? $file->now) : $file, $files);
    }
}
