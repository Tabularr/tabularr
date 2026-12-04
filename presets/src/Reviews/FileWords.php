<?php

declare(strict_types=1);

namespace PresetSite\Reviews;

/**
 * Every text of a preset's file that a visitor reads, or that decides what they see, by the name of its
 * place. The names of fields, the operators, and what else only the app reads are in as well, because a
 * list of what to leave out would leave out something new.
 */
final class FileWords
{
    /** How many texts of one place are listed. The file holds them all. */
    private const int MOST = 120;

    /**
     * @return array<string, list<string>> The texts by their place, each text once.
     */
    public static function of(string $json): array
    {
        $file  = json_decode($json, true, 512);
        $found = [];
        self::collect(is_array($file) ? $file['config'] ?? null : null, '', $found);
        ksort($found);

        return array_map(static function (array $texts): array {
            $texts = array_map(strval(...), array_keys($texts));
            $more  = count($texts) - self::MOST;

            return $more > 0 ? [...array_slice($texts, 0, self::MOST), "and {$more} more"] : $texts;
        }, $found);
    }

    /**
     * @param array<string, array<string, true>> $found
     */
    private static function collect(mixed $part, string $place, array &$found): void
    {
        if (is_array($part)) {
            foreach ($part as $key => $value) {
                self::collect($value, is_int($key) ? $place : $key, $found);
            }
        } elseif (is_string($part) && $part !== '' && $place !== 'id') {
            $found[$place === '' ? 'config' : $place][$part] = true;
        }
    }
}
