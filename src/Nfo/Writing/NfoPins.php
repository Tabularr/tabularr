<?php

declare(strict_types=1);

namespace App\Nfo\Writing;

/**
 * The id each block of a file was first written with, which Plex builds an item's GUID from, as
 * `nfo_files.pinned_id` holds them: `tvdb:78874` for a title and `s1e4=tvdb:297989` for an episode.
 */
final class NfoPins
{
    /** @param array<string, string> $pins by block key */
    public static function write(array $pins): ?string
    {
        $parts = [];
        foreach ($pins as $key => $pin) {
            if ($pin !== '') {
                $parts[] = ($key === '' ? '' : $key . '=') . $pin;
            }
        }

        return $parts === [] ? null : implode(' ', $parts);
    }

    /** @return array<string, string> by block key */
    public static function read(?string $stored): array
    {
        $pins = [];
        foreach (explode(' ', $stored ?? '') as $part) {
            if (preg_match('/^(?:(s\d+e\d+)=)?([a-z]+:[A-Za-z0-9]+)$/D', $part, $match) === 1) {
                $pins[$match[1]] = $match[2];
            }
        }

        return $pins;
    }

    /**
     * The id Plex takes of a block in a file: the one marked as the default, else the first.
     *
     * @param array<string, NfoField> $fields
     */
    public static function of(array $fields): string
    {
        $first = '';
        foreach ($fields as $name => $field) {
            $element = $field->elements[0] ?? null;
            if ($element === null || !str_starts_with($name, 'uniqueid:')) {
                continue;
            }
            $pin = substr($name, strlen('uniqueid:')) . ':' . trim($element->text);
            if (strtolower($element->attributes['default'] ?? '') === 'true') {
                return $pin;
            }
            $first = $first === '' ? $pin : $first;
        }

        return $first;
    }
}
