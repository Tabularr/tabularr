<?php

declare(strict_types=1);

namespace Tests\Support\Notifications;

use App\ImageCache\CoverImage;
use App\Notifications\NotificationPosters;

/** Posters for the sender tests: one image for every title, or none, and the ids it was asked for. */
final class FixedPosters implements NotificationPosters
{
    /** @var list<int> */
    public array $asked = [];

    /** @var list<(\Closure(): bool)|null> The budget check each ask was given. */
    public array $budgets = [];

    public function __construct(private readonly ?CoverImage $image = null) {}

    public function poster(int $titleId, ?\Closure $outOfTime = null): ?CoverImage
    {
        $this->asked[] = $titleId;
        $this->budgets[] = $outOfTime;

        return $this->image;
    }

    /**
     * A real JPEG of `$width` by `$height` pixels, written by GD, padded to at least `$bytes`
     * with comment segments, which every decoder skips.
     *
     * @param positive-int $width
     * @param positive-int $height
     */
    public static function jpeg(int $width, int $height, int $bytes = 0): CoverImage
    {
        $image = imagecreatetruecolor($width, $height);
        $stream = fopen('php://memory', 'w+b');
        $jpeg = '';
        if ($image !== false && $stream !== false) {
            for ($y = 0; $y < $height; $y += 4) {
                imagefilledrectangle($image, 0, $y, $width - 1, $y + 3, (int) imagecolorallocate($image, ($y * 7) % 256, ($y * 13) % 256, ($y * 3) % 256));
            }
            imagejpeg($image, $stream, 90);
            rewind($stream);
            $jpeg = (string) stream_get_contents($stream);
            fclose($stream);
        }
        $pad = max(0, $bytes - strlen($jpeg));
        while ($pad > 0) {
            $chunk = min($pad, 65000);
            $jpeg = substr($jpeg, 0, 2) . "\xFF\xFE" . pack('n', $chunk + 2) . str_repeat('x', $chunk) . substr($jpeg, 2);
            $pad -= $chunk + 4;
        }

        return new CoverImage($jpeg, 'image/jpeg');
    }

    /** A 1 by 1 PNG padded to at least `$bytes` with a text chunk, which needs no GD to build. */
    public static function png(int $bytes = 0): CoverImage
    {
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=', true);
        $pad = $bytes - strlen($png);
        if ($pad > 0) {
            $data = 'Comment' . "\0" . str_repeat('x', $pad);
            $chunk = pack('N', strlen($data)) . 'tEXt' . $data . pack('N', crc32('tEXt' . $data));
            // After the 8-byte signature and the 25-byte IHDR chunk.
            $png = substr($png, 0, 33) . $chunk . substr($png, 33);
        }

        return new CoverImage($png, 'image/png');
    }
}
