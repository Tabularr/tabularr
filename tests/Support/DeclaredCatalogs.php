<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Library\Extensions\FileTypeService;
use App\MediaTable\Fields\CalculatedFieldCatalog;
use ReflectionClass;

/** Reads catalog declarations, private ones included, for the catalog integrity tests. */
final class DeclaredCatalogs
{
    /** @return list<string> Every setting key that accepts the automatic sentinel, in catalog order. */
    public static function autoCapableKeys(): array
    {
        return array_keys(array_filter(SettingsRegistry::SETTING_DEFAULTS, static fn(array $definition): bool => ($definition['auto'] ?? false) === true));
    }

    /** @return array<string, array{alias: string, sql: string, on: string, needs: string, scope: string}> */
    public static function derivedTables(): array
    {
        /** @var array<string, array{alias: string, sql: string, on: string, needs: string, scope: string}> $tables */
        $tables = (new ReflectionClass(CalculatedFieldCatalog::class))->getConstant('DERIVED_TABLES');
        return $tables;
    }

    /** @return array<string, array{string, string}> */
    public static function fileTypes(): array
    {
        /** @var array<string, array{string, string}> $types */
        $types = (new ReflectionClass(FileTypeService::class))->getConstant('MAP');
        return $types;
    }

    /** @return list<string> */
    public static function servarrTypes(): array
    {
        /** @var array<string, mixed> $types */
        $types = (new ReflectionClass(ServarrTypeMeta::class))->getConstant('MAP');
        return array_keys($types);
    }
}
