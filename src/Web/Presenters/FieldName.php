<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The name of a field with the group it belongs to, such as "Video Width" or "Audio Track 2
 * Language", as one text that a tooltip, a sentence, or a chip carries.
 *
 * The words of the parts follow one another with a space, because a dot would join them as two
 * names. A word that ends one part and starts the next is said once, so the group File and its
 * field File Size read "File Size" and not "File File Size". `groupedFieldName()` in app/core is
 * its twin in a script.
 */
final class FieldName
{
    /** The parts, such as a group, a track, and a field, as one name, without the empty ones. */
    public static function of(string ...$parts): string
    {
        $name = '';
        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $last = mb_strrchr(' ' . $name, ' ');
            $first = explode(' ', $part, 2);
            $name = match (true) {
                $name === '' => $part,
                $last !== false && mb_strtolower(substr($last, 1)) === mb_strtolower($first[0]) => $name . (isset($first[1]) ? ' ' . $first[1] : ''),
                default => $name . ' ' . $part,
            };
        }

        return $name;
    }
}
