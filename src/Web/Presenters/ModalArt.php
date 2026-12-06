<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\Cast;

/**
 * The header of a dialog about one title, drawn on the title's cached artwork.
 *
 * The dialog's name, help, and close run along the top, with the poster, the name and a line of
 * facts below. It stays a `.modal-header`, so the drag and help hooks still find it. A title
 * with no artwork has no art, and its dialog keeps the plain header. A title with artwork
 * tries its fanart, banner, and poster in turn and ends on the bundled placeholder, as the
 * media panel's bands do, so a header whose every picture fails to load still shows a picture.
 */
final readonly class ModalArt
{
    /** The artwork kinds a backdrop is taken from, in the order tried. */
    private const array BACKDROP_KINDS = ['fanart', 'banner', 'poster'];

    /** @param list<string> $meta The parts of the line under the name, the year first. */
    private function __construct(
        public string $name,
        public array $meta,
        public string $poster,
        public string $backdrop,
        public TitleBackdrop $backdrops,
    ) {}

    /**
     * The art of one title, or null when no artwork kind has a URL.
     *
     * @param array<string, mixed> $artwork The row of {@see \App\Web\Services\MediaTableService::fetchTitleArtwork()}.
     * @param list<string> $facts What follows the year on the line under the name, such as a connection's name.
     */
    public static function fromArtwork(array $artwork, string $name, array $facts): ?self
    {
        $images = [];
        foreach (self::BACKDROP_KINDS as $kind) {
            $images[] = ['url' => trim(Cast::toString($artwork[$kind] ?? '')), 'look' => TitleBackdrop::LOOK_ART];
        }
        $backdrops = TitleBackdrop::ofImages($images);
        if (!$backdrops->hasArtwork()) {
            return null;
        }
        $year = Cast::toString($artwork['release_year'] ?? '');
        $meta = array_values(array_filter([$year, ...$facts], static fn(string $part): bool => $part !== '' && $part !== '0'));

        return new self($name, $meta, trim(Cast::toString($artwork['poster'] ?? '')), $backdrops->first()['url'], $backdrops);
    }
}
