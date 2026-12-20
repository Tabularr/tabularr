<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Logging\LogChannel;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MediaProcessing\Subtitles\Cues\EditedCue;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;

/**
 * Validation shared by {@see SubtitleFilePlan} and {@see VideoSubtitlePlan}.
 *
 * Every helper reads untrusted JSON and returns a failure naming the field at `$at`, so a
 * plan's `fromArray()` passes the first failure to the launch boundary unchanged.
 */
final class SubtitlePlanValidation
{
    /**
     * Refuses a key outside `$allowed`, so a misspelled field fails at launch rather than
     * being ignored by the worker.
     *
     * @param array<array-key, mixed> $raw
     * @param list<string> $allowed
     * @return Result<null>
     */
    public static function requireKnownKeys(array $raw, array $allowed, string $at): Result
    {
        foreach (array_keys($raw) as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                return self::refuse('Unknown key "' . $key . '" at ' . $at . '.');
            }
        }

        return Result::success('Keys accepted.', LogLevel::Debug)->withCategory(LogChannel::SUBTITLE_PLAN);
    }

    /**
     * The size and modification time a source had when the user approved its preview.
     *
     * @return Result<SourceFingerprint>
     */
    public static function fingerprint(mixed $raw, string $at): Result
    {
        if (!is_array($raw)) {
            return self::refuse('The fingerprint at ' . $at . ' must be an object.');
        }
        $known = self::requireKnownKeys($raw, ['size', 'mtime'], $at . '.fingerprint');
        if ($known->isFailure()) {
            return $known;
        }
        $size = Cast::toIntOrNull($raw['size'] ?? null);
        $mtime = Cast::toIntOrNull($raw['mtime'] ?? null);
        if ($size === null || $size < 0 || $mtime === null || $mtime <= 0) {
            return self::refuse('The fingerprint at ' . $at . ' needs a size and a modification time.');
        }

        return Result::successWithObject(new SourceFingerprint($size, $mtime), 'Fingerprint parsed.', LogLevel::Debug)
            ->withCategory(LogChannel::SUBTITLE_PLAN);
    }

    /**
     * Keep and Remove choices keyed by `CleanCueIdentity`. Absent means none.
     *
     * @return Result<array<string, 'keep'|'remove'>>
     */
    public static function lineOverrides(mixed $raw, string $at): Result
    {
        if ($raw === null || $raw === []) {
            return Result::successWithArray([], 'No line overrides.', LogLevel::Debug)->withCategory(LogChannel::SUBTITLE_PLAN);
        }
        if (!is_array($raw) || array_is_list($raw)) {
            return self::refuse('The line overrides at ' . $at . ' must be an object.');
        }

        $overrides = [];
        foreach ($raw as $identity => $action) {
            if (!is_string($identity) || trim($identity) === '') {
                return self::refuse('A line override at ' . $at . ' has no cue identity.');
            }
            if ($action !== 'keep' && $action !== 'remove') {
                return self::refuse('A line override at ' . $at . ' must be keep or remove.');
            }
            $overrides[$identity] = $action;
        }

        return Result::successWithArray($overrides, 'Line overrides parsed.', LogLevel::Debug)->withCategory(LogChannel::SUBTITLE_PLAN);
    }

    /** The longest text a person may give one cue, far past any cue a player shows. */
    public const int CUE_EDIT_MAX_LENGTH = 2000;

    /**
     * The text a person wrote for each cue, keyed by the cue's identity. Absent means none.
     *
     * @return Result<array<string, string>>
     */
    public static function cueEdits(mixed $raw, string $at): Result
    {
        if ($raw === null || $raw === []) {
            return Result::successWithArray([], 'No cue edits.', LogLevel::Debug)->withCategory(LogChannel::SUBTITLE_PLAN);
        }
        if (!is_array($raw) || array_is_list($raw)) {
            return self::refuse('The cue edits at ' . $at . ' must be an object.');
        }

        $edits = [];
        foreach ($raw as $identity => $text) {
            if (!is_string($identity) || trim($identity) === '') {
                return self::refuse('A cue edit at ' . $at . ' has no cue identity.');
            }
            if (!is_string($text) || trim($text) === '') {
                return self::refuse('A cue edit at ' . $at . ' needs text.');
            }
            if (mb_strlen($text) > self::CUE_EDIT_MAX_LENGTH) {
                return self::refuse('A cue edit at ' . $at . ' is longer than ' . self::CUE_EDIT_MAX_LENGTH . ' characters.');
            }
            $edits[$identity] = str_replace(["\r\n", "\r"], "\n", $text);
        }

        return Result::successWithArray($edits, 'Cue edits parsed.', LogLevel::Debug)->withCategory(LogChannel::SUBTITLE_PLAN);
    }

    /**
     * The changes of a fix a person left out, each as the identities of the cues it took. Absent
     * means none.
     *
     * @return Result<list<list<string>>>
     */
    public static function undoneChanges(mixed $raw, string $at): Result
    {
        if ($raw === null || $raw === []) {
            return Result::successWithArray([], 'No changes left out.', LogLevel::Debug)->withCategory(LogChannel::SUBTITLE_PLAN);
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            return self::refuse('The changes left out at ' . $at . ' must be a list.');
        }

        $changes = [];
        foreach ($raw as $change) {
            if (!is_array($change) || !array_is_list($change) || $change === []) {
                return self::refuse('A change left out at ' . $at . ' must list its cues.');
            }
            $identities = [];
            foreach ($change as $identity) {
                if (!is_string($identity) || trim($identity) === '') {
                    return self::refuse('A change left out at ' . $at . ' has no cue identity.');
                }
                $identities[] = $identity;
            }
            $changes[] = $identities;
        }

        return Result::successWithArray($changes, 'Changes left out parsed.', LogLevel::Debug)->withCategory(LogChannel::SUBTITLE_PLAN);
    }

    /** The most cues a subtitle the Edit step saves may hold, far past a film's. */
    public const int EDITED_CUES_MAX = 50_000;

    /**
     * The whole cue list a plan holds for one subtitle. Absent means that the plan edits no cue of
     * it. A list with no cue that has text is refused, because a save would leave an empty subtitle,
     * and a run that passed the subtitle by would leave the person's edit out without a word.
     *
     * @return Result<list<EditedCue>>
     */
    public static function editedCues(mixed $raw, string $at): Result
    {
        $cues = self::cueList($raw ?? [], $at);
        if ($raw !== null && $cues->isSuccess() && !array_any($cues->getValue(), static fn(EditedCue $cue): bool => $cue->hasText())) {
            return self::refuse('The cues at ' . $at . ' have no text, and a subtitle needs at least one cue with text.');
        }

        return $cues;
    }

    /**
     * The whole cue list a person left in the Edit step, which is empty when the person deleted every
     * cue. A cue whose end is before its start, or whose text is empty, is the person's word, so it is
     * taken as it is.
     *
     * @return Result<list<EditedCue>>
     */
    public static function cueList(mixed $raw, string $at): Result
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            return self::refuse('The cues at ' . $at . ' must be a list.');
        }
        if (count($raw) > self::EDITED_CUES_MAX) {
            return self::refuse('The cues at ' . $at . ' are more than ' . self::EDITED_CUES_MAX . '.');
        }

        $cues = [];
        foreach ($raw as $index => $cue) {
            if (!is_array($cue)) {
                return self::refuse('Cue ' . $index . ' at ' . $at . ' must be an object.');
            }
            $known = self::requireKnownKeys($cue, ['start', 'end', 'text', 'from'], $at . ' cue ' . $index);
            if ($known->isFailure()) {
                return $known;
            }
            $start = $cue['start'] ?? null;
            $end = $cue['end'] ?? null;
            $text = $cue['text'] ?? null;
            $from = $cue['from'] ?? '';
            if (!is_int($start) || !is_int($end) || $start < 0 || $end < 0 || !is_string($text) || !is_string($from)) {
                return self::refuse('Cue ' . $index . ' at ' . $at . ' needs a start and an end in milliseconds and its text.');
            }
            if (mb_strlen($text) > self::CUE_EDIT_MAX_LENGTH) {
                return self::refuse('Cue ' . $index . ' at ' . $at . ' is longer than ' . self::CUE_EDIT_MAX_LENGTH . ' characters.');
            }
            $cues[] = new EditedCue($start, $end, str_replace(["\r\n", "\r"], "\n", $text), $from);
        }

        return Result::successWithArray($cues, 'Edited cues parsed.', LogLevel::Debug)->withCategory(LogChannel::SUBTITLE_PLAN);
    }

    /** @return Result<never> */
    public static function refuse(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogChannel::SUBTITLE_PLAN);
    }
}
