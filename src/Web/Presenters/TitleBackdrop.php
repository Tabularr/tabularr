<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\MediaKind;
use App\Core\Utils\Cast;
use App\Web\Templating\AssetVersionStamp;

/**
 * The images behind a header band of the media panel, in the order the browser tries them.
 *
 * Each image that fails to load hands over to the next, and every list ends on the bundled
 * placeholder, so a band always ends on an image that loads, whichever source lacks one and
 * whatever the setting says. The detail band of a title or a file tries an episode's still
 * first, then the wide artwork the setting prefers and the other kind after it, then the poster,
 * drawn blurred, and then the title's poster behind a season's. The library band tries the same
 * wide artwork and poster of one title from its pool, and a music library's band tries the
 * album's cover, drawn sharp, or blurred where the library has no wide artwork. An album draws its artist's fanart first whatever the setting
 * says, None included, and the None setting draws only the placeholder for any other title,
 * because a band with no background shows the placeholder. The selection band and the shelf's
 * peek card draw the placeholder through this class too, so it is the one owner of its path.
 */
final readonly class TitleBackdrop
{
    /** The bundled image a band with no artwork shows. See docs/STYLE_GUIDELINES.md "Title header placeholder". */
    public const string PLACEHOLDER = '/assets/img/title-header-placeholder.jpg';

    /** An image drawn as it is. */
    public const string LOOK_ART = 'art';

    /** A poster or an album cover blurred into a wash of its colors. */
    public const string LOOK_POSTER = 'poster';

    /** The bundled placeholder. */
    public const string LOOK_PLACEHOLDER = 'placeholder';

    /** @param non-empty-list<array{url: string, look: string}> $candidates */
    private function __construct(public array $candidates) {}

    /**
     * The images for one detail payload under the `ui.show_banner_in_detail` setting.
     *
     * @param array<string, mixed> $detail
     */
    public static function fromDetail(array $detail, string $preference): self
    {
        $isAlbum = MediaKind::fromTitleKind(Cast::toString($detail['kind'] ?? '')) === MediaKind::Music;
        if (!$isAlbum && $preference !== 'banner' && $preference !== 'fanart') {
            return self::placeholder();
        }
        $url = static fn(string $key): string => trim(Cast::toString($detail[$key] ?? ''));
        $wide = $isAlbum || $preference === 'fanart' ? ['fanart', 'banner'] : ['banner', 'fanart'];

        $images = [];
        foreach ([['still', self::LOOK_ART], [$wide[0], self::LOOK_ART], [$wide[1], self::LOOK_ART], ['poster', self::LOOK_POSTER], ['poster_fallback', self::LOOK_POSTER]] as [$key, $look]) {
            $images[] = ['url' => $url($key), 'look' => $look];
        }

        return self::ofImages($images);
    }

    /**
     * The library band's images for one title of its backdrop pool under the same setting. A
     * music library draws the album's cover whatever the setting says, because the cover is the
     * album's own picture. An album with no wide image reaches the pool only where no title has
     * one, and its cover is drawn blurred, as a poster that stands in for wide artwork is.
     *
     * @param array<array-key, mixed> $title the pool entry, with its `banner`, `fanart` and `poster` URLs
     */
    public static function fromLibraryTitle(array $title, bool $isMusicLibrary, string $preference): self
    {
        $url = static fn(string $key): string => trim(Cast::toString($title[$key] ?? ''));
        if ($isMusicLibrary) {
            return self::ofImages([['url' => $url('poster'), 'look' => $url('fanart') === '' && $url('banner') === '' ? self::LOOK_POSTER : self::LOOK_ART]]);
        }
        $wide = match ($preference) {
            'fanart' => ['fanart', 'banner'],
            'banner' => ['banner', 'fanart'],
            default => null,
        };
        if ($wide === null) {
            return self::placeholder();
        }

        return self::ofImages([
            ['url' => $url($wide[0]), 'look' => self::LOOK_ART],
            ['url' => $url($wide[1]), 'look' => self::LOOK_ART],
            ['url' => $url('poster'), 'look' => self::LOOK_POSTER],
        ]);
    }

    /** The placeholder alone, for a band that has no artwork of its own, such as the selection band. */
    public static function placeholder(): self
    {
        return new self([['url' => self::PLACEHOLDER, 'look' => self::LOOK_PLACEHOLDER]]);
    }

    /**
     * The given images in order with the placeholder after them, leaving out every empty URL
     * and every URL already listed, so the browser tries each image once.
     *
     * @param list<array{url: string, look: string}> $images
     */
    public static function ofImages(array $images): self
    {
        $seen = [];
        $kept = [];
        foreach ($images as $image) {
            $url = trim($image['url']);
            if ($url === '' || $url === self::PLACEHOLDER || isset($seen[$url])) {
                continue;
            }
            $seen[$url] = true;
            $kept[] = ['url' => $url, 'look' => $image['look']];
        }
        $kept[] = ['url' => self::PLACEHOLDER, 'look' => self::LOOK_PLACEHOLDER];

        return new self($kept);
    }

    /** Whether the band starts on a picture of the title rather than on the placeholder. */
    public function hasArtwork(): bool
    {
        return $this->candidates[0]['look'] !== self::LOOK_PLACEHOLDER;
    }

    /**
     * The images with the placeholder's URL carrying its file's stamp, so a replaced file
     * reaches every browser, while every other image keeps its own URL.
     *
     * @return non-empty-list<array{url: string, look: string}>
     */
    public function stamped(AssetVersionStamp $stamp): array
    {
        return array_map(
            static fn(array $image): array => $image['look'] === self::LOOK_PLACEHOLDER ? ['url' => $stamp->url($image['url']), 'look' => $image['look']] : $image,
            $this->candidates,
        );
    }

    /**
     * The image drawn first.
     *
     * @return array{url: string, look: string}
     */
    public function first(): array
    {
        return $this->candidates[0];
    }

    /** @return list<array{url: string, look: string}> The images tried after the first, in order. */
    public function rest(): array
    {
        return array_slice($this->candidates, 1);
    }
}
