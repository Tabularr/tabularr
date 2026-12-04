<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Compiler;

use App\Tasks\TrackEdit\Recipe\V2\KeepMode;
use App\Tasks\TrackEdit\Recipe\V2\KeepSetting;

/**
 * Applies Tracks to Keep to the tracks of one type.
 *
 * A track whose disposition a custom rule set is never judged. Each removal records the
 * setting that made it in the track's provenance, as `audio.keep` for the language list and
 * `audio.keep.remove_commentary` for an extra removal.
 */
final class TrackKeepSelector
{
    /**
     * Marks the tracks the setting does not keep as removed, and returns how many it removed.
     *
     * A track stays when the language list keeps it, or when it is forced and Keep forced
     * tracks is on. The list keeps a track with no language, which only Also remove tracks
     * with no language removes. The Also remove options remove matching tracks even when the
     * list kept them. None removes every track.
     *
     * @param list<TrackCompiledStream> $tracks
     */
    public function select(array $tracks, KeepSetting $keep, string $settingId, TrackCompileContext $context): int
    {
        if ($keep->isLeave()) {
            return 0;
        }
        $removed = 0;
        foreach ($tracks as $track) {
            if ($track->removed || isset($track->provenance['disposition'])) {
                continue;
            }
            $reason = $this->removalReason($track, $keep, $context);
            if ($reason === null) {
                continue;
            }
            $track->removed = true;
            $track->provenance['disposition'] = $reason === '' ? $settingId : $settingId . '.' . $reason;
            $removed++;
        }

        return $removed;
    }

    /**
     * Keeps again every track this setting removed. If None Match uses it when the setting
     * left no track of the type, or commentary alone.
     *
     * @param list<TrackCompiledStream> $tracks
     */
    public function restore(array $tracks, string $settingId): void
    {
        foreach ($tracks as $track) {
            $source = $track->provenance['disposition'] ?? '';
            if ($source === $settingId || str_starts_with($source, $settingId . '.')) {
                $track->removed = false;
                unset($track->provenance['disposition']);
            }
        }
    }

    /**
     * Removes every track after the first of its language and kind, in the order given. A
     * full, a forced, an SDH, a commentary, and an audio description track are each a kind, and
     * {@see TrackCompileContext::kindOf()} names the rest. The whole language tag counts, so
     * Portuguese of Brazil and of Portugal are two languages here.
     *
     * Tracks with no language are not grouped, so each one stays. A tag that names no known
     * language, such as `zxx`, groups with the same tag. A track a custom rule kept stays and
     * still counts as the first of its language and kind. A subtitle with no line is never the
     * first while another of its language and kind has lines.
     *
     * @param list<TrackCompiledStream> $ordered the kept tracks of one type, after Order
     */
    public function removeExtras(array $ordered, string $settingId, TrackCompileContext $context): void
    {
        $groups = [];
        $withLines = [];
        foreach ($ordered as $position => $track) {
            if ($context->hasNoLanguage($track)) {
                continue;
            }
            $groups[$position] = $context->languageTag($track) . ':' . $context->kindOf($track);
            if ($track->source->cueCount !== 0) {
                $withLines[$groups[$position]] = true;
            }
        }
        $seen = [];
        foreach ($groups as $position => $group) {
            $track = $ordered[$position];
            $standsForNone = $track->source->cueCount === 0 && isset($withLines[$group]);
            if ((!isset($seen[$group]) && !$standsForNone) || isset($track->provenance['disposition'])) {
                $seen += $standsForNone ? [] : [$group => true];
                continue;
            }
            $track->removed = true;
            $track->provenance['disposition'] = $settingId . '.one_per_language';
        }
    }

    /** The reason the setting removes a track: '' for the language list, an option name, or null to keep it. */
    private function removalReason(TrackCompiledStream $track, KeepSetting $keep, TrackCompileContext $context): ?string
    {
        if ($keep->mode === KeepMode::None) {
            return '';
        }
        $kept = $this->keptByLanguage($track, $keep, $context) || ($keep->keepForced && $context->isForced($track));
        if (!$kept) {
            return '';
        }
        if ($keep->removeCommentary && $context->isCommentary($track)) {
            return 'remove_commentary';
        }
        if ($keep->removeSdh && $context->isSdh($track)) {
            return 'remove_sdh';
        }
        if ($keep->removeNoLanguage && $context->hasNoLanguage($track)) {
            return 'remove_no_language';
        }

        return null;
    }

    private function keptByLanguage(TrackCompiledStream $track, KeepSetting $keep, TrackCompileContext $context): bool
    {
        if ($context->hasNoLanguage($track)) {
            return true;
        }
        $listed = false;
        foreach ($keep->languages as $language) {
            if ($context->matchesLanguage($track, $language)) {
                $listed = true;
                break;
            }
        }

        return match ($keep->mode) {
            KeepMode::Only => $listed,
            KeepMode::Except => !$listed,
            KeepMode::None, KeepMode::Leave => false,
        };
    }
}
