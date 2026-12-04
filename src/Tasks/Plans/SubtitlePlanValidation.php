<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Logging\LogChannel;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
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

    /** @return Result<never> */
    public static function refuse(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogChannel::SUBTITLE_PLAN);
    }
}
