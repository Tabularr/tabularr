<?php

declare(strict_types=1);

namespace PresetSite\Submissions;

use PresetSite\Host\HostConfig;

/**
 * The words the operator takes in no name, description, or search word, one for each line of a file
 * beside the config.
 */
final class BannedWords
{
    public const string FILE = HostConfig::FOLDER . '/words.txt';

    /**
     * @return list<string>
     */
    public static function load(string $root): array
    {
        $file = $root . '/' . self::FILE;
        $text = is_file($file) ? (string) file_get_contents($file) : '';

        return array_values(array_filter(array_map(trim(...), explode("\n", mb_scrub($text, 'UTF-8'))), static fn(string $word): bool => $word !== ''));
    }
}
