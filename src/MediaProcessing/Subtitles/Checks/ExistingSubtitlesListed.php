<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * What List Existing Subtitles did with one library, or with every library when All Libraries
 * was chosen: the subtitles it listed, and the subtitles the New Subtitles settings left out, by
 * why. A subtitle the page held already is in neither.
 *
 * A listed subtitle file is an external subtitle and a listed track is an embedded one. The ones
 * left out are counted by why: in another language, naming no language, or a track inside a
 * video while List Embedded Subtitles is off.
 */
final readonly class ExistingSubtitlesListed
{
    /**
     * @param string $libraryName  The library's name, which is '' when every library was listed.
     * @param bool   $everyLibrary Whether every library was listed, which the line names as all libraries.
     */
    public function __construct(
        public string $libraryName,
        public int $listedFiles,
        public int $listedTracks,
        public int $leftOutLanguage,
        public int $leftOutNoLanguage,
        public int $leftOutTracks,
        public bool $everyLibrary = false,
    ) {}

    /**
     * What All Libraries did, which adds up what each library listed and left out.
     *
     * @param list<self> $libraries
     */
    public static function ofEveryLibrary(array $libraries): self
    {
        $sum = static fn(callable $count): int => array_sum(array_map($count, $libraries));

        return new self(
            '',
            $sum(static fn(self $one): int => $one->listedFiles),
            $sum(static fn(self $one): int => $one->listedTracks),
            $sum(static fn(self $one): int => $one->leftOutLanguage),
            $sum(static fn(self $one): int => $one->leftOutNoLanguage),
            $sum(static fn(self $one): int => $one->leftOutTracks),
            everyLibrary: true,
        );
    }

    public function listed(): int
    {
        return $this->listedFiles + $this->listedTracks;
    }

    public function leftOut(): int
    {
        return $this->leftOutLanguage + $this->leftOutNoLanguage + $this->leftOutTracks;
    }

    /**
     * The line under the List Existing Subtitles button, such as "40 external subtitles of Chinese
     * Shows are listed on the New Subtitles page. 51,806 embedded subtitles were left out." Each
     * kind of subtitle left out is named by why, so that the line needs no reason after it.
     */
    public function sentence(): string
    {
        $library = $this->everyLibrary ? 'all libraries' : $this->libraryName;
        $first = $this->listed() === 0
            ? sprintf('No new subtitle of %s is listed, because the New Subtitles page lists every one of them already or the settings above leave them out.', $library)
            : sprintf('%s of %s %s listed on the New Subtitles page.', $this->listedWords(), $library, $this->listed() === 1 ? 'is' : 'are');
        $leftOut = $this->leftOutWords();
        if ($leftOut === []) {
            return $first;
        }

        return $first . ' ' . self::joined($leftOut) . ($this->leftOut() === 1 ? ' was' : ' were') . ' left out.';
    }

    /** The subtitles listed, such as "40 external subtitles" or "1,284 external and 12 embedded subtitles". */
    private function listedWords(): string
    {
        if ($this->listedFiles > 0 && $this->listedTracks > 0) {
            return number_format($this->listedFiles) . ' external and ' . number_format($this->listedTracks) . ' embedded subtitles';
        }

        return $this->listedFiles > 0
            ? self::counted($this->listedFiles, 'external subtitle', 'external subtitles')
            : self::counted($this->listedTracks, 'embedded subtitle', 'embedded subtitles');
    }

    /**
     * Each kind of subtitle left out, named by why it was left out.
     *
     * @return list<string>
     */
    private function leftOutWords(): array
    {
        $words = [];
        if ($this->leftOutLanguage > 0) {
            $words[] = self::counted($this->leftOutLanguage, 'subtitle in another language', 'subtitles in other languages');
        }
        if ($this->leftOutNoLanguage > 0) {
            $words[] = self::counted($this->leftOutNoLanguage, 'subtitle that names no language', 'subtitles that name no language');
        }
        if ($this->leftOutTracks > 0) {
            $words[] = self::counted($this->leftOutTracks, 'embedded subtitle', 'embedded subtitles');
        }

        return $words;
    }

    private static function counted(int $count, string $one, string $many): string
    {
        return number_format($count) . ' ' . ($count === 1 ? $one : $many);
    }

    /** @param list<string> $words */
    private static function joined(array $words): string
    {
        $last = array_pop($words) ?? '';

        return match (count($words)) {
            0 => $last,
            1 => $words[0] . ' and ' . $last,
            default => implode(', ', $words) . ', and ' . $last,
        };
    }
}
