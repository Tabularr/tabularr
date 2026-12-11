<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Core\Http\RequestJson;

/**
 * The hand edits Edit Tracks holds for the file the Tracks Preset Builder's result shows, so
 * the result shows what Apply writes.
 *
 * Edit Tracks posts them as JSON, by file id and then by each track's stream order: whether
 * the track is kept, the language, the title, and the flag decisions set by hand, and, when
 * the file's tracks were dragged into another order, the track's place in that order, counted
 * across the file from 0. Anything else in it is left out, and a text too long or not JSON
 * reads as no hand edits, because the result only shows the tracks and never writes them.
 *
 * @phpstan-type HandEdit array{keep?: bool, language?: string, title?: string, flags?: array<string, 'on'|'off'|'leave'>, order?: int<0, max>}
 */
final class TrackHandEdits
{
    /** The most bytes the posted hand edits are read from, far above what one dialog holds. */
    private const int MOST_BYTES = 4_194_304;

    private const array DECISIONS = ['on', 'off', 'leave'];

    private function __construct() {}

    /**
     * The hand edits of one file, by the stream order of each track.
     *
     * @return array<int, HandEdit>
     */
    public static function forFile(string $posted, int $mediaFileId): array
    {
        if ($posted === '' || $mediaFileId < 1 || strlen($posted) > self::MOST_BYTES) {
            return [];
        }
        $file = RequestJson::decodeArrayOrEmpty($posted)[$mediaFileId] ?? null;
        if (!is_array($file)) {
            return [];
        }
        $edits = [];
        foreach ($file as $streamOrder => $edit) {
            if (!is_int($streamOrder) || !is_array($edit)) {
                continue;
            }
            $hand = [];
            if (is_bool($edit['keep'] ?? null)) {
                $hand['keep'] = $edit['keep'];
            }
            if (is_string($edit['language'] ?? null)) {
                $hand['language'] = $edit['language'];
            }
            if (is_string($edit['title'] ?? null)) {
                $hand['title'] = $edit['title'];
            }
            $flags = [];
            foreach (is_array($edit['flags'] ?? null) ? $edit['flags'] : [] as $flag => $decision) {
                if (in_array($flag, TrackCustomRuleFormMapper::FLAGS, true) && in_array($decision, self::DECISIONS, true)) {
                    $flags[$flag] = $decision;
                }
            }
            if ($flags !== []) {
                $hand['flags'] = $flags;
            }
            if (is_int($edit['order'] ?? null) && $edit['order'] >= 0) {
                $hand['order'] = $edit['order'];
            }
            if ($hand !== []) {
                $edits[$streamOrder] = $hand;
            }
        }

        return $edits;
    }
}
