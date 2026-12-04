<?php

declare(strict_types=1);

namespace Tests\PHPStan\Data\ConstantFoldedCatalog;

use App\Config\Config;

/**
 * A catalog that memoizes and stays pure. Nothing here may be flagged.
 */
final class PureCatalog
{
    /** @var array<string, string>|null */
    private static ?array $entriesMemo = null;

    private const array SOURCE = ['a' => 'Alpha', 'b' => 'Beta'];

    /** @return array<string, string> */
    public static function entries(): array
    {
        if (self::$entriesMemo !== null) {
            return self::$entriesMemo;
        }

        $out = [];
        foreach (self::SOURCE as $key => $label) {
            $out[$key] = strtoupper($label);
        }
        self::$entriesMemo = $out;

        return $out;
    }
}

/**
 * The same shape, but each builder reaches for something that varies at runtime.
 */
final class ImpureCatalog
{
    /** @var array<string, string>|null */
    private static ?array $entriesMemo = null;

    /** @return array<string, string> */
    public static function entries(): array
    {
        return self::$entriesMemo ??= [
            'host'  => (string)($_SERVER['HTTP_HOST'] ?? ''),
            'lang'  => (string)getenv('APP_LANG'),
            'stamp' => (string)time(),
            'root'  => Config::getInstance()->getDbDir(),
        ];
    }
}

/**
 * No memo property, so the same reads are none of this rule's business.
 */
final class NotMemoized
{
    public static function now(): string
    {
        return (string)time() . (string)getenv('APP_LANG') . (string)($_GET['q'] ?? '');
    }
}
