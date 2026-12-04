<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Http;

use App\Config\SettingsRegistry;
use App\Core\Http\RequestJson;
use App\Core\Utils\Json;

/**
 * Encodes a keyset as an opaque cursor and reads it back.
 *
 * A cursor is base64url JSON. Clients treat it as opaque, so its shape may change without a
 * version change. A cursor that does not decode to an object of scalars reads as null.
 */
final class Cursor
{
    /** @param array<string, scalar|null> $keyset */
    public static function encode(array $keyset): string
    {
        return rtrim(strtr(base64_encode((string) Json::encodeStored($keyset)), '+/', '-_'), '=');
    }

    /** @return array<string, scalar|null>|null */
    public static function decode(string $cursor): ?array
    {
        // A longer one is no cursor a page answered, and decoding what a caller made can take seconds.
        if ($cursor === '' || strlen($cursor) > SettingsRegistry::API_CURSOR_MAX_LENGTH || preg_match('/^[A-Za-z0-9_-]+$/', $cursor) !== 1) {
            return null;
        }
        $json = base64_decode(strtr($cursor, '-_', '+/'), strict: true);
        if ($json === false) {
            return null;
        }
        // The cursor is a query parameter, so it is decoded under the limits of a request.
        $decoded = RequestJson::decodeStored($json, $error);
        if (!is_array($decoded) || $decoded === [] || array_is_list($decoded)) {
            return null;
        }
        $keyset = [];
        foreach ($decoded as $key => $value) {
            if (!is_string($key) || !(is_scalar($value) || $value === null)) {
                return null;
            }
            $keyset[$key] = $value;
        }

        return $keyset;
    }
}
