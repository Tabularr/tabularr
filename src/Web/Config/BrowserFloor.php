<?php

declare(strict_types=1);

namespace App\Web\Config;

/**
 * The oldest browsers the web UI runs in, and whether a request comes from an older one.
 *
 * tools/browser-floor.json holds the same versions for the guard that reads the CSS and the
 * JavaScript, and CODING_STANDARDS "The browser floor" holds what each of them decides.
 */
final class BrowserFloor
{
    /** Edge counts as Chrome, whose version it has. */
    public const int CHROME = 123;
    public const int FIREFOX = 128;
    /** On an iPhone or an iPad this is the system's version, because every browser there is Safari's engine. */
    public const int SAFARI = 17;

    /** The browsers as a sentence names them. */
    public static function names(): string
    {
        return sprintf('Chrome or Edge %d, Firefox %d, or Safari %d, or a later version', self::CHROME, self::FIREFOX, self::SAFARI);
    }

    /**
     * Whether a User-Agent names a browser below the floor. One it cannot read, such as the
     * desktop window's, is taken as new enough.
     */
    public static function isBelow(string $userAgent): bool
    {
        if (str_contains($userAgent, 'Trident/')) {
            return true;
        }
        $floors = [
            '/(?:iPhone|CPU) OS (\d+)_/'                    => self::SAFARI,
            '/Firefox\/(\d+)/'                              => self::FIREFOX,
            '/Chrom(?:e|ium)\/(\d+)/'                       => self::CHROME,
            '/Macintosh.*Version\/(\d+)[\d.]* Safari\//'    => self::SAFARI,
        ];
        foreach ($floors as $pattern => $floor) {
            if (preg_match($pattern, $userAgent, $version) === 1) {
                return (int) $version[1] < $floor;
            }
        }

        return false;
    }
}
