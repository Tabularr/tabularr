<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Core\Logging\BootError;

/** Resolves standard CSS color names from the palette shared with the browser. */
final class CssNamedColor
{
    /** Opens the palette's object literal in `css-named-colors.js`. */
    private const string EXPORT = 'export default ';

    /** @var array<string, string>|null */
    private static ?array $hexByName = null;

    /** Returns the hex value for a named color, or null when the name is unknown. */
    public static function hex(string $name): ?string
    {
        if (self::$hexByName === null) {
            $path = dirname(__DIR__, 3) . '/web/assets/js/app/css-named-colors.js';
            $module = is_file($path) ? file_get_contents($path) : false;
            self::$hexByName = $module === false ? [] : self::parsePalette(self::objectLiteral($module));
        }

        return self::$hexByName[strtolower(trim($name))] ?? null;
    }

    /** Returns the module's default export, the JSON object between `export default` and its semicolon. */
    private static function objectLiteral(string $module): string
    {
        $start = strpos($module, self::EXPORT);
        if ($start === false) {
            return '';
        }

        return rtrim(substr($module, $start + strlen(self::EXPORT)), " \t\r\n;");
    }

    /** @return array<string, string> Parses the shared palette and reports an invalid catalog before using no named colors. */
    private static function parsePalette(string $json): array
    {
        $decoded = Json::decodeValue($json, $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            BootError::log('Stored JSON could not be decoded in ' . __METHOD__ . ': ' . ($jsonError ?? 'Expected an object.'), 'json');
            return [];
        }
        $colors = [];
        foreach ($decoded as $key => $hex) {
            if (is_string($key) && is_string($hex)) {
                $colors[$key] = $hex;
            }
        }
        return $colors;
    }

}
