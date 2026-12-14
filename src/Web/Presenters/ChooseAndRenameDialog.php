<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;

/**
 * What Choose Episodes and Rename shows for one series: each file with the episode chosen for it, the
 * episodes to choose from, and what pressing its button does.
 *
 * For a series Sonarr manages, Sonarr moves each file to the episode chosen for it, as its Manage
 * Episodes does, and then renames the files by its own naming settings, unless Rename Episodes is
 * unchecked there, which keeps every name. For any other series, Tabularr renames each file to the
 * number of the episode chosen for it in the order Tabularr numbers the series by. Two files chosen
 * for one episode are never renamed without a person's answer, so the dialog then asks whether to
 * keep both as parts, join them into one file, or choose again.
 */
final readonly class ChooseAndRenameDialog
{
    /** A series its media manager manages, whose files it moves and renames. */
    public const string SONARR = 'managed';
    /** A series no media manager manages, whose files Tabularr renames. */
    public const string TABULARR = 'tabularr';

    /** The answer to two files chosen for one episode that keeps both, named as its parts. */
    public const string PARTS = 'parts';

    /** The answer that names them as parts and joins them into one file. */
    public const string JOIN = 'join';

    /** The dialog's title, which names both of its steps for files Sonarr manages and for others. */
    public const string TITLE = 'Choose Episodes and Rename';

    /**
     * @param list<ChooseAndRenameFile> $files
     * @param list<array{key: string, label: string, season?: int, number?: int}> $episodes The episodes to choose from, with the season and episode number of a Sonarr episode.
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
            return 'Choose the episode each file holds in ' . $this->orderLabel . '. Tabularr then renames each file to the season and episode number of that episode, and its subtitles and other sidecars follow.';
        }

        return match ($this->renames) {
            true  => 'Choose the episode each file holds. Sonarr then moves each file to that episode and renames it by its own naming settings.',
            false => 'Choose the episode each file holds. Sonarr then moves each file to that episode. The files keep their names, because Rename Episodes is unchecked in Sonarr\'s Media Management settings.',
            null  => 'Choose the episode each file holds. Sonarr then moves each file to that episode and renames it by its own naming settings, unless Rename Episodes is unchecked there, which keeps the names.',
        };
    }

    /** @return list<ChooseAndRenameFile> The files chosen for another episode than the one they are on. */
    public function moving(): array
    {
        return array_values(array_filter($this->files, static fn(ChooseAndRenameFile $file): bool => $file->moves()));
    }

    /**
     * The files chosen for one episode with another file, by the episode's key, where any file of
     * them moves. Two files the person left on their own episodes are not asked about.
     *
     * @return array<string, list<ChooseAndRenameFile>>
     */
    public function sharing(): array
    {
        $byEpisode = [];
        foreach ($this->files as $file) {
            if ($file->chosen !== '' && $file->fixed === '') {
                $byEpisode[$file->chosen][] = $file;
            }
        }

        return array_filter($byEpisode, static fn(array $files): bool => count($files) > 1 && array_any($files, static fn(ChooseAndRenameFile $file): bool => $file->moves()));
    }

    /** The button's words, such as "Move and Rename 2 Files", or '' when no file moves. */
    public function buttonLabel(): string
    {
        $count = count($this->moving());
        if ($count === 0) {
            return '';
        }
        $files = CountFormatter::withNoun($count, 'File', 'Files');

        return match (true) {
            $this->mode === self::TABULARR => 'Rename ' . $files,
            $this->renames === false       => 'Move ' . $files . ' in Sonarr',
            default                        => 'Move and Rename ' . $files,
        };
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

    /** The sentence of a question about files chosen for one episode, which names the episode. */
    public function sharingSentence(string $key, int $count): string
    {
        return ($count === 2 ? 'Two files are' : CountFormatter::format($count) . ' files are') . ' chosen for ' . $this->episodeLabel($key) . ':';
    }

    /** What keeping the files as parts does, the tooltip of Keep as Parts. */
    public function partsTip(): string
    {
        return $this->mode === self::SONARR
            ? 'Names them part1 and part2. Sonarr manages one, and Plex shows both as one episode.'
            : 'Names them part1 and part2, and Plex shows both as one episode.';
    }

    /**
     * The dialog with these choices, by the file's id, which the dialog sends back with each change.
     *
     * @param array<int, string> $chosen
     */
    public function withChoices(array $chosen): self
    {
        $files = array_map(static fn(ChooseAndRenameFile $file): ChooseAndRenameFile => isset($chosen[$file->id]) ? $file->withChoice($chosen[$file->id]) : $file, $this->files);

        return new self($this->mode, $files, $this->episodes, $this->renames, $this->orderLabel, $this->empty);
    }
}
