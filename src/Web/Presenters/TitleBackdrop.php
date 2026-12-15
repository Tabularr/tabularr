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
 * first, then the wide artwork the setting prefers and the other kind after it, then the poster
 * or the album's cover, drawn blurred, and then the title's poster behind a season's. The library
 * band tries the same wide artwork and poster of one title from its pool. An album tries its
 * artist's fanart first and then the banner whatever the setting says, None included, in its own
 * band and in a music library's. The None setting draws only the placeholder for any other title,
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

        return self::ofTitle($detail, $isAlbum, $preference);
    }

    /**
     * The library band's images for one title of its backdrop pool under the same setting, in the
     * order {@see fromDetail()} tries them. A music library's pool holds albums, so its band draws
     * the artist's fanart whatever the setting says, and an album's cover only blurred.
     *
     * @param array<array-key, mixed> $title the pool entry, with its `banner`, `fanart` and `poster` URLs
     */
    public static function fromLibraryTitle(array $title, bool $isMusicLibrary, string $preference): self
    {
        return self::ofTitle($title, $isMusicLibrary, $preference);
    }

    /**
     * One title's images in the order a band tries them, each read from the key that names its
     * kind, and the placeholder alone where the setting wants no background for the title.
     *
     * @param array<array-key, mixed> $title
     */
    private static function ofTitle(array $title, bool $isAlbum, string $preference): self
    {
        $wide = match (true) {
            $isAlbum, $preference === 'fanart' => ['fanart', 'banner'],
            $preference === 'banner'           => ['banner', 'fanart'],
            default                            => null,
        };
        if ($wide === null) {
            return self::placeholder();
        }
        $images = [];
        foreach ([['still', self::LOOK_ART], [$wide[0], self::LOOK_ART], [$wide[1], self::LOOK_ART], ['poster', self::LOOK_POSTER], ['poster_fallback', self::LOOK_POSTER]] as [$key, $look]) {
            $images[] = ['url' => Cast::toString($title[$key] ?? ''), 'look' => $look];
        }

        return self::ofImages($images);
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
