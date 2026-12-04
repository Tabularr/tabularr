<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Models;

use App\Core\ScriptTaskApi;

#[ScriptTaskApi('What getDefaultBatchMode() answers.')]
final class BatchMode
{
    public const string SINGLE = 'single';
    public const string SEASON = 'season';
    public const string TITLE = 'title';
    public const string DIRECTORY = 'directory';
    public const string ALL = 'all';

    /** @return string[] */
    public static function values(): array
    {
        return [
            self::SINGLE,
            self::SEASON,
            self::TITLE,
            self::DIRECTORY,
            self::ALL,
        ];
    }

    public static function normalize(?string $mode): ?string
    {
        if ($mode === null || $mode === '') {
            return null;
        }

        $normalized = strtolower(trim($mode));

        if (!in_array($normalized, self::values(), true)) {
            return null;
        }

        return $normalized;
    }
}
