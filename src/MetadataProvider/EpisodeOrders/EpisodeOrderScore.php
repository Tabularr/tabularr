<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeOrders;

use App\MetadataProvider\EpisodeMap\EpisodeMatch;
use App\MetadataProvider\EpisodeMap\EpisodeMatchState;
use App\MetadataProvider\EpisodeMap\FileEpisode;

/**
 * How a series' files outside the specials fit one order, through the episode map. See
 * docs/METADATA_PROVIDERS.md "How the files fit an order".
 */
final readonly class EpisodeOrderScore
{
    /**
     * @param int $reviewAtNumber The files of `$same` whose match is still a review. The counts a
     *                            merge stores leave them in `$same` and do not keep them apart.
     * @param int $specials The files of `$other` whose episode the order lists only among its
     *                      specials, such as a pilot the provider keeps in season 0.
     */
    public function __construct(
        public int $same,
        public int $other,
        public int $review,
        public int $missing,
        public ?bool $newestFits,
        public int $reviewAtNumber = 0,
        public int $specials = 0,
    ) {}

    /** Whether every file stands at its own number. */
    public function fits(): bool
    {
        return $this->same > 0 && $this->other === 0 && $this->review === 0 && $this->missing === 0;
    }

    /** The files at their own number whose match is decided. */
    public function fitting(): int
    {
        return $this->same - $this->reviewAtNumber;
    }

    /** The files whose match is for a person to judge, at their own number or not. */
    public function toReview(): int
    {
        return $this->review + $this->reviewAtNumber;
    }

    /**
     * @param list<FileEpisode> $files
     * @param array<int, EpisodeMatch> $matches Keyed by entry id.
     */
    public static function of(array $files, array $matches, EpisodeOrderMembers $order): self
    {
        $counts = array_fill_keys(array_column(EpisodeOrderFit::cases(), 'value'), 0);
        $newest = null;
        $newestFits = null;
        $reviewAtNumber = 0;
        $specials = 0;
        $places = $order->places();
        foreach (self::counted($files) as $file) {
            $match = $matches[$file->entryId] ?? null;
            $fit = self::fit($file, $match, $order, $places);
            $counts[$fit->value]++;
            if ($fit === EpisodeOrderFit::Same && $match?->state === EpisodeMatchState::Review) {
                $reviewAtNumber++;
            }
            if ($fit === EpisodeOrderFit::Other && self::inSpecials($match, $places)) {
                $specials++;
            }
            $at = [$file->seasonNumber ?? 0, $file->number];
            if ($newest === null || $at > $newest) {
                $newest = $at;
                $newestFits = $fit === EpisodeOrderFit::Same;
            }
        }

        return new self($counts['same'], $counts['other'], $counts['review'], $counts['missing'], $newestFits, $reviewAtNumber, $specials);
    }

    /**
     * Whether every place of the match's episodes is in season 0 of the order.
     *
     * @param array<string, list<string>> $places
     */
    private static function inSpecials(?EpisodeMatch $match, array $places): bool
    {
        $at = [];
        foreach ($match->providerIds ?? [] as $id) {
            array_push($at, ...$places[$id] ?? []);
        }

        return $at !== [] && array_all($at, static fn(string $place): bool => str_starts_with($place, '0:'));
    }

    /**
     * The files a score counts: those on disk outside the specials, or every entry of a series
     * with no file.
     *
     * @param list<FileEpisode> $files
     * @return list<FileEpisode>
     */
    public static function counted(array $files): array
    {
        $onDisk = array_any($files, static fn(FileEpisode $file): bool => $file->fileName !== '');

        return array_values(array_filter($files, static fn(FileEpisode $file): bool => (!$onDisk || $file->fileName !== '') && ($file->seasonNumber ?? 0) >= 1));
    }

    /**
     * Where one file stands. A match only its number in another order supports is for a person
     * to judge, unless the number is the same here.
     *
     * @param array<string, list<string>> $places
     */
    public static function fit(FileEpisode $file, ?EpisodeMatch $match, EpisodeOrderMembers $order, array $places): EpisodeOrderFit
    {
        $at = [];
        foreach ($match->providerIds ?? [] as $id) {
            array_push($at, ...$places[$id] ?? []);
        }
        if ($match === null || $match->state === EpisodeMatchState::None || $at === []) {
            return EpisodeOrderFit::Missing;
        }
        $decided = $match->state !== EpisodeMatchState::Review;
        $own = $order->placeOf($file);
        if ($own !== null && in_array($own, $at, true) && ($decided || $match->joins())) {
            return EpisodeOrderFit::Same;
        }

        return $decided ? EpisodeOrderFit::Other : EpisodeOrderFit::Review;
    }
}
