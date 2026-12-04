<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

/**
 * NOT flagged: this class is in the allowlistedClasses list,
 * so media_table.last_* literals inside it are permitted.
 */
final class AllowedMediaControlRegistry
{
    /**
     * @return list<array{settingKey: string}>
     */
    public static function descriptors(): array
    {
        return [
            ["settingKey" => "media_table.last_view"],
            ["settingKey" => "media_table.last_filter_preset_id"],
            ["settingKey" => "media_table.detail_shell_visible"],
        ];
    }
}
