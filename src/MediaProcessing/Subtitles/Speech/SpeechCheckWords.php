<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\Core\Utils\CountFormatter;
use App\MediaProcessing\Subtitles\Timing\SpeechAligner;
use App\MediaProcessing\Subtitles\Timing\SpeechRefusal;

/**
 * What a check against the audio found, in the words a person reads: the alert label and its
 * tooltip on New Subtitles, the line the Sync to Audio step opens with, and the reason a task
 * leaves a file as it was. One class says it, so the page, the step, and the tasks agree.
 *
 * Each sentence holds one fact, and the figures behind it go to the step's facts list.
 */
final class SpeechCheckWords
{
    /**
     * The alert label, as CODING_STANDARDS "Alert labels" holds it, or empty for a check that
     * shows none. A label of a change names the lines, because the lines are what the sync moves,
     * and a label that named the audio read as if the audio were late or split.
     */
    public static function label(SpeechCheck $check): string
    {
        return match ($check->kind()) {
            SpeechCheckKind::Waiting, SpeechCheckKind::InSync => '',
            SpeechCheckKind::Late => 'Lines ' . self::short(abs($check->offsetMs())) . ' late',
            SpeechCheckKind::Early => 'Lines ' . self::short(abs($check->offsetMs())) . ' early',
            SpeechCheckKind::Speed => 'Speed ' . ($check->speed()?->label() ?? ''),
            SpeechCheckKind::Drift => 'Lines drift ' . self::short($check->driftMs()),
            SpeechCheckKind::Cut => 'Scene not in video',
            SpeechCheckKind::Parts => 'Lines in ' . count($check->parts) . ' parts',
            SpeechCheckKind::Unclear => 'No sync found',
            SpeechCheckKind::TooFewLines => 'Too few lines',
            SpeechCheckKind::OnlyDub => 'Only a dub',
            SpeechCheckKind::NotRead => 'Audio not read',
        };
    }

    /** The one fact the alert's tooltip says, or the green check's sentence for a subtitle in sync. */
    public static function sentence(SpeechCheck $check): string
    {
        $audio = self::audio($check);

        return match ($check->kind()) {
            SpeechCheckKind::Waiting => 'Tabularr is reading the audio of the video.',
            SpeechCheckKind::InSync => 'The lines start with the speech in ' . $audio . '.',
            SpeechCheckKind::Late => 'The lines start ' . self::long(abs($check->offsetMs())) . ' after the speech in ' . $audio . '.',
            SpeechCheckKind::Early => 'The lines start ' . self::long(abs($check->offsetMs())) . ' before the speech in ' . $audio . '.',
            SpeechCheckKind::Speed => 'The subtitle was timed for a copy of this video at ' . (($check->speed()?->rates() ?? ['another'])[0]) . ' frames a second.',
            SpeechCheckKind::Drift => 'The lines drift up to ' . self::long($check->driftMs()) . ' off the speech by the end of the video.',
            SpeechCheckKind::Cut => 'The subtitle has ' . CountFormatter::withNoun(count($check->removedLines), 'line', 'lines') . ' of a scene the video lacks.',
            SpeechCheckKind::Parts => 'The video was cut differently, so the lines need moving in ' . count($check->parts) . ' parts, each by its own amount.',
            SpeechCheckKind::Unclear => ($check->refusal === SpeechRefusal::PartsCross ? 'Tabularr found no sync it can trust, because ' : 'Tabularr found no place in the audio to move the lines to, because ')
                . self::reason($check) . '. It moved no line, and you can still move the lines yourself with Basic Sync.',
            SpeechCheckKind::TooFewLines, SpeechCheckKind::OnlyDub, SpeechCheckKind::NotRead => ucfirst(self::reason($check)) . '.',
        };
    }

    /**
     * What New Subtitles says beside a check that found the lines early or late by half a second
     * or less, before a person opens Sync to Audio, or '' for any other check. Sync to Audio leaves
     * an answer within {@see SpeechAligner::UNCHANGED_MS} of no change as it is, so it would move
     * none of these lines, while the check New Subtitles shows names a shift from
     * {@see SpeechAligner::VERDICT_UNCHANGED_MS} on.
     */
    public static function syncLeavesIt(SpeechCheck $check): string
    {
        $kind = $check->kind();

        return ($kind === SpeechCheckKind::Early || $kind === SpeechCheckKind::Late) && abs($check->offsetMs()) <= SpeechAligner::UNCHANGED_MS
            ? 'Sync to Audio does not move lines that are half a second or less off, so move them with Basic Sync.'
            : '';
    }

    /**
     * Why a check found no change to write, as a clause, such as "the audio does not line it up
     * clearly", for a refusal's callout and for the reason a task leaves a file as it was.
     */
    public static function reason(SpeechCheck $check): string
    {
        if ($check->profileRefusal !== null) {
            return match ($check->profileRefusal) {
                SpeechProfileRefusal::OnlyDubs => 'the video has no audio track in the film\'s original language',
                SpeechProfileRefusal::OnlyNarration => 'every audio track of the video is a commentary or a description',
                SpeechProfileRefusal::NoAudio => 'the video has no audio track',
                SpeechProfileRefusal::FileChanged => 'the video changed since the last library scan',
                SpeechProfileRefusal::ReadFailed => 'Tabularr could not read the audio of the video',
            };
        }

        return match ($check->refusal) {
            SpeechRefusal::TooFewLines => 'the subtitle has ' . CountFormatter::withNoun($check->spokenLines, 'spoken line', 'spoken lines') . ', and a check needs ' . SpeechAligner::MIN_SPOKEN_LINES,
            SpeechRefusal::CoversTooLittle => 'the subtitle covers only ' . self::percent($check->coverage) . ' of the video',
            SpeechRefusal::NotClearlyBest => 'the audio does not line the subtitle up clearly',
            SpeechRefusal::NoPiecesAgree => 'no one shift fits the subtitle, and too few stretches of it line up on their own',
            SpeechRefusal::DubOnly => 'the video has no audio track in the film\'s original language',
            SpeechRefusal::PartsCross => 'the audio lines the subtitle up in parts that cross one another, so '
                . CountFormatter::format($check->crossingLines) . ' of its ' . CountFormatter::withNoun($check->lineCount, 'line', 'lines')
                . ' would start before ' . ($check->crossingLines === 1 ? 'a line that comes' : 'lines that come') . ' earlier in the subtitle',
            null => $check->kind() === SpeechCheckKind::InSync ? 'the lines already start with the speech' : 'the check found nothing to change',
        };
    }

    /**
     * The line the Sync to Audio step opens with: what Sync writes. A change in parts and a cut
     * count the lines as Sync writes them, which `$takenOut` and `$placed` give when a person or
     * Keep Every Line kept some of the lines the check takes out: the lines still taken out, and
     * the kept lines that have no place in the video, which follow the line before each.
     */
    public static function found(SpeechCheck $check, ?int $takenOut = null, int $placed = 0): string
    {
        $part = $check->parts[0] ?? null;
        $takenOut ??= count($check->removedLines);

        return match ($check->kind()) {
            SpeechCheckKind::Late, SpeechCheckKind::Early => 'Moves every line ' . self::long(abs($check->offsetMs())) . ($check->offsetMs() < 0 ? ' earlier.' : ' later.'),
            SpeechCheckKind::Speed => 'Changes the speed of every line from ' . implode(' to ', $check->speed()?->rates() ?? ['', '']) . ' frames a second'
                . ($part !== null && abs($part->offsetMs) >= SpeechCheck::IN_SYNC_MS ? ' and moves it ' . self::long(abs($part->offsetMs)) . ($part->offsetMs < 0 ? ' earlier.' : ' later.') : '.'),
            SpeechCheckKind::Drift => 'Stretches the lines, so the last one moves ' . self::long($check->driftMs()) . '.',
            SpeechCheckKind::Cut => $takenOut === 0
                ? 'Keeps the ' . CountFormatter::withNoun($placed, 'line', 'lines') . ' of a scene the video lacks, each after the line before it.'
                : 'Takes out ' . CountFormatter::withNoun($takenOut, 'line', 'lines') . ' of a scene the video lacks.'
                    . ($placed === 0 ? '' : ' It keeps ' . CountFormatter::withNoun($placed, 'line that has', 'lines that have') . ' no place in the video, each after the line before it.'),
            SpeechCheckKind::Parts => self::inParts($check, $takenOut, $placed),
            SpeechCheckKind::InSync => 'The lines already start with the speech.',
            default => ucfirst(self::reason($check)) . '.',
        };
    }

    /**
     * The line of a change in parts, such as "Moves 751 lines in 5 parts, from 0.1 seconds later to
     * 8 minutes earlier.", which counts every line Sync writes, and says how many of them have no
     * place in the video.
     */
    private static function inParts(SpeechCheck $check, int $takenOut, int $placed): string
    {
        $moved = $check->lineCount - $takenOut;
        $latest = PHP_INT_MIN;
        $earliest = PHP_INT_MAX;
        foreach ($check->parts as $part) {
            $latest = max($latest, $part->offsetMs);
            $earliest = min($earliest, $part->offsetMs);
        }
        $words = static fn(int $ms): string => abs($ms) < SpeechCheck::IN_SYNC_MS ? 'not moved' : self::long(abs($ms)) . ($ms < 0 ? ' earlier' : ' later');

        return 'Moves ' . CountFormatter::withNoun($moved, 'line', 'lines') . ' in ' . count($check->parts) . ' parts, from '
            . $words($latest) . ' to ' . $words($earliest) . '.'
            . match ($placed) {
                0 => '',
                1 => ' 1 of them has no place in the video, so it is kept after the line before it.',
                default => ' ' . $placed . ' of them have no place in the video, so each is kept after the line before it.',
            };
    }

    /**
     * Why the step is as sure as {@see SpeechCertainty::of()} says, for the tooltip of How Sure:
     * how much better the lines fit where Tabularr puts them than anywhere else, and what
     * Tabularr needs. An answer taken for its standout names no ratio Tabularr needs, because it
     * was taken for how far the place stands above every place further off.
     */
    public static function certaintyReason(SpeechCheck $check): string
    {
        $certainty = SpeechCertainty::of($check);
        $checkLines = $certainty === SpeechCertainty::FairlySure ? ' Check a few lines before you sync.' : '';
        if ($check->acceptedByStandout()) {
            return 'The lines fit here only ' . self::times($check->ratio) . ' better than a place a few seconds away, as in dense dialogue, '
                . 'but far better than anywhere further off, so Tabularr takes it.' . $checkLines;
        }
        if ($certainty === SpeechCertainty::NotSure) {
            return $check->ratio < $check->requiredRatio
                ? 'The lines fit the best place only ' . self::times($check->ratio) . ' better than anywhere else, and Tabularr needs ' . self::times($check->requiredRatio) . '.'
                : 'The lines fit the best place ' . self::times($check->ratio) . ' better than anywhere else, but ' . self::reason($check) . '.';
        }
        if (count($check->parts) > 1) {
            return 'Each part fits its place at least ' . self::times($check->ratio) . ' better than anywhere else, and Tabularr needs ' . self::times($check->requiredRatio) . '.' . $checkLines;
        }
        $leaves = $check->requiredRatio === SpeechAligner::UNCHANGED_RATIO ? ' to leave a subtitle as it is' : '';

        return 'The lines fit here ' . self::times($check->ratio) . ' better than anywhere else, and Tabularr needs ' . self::times($check->requiredRatio) . $leaves . '.' . $checkLines;
    }

    /** Why the step is as sure as it is of one part of a change in parts, for the tooltip of its How Sure cell. */
    public static function partCertaintyReason(float $ratio): string
    {
        return 'This part fits here ' . self::times($ratio) . ' better than anywhere else, and Tabularr needs at least ' . self::times(SpeechAligner::PIECE_RATIO) . '.'
            . (SpeechCertainty::ofRatio($ratio) === SpeechCertainty::FairlySure ? ' Check a few of its lines before you sync.' : '');
    }

    /** A ratio as "4.6 times". */
    private static function times(float $ratio): string
    {
        return rtrim(rtrim(number_format($ratio, 1, '.', ''), '0'), '.') . ' times';
    }

    /** The audio a check listened to, as "the English audio", or "the audio" when its track names no language. */
    public static function audio(SpeechCheck $check): string
    {
        return $check->audioLanguage === '' ? 'the audio' : 'the ' . $check->audioLanguage . ' audio';
    }

    /** A length as a label holds it: tenths of a second under a minute, and whole minutes from a minute up. */
    public static function short(int $ms): string
    {
        return $ms < 60_000 ? self::trimmed($ms / 1000) . ' s' : (int) round($ms / 60_000) . ' min';
    }

    /** A length as a sentence says it, such as "2.3 seconds" or "3 minutes 3 seconds". */
    public static function long(int $ms): string
    {
        if ($ms < 60_000) {
            $seconds = self::trimmed($ms / 1000);

            return $seconds . ($seconds === '1' ? ' second' : ' seconds');
        }
        $minutes = intdiv((int) round($ms / 1000), 60);
        $seconds = (int) round($ms / 1000) % 60;

        return CountFormatter::withNoun($minutes, 'minute', 'minutes') . ($seconds === 0 ? '' : ' ' . CountFormatter::withNoun($seconds, 'second', 'seconds'));
    }

    /** A share as a whole percent, such as "42%". */
    public static function percent(float $share): string
    {
        return (int) round($share * 100) . '%';
    }

    private static function trimmed(float $seconds): string
    {
        return rtrim(rtrim(sprintf('%.1f', $seconds), '0'), '.');
    }
}
