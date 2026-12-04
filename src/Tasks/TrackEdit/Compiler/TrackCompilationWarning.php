<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Compiler;

use App\Tasks\TrackEdit\Issues\TrackIssueCode;

/** Identifies unreadable source values without classifying rendered message text. */
enum TrackCompilationWarning: string
{
    case StreamOrderTrackId = 'stream_order_track_id';
    case StreamOrderPosition = 'stream_order_position';
    case RuleValueUnreadable = 'rule_value_unreadable';

    public function issueCode(): TrackIssueCode
    {
        return match ($this) {
            self::StreamOrderTrackId, self::StreamOrderPosition => TrackIssueCode::StreamOrderFallback,
            self::RuleValueUnreadable => TrackIssueCode::RuleValueUnreadable,
        };
    }

    public function message(): string
    {
        return match ($this) {
            self::StreamOrderTrackId => 'Stream order missing; track ID fallback used.',
            self::StreamOrderPosition => 'Stream order and track ID missing; adapter position fallback used.',
            self::RuleValueUnreadable => 'A custom rule could not read a value of a track, so it left that track as it is.',
        };
    }
}
