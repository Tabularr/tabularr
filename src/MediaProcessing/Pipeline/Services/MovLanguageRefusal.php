<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Services;

use App\Core\Models\SkipReason;

/**
 * Why a copy into a MOV did not run, carried as a Result's failure reason.
 *
 * {@see Mp4TrackLanguages} sets it when the copy would keep a track whose language QuickTime's
 * own table does not hold, which FFmpeg's MOV muxer writes as no language, and the batch processor
 * reads it anywhere in a failure's cause chain to skip the file with the reason rather than count
 * it as an error, as a MOV that cannot hold an edit is skipped. It is a {@see SkipReason}, so every
 * failure that wraps it is logged at Info.
 */
enum MovLanguageRefusal implements SkipReason
{
    /** A track the copy keeps holds a language the MOV cannot hold. */
    case NotHeld;

    private const string BEFORE = 'A MOV file cannot hold ';

    private const string AFTER = '. Convert this video to MKV first';

    /** The reason a person reads, with the language as "the language Zulu" or "the language code \"fil\"". */
    public static function sentence(string $language): string
    {
        return self::BEFORE . $language . self::AFTER;
    }

    /** The language a reason of {@see sentence()} names, or null for any other sentence. */
    public static function languageIn(string $sentence): ?string
    {
        return str_starts_with($sentence, self::BEFORE) && str_ends_with($sentence, self::AFTER)
            ? substr($sentence, strlen(self::BEFORE), -strlen(self::AFTER))
            : null;
    }

    /**
     * The refusal anywhere in a failure's cause chain, or null.
     *
     * @param \App\Core\Models\Result<mixed> $failure
     * @return \App\Core\Models\Result<mixed>|null
     */
    public static function in(\App\Core\Models\Result $failure): ?\App\Core\Models\Result
    {
        for ($result = $failure; $result !== null; $result = $result->getCause()) {
            if ($result->isFailure() && $result->getFailureReason() === self::NotHeld) {
                return $result;
            }
        }

        return null;
    }
}
