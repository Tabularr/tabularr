<?php

declare(strict_types=1);

namespace PresetSite\Drawings;

use PresetSite\Host\HostConfig;
use PresetSite\Http\WebRequest;
use SensitiveParameter;

/**
 * The seal the site puts on its own request to draw, so that nobody else can have something drawn.
 *
 * Its key is a file of its own, because the process that draws never reads the config. The site makes
 * the key the first time it needs one.
 */
final readonly class DrawSeal
{
    /** The largest preset the site takes, in bytes. */
    public const int MAX_BYTES = 65_536;

    public const string FILE = HostConfig::FOLDER . '/draw.key';

    public const string TIME = 'x-draw-time';
    public const string SEAL = 'x-draw-seal';
    public const string MODE = 'x-draw-mode';

    /** How long a sealed request counts. */
    private const int SECONDS = 60;

    /** How old a key's file is before what it lacks is no longer being written. */
    private const int HALF_SECONDS = 10;

    private function __construct(
        #[SensitiveParameter]
        private string $key,
    ) {}

    /** The seal of a tree, whose key is empty until the site has made one. */
    public static function of(string $root): self
    {
        $file = $root . '/' . self::FILE;
        $key  = is_file($file) ? trim((string) file_get_contents($file)) : '';

        return new self(strlen($key) === 64 ? $key : '');
    }

    /** The seal of a tree, with a key made when there is none. Null when none could be made. */
    public static function make(string $root): ?self
    {
        $seal = self::of($root);
        if ($seal->key !== '') {
            return $seal;
        }
        $file = $root . '/' . self::FILE;
        if (!is_dir(dirname($file))) {
            return null;
        }
        // A key that was not written whole, as on a full disk, is made again.
        if (is_file($file) && time() - (int) filemtime($file) > self::HALF_SECONDS) {
            @unlink($file);
        }
        // Of two requests that make the key, the first one's counts for both, so none is replaced.
        $handle = @fopen($file, 'x');
        if ($handle !== false) {
            @chmod($file, 0o600);
            @fwrite($handle, bin2hex(random_bytes(32)));
            fclose($handle);
        }
        $seal = self::of($root);

        return $seal->key === '' ? null : $seal;
    }

    /**
     * The headers of a sealed request.
     *
     * @return list<string>
     */
    public function headers(string $body, int $now, DrawMode $mode = DrawMode::Whole): array
    {
        return [self::TIME . ': ' . $now, self::MODE . ': ' . $mode->value, self::SEAL . ': ' . $this->seal($body, (string) $now, $mode->value)];
    }

    public function isGood(WebRequest $request, int $now): bool
    {
        $time = $request->header(self::TIME);

        return $this->key !== '' && preg_match('/^\d{1,12}$/D', $time) === 1 && abs($now - (int) $time) <= self::SECONDS
            && hash_equals($this->seal($request->body, $time, $request->header(self::MODE)), $request->header(self::SEAL));
    }

    private function seal(string $body, string $time, string $mode): string
    {
        return hash_hmac('sha256', $time . "\n" . $mode . "\n" . $body, $this->key);
    }
}
