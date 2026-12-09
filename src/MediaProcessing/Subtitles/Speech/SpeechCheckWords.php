<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\Core\Utils\CountFormatter;
use App\MediaProcessing\Subtitles\Timing\SpeechAligner;
use App\MediaProcessing\Subtitles\Timing\SpeechRefusal;

/**
 * What a check against the speech found, in the words a person reads: the alert label and its
 * tooltip on New Subtitles, the line the Sync to Speech step opens with, and the reason a task
 * leaves a file as it was. One class says it, so the page, the step, and the tasks agree.
 *
 * Each sentence holds one fact, and the figures behind it go to the step's facts list.
 */
final class SpeechCheckWords
{
    /** The alert label, as CODING_STANDARDS "Alert labels" holds it, or empty for a check that shows none. */
    public static function label(SpeechCheck $check): string
    {
        return match ($check->kind()) {
            SpeechCheckKind::Waiting, SpeechCheckKind::InSync => '',
            SpeechCheckKind::Late => 'Speech ' . self::short(abs($check->offsetMs())) . ' late',
            SpeechCheckKind::Early => 'Speech ' . self::short(abs($check->offsetMs())) . ' early',
            SpeechCheckKind::Speed => 'Speed ' . ($check->speed()?->label() ?? ''),
            SpeechCheckKind::Drift => 'Speech drifts ' . self::short($check->driftMs()),
            SpeechCheckKind::Cut => 'Scene not in video',
            SpeechCheckKind::Parts => 'Speech in ' . count($check->parts) . ' parts',
            SpeechCheckKind::Unclear => 'Speech unclear',
            SpeechCheckKind::TooFewLines => 'Too few lines',
            SpeechCheckKind::OnlyDub => 'Only a dub',
            SpeechCheckKind::NotRead => 'Speech not read',
        };
    }

    /** The one fact the alert's tooltip says, or the green check's sentence for a subtitle in sync. */
    public static function sentence(SpeechCheck $check): string
    {
        $audio = self::audio($check);

        return match ($check->kind()) {
            SpeechCheckKind::Waiting => 'Tabularr is reading the speech of the video.',
            SpeechCheckKind::InSync => 'The lines start with the speech in ' . $audio . '.',
            SpeechCheckKind::Late => 'The lines start ' . self::long(abs($check->offsetMs())) . ' after the speech in ' . $audio . '.',
            SpeechCheckKind::Early => 'The lines start ' . self::long(abs($check->offsetMs())) . ' before the speech in ' . $audio . '.',
            SpeechCheckKind::Speed => 'The subtitle was timed for a copy of this video at ' . (($check->speed()?->rates() ?? ['another'])[0]) . ' frames a second.',
            SpeechCheckKind::Drift => 'The lines drift up to ' . self::long($check->driftMs()) . ' off the speech by the end of the video.',
            SpeechCheckKind::Cut => 'The subtitle has ' . CountFormatter::withNoun(count($check->removedLines), 'line', 'lines') . ' of a scene the video lacks.',
            SpeechCheckKind::Parts => 'The video was cut differently, so the lines need ' . count($check->parts) . ' different shifts.',
            SpeechCheckKind::Unclear, SpeechCheckKind::TooFewLines, SpeechCheckKind::OnlyDub, SpeechCheckKind::NotRead => ucfirst(self::reason($check)) . '.',
        };
    }

    /**
     * Why a check found no change to write, as a clause, such as "the speech does not line it up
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
            SpeechRefusal::NotClearlyBest => 'the speech does not line the subtitle up clearly',
            SpeechRefusal::NoPiecesAgree => 'no one shift fits the subtitle, and too few stretches of it line up on their own',
            SpeechRefusal::DubOnly => 'the video has no audio track in the film\'s original language',
            null => $check->kind() === SpeechCheckKind::InSync ? 'the lines already start with the speech' : 'the check found nothing to change',
        };
    }

    /** The line the Sync to Speech step opens with: what Sync writes. */
    public static function found(SpeechCheck $check): string
    {
        $part = $check->parts[0] ?? null;

        return match ($check->kind()) {
            SpeechCheckKind::Late, SpeechCheckKind::Early => 'Moves every line ' . self::long(abs($check->offsetMs())) . ($check->offsetMs() < 0 ? ' earlier.' : ' later.'),
            SpeechCheckKind::Speed => 'Changes the speed of every line from ' . implode(' to ', $check->speed()?->rates() ?? ['', '']) . ' frames a second'
                . ($part !== null && abs($part->offsetMs) >= SpeechCheck::IN_SYNC_MS ? ' and moves it ' . self::long(abs($part->offsetMs)) . ($part->offsetMs < 0 ? ' earlier.' : ' later.') : '.'),
            SpeechCheckKind::Drift => 'Stretches the lines, so the last one moves ' . self::long($check->driftMs()) . '.',
            SpeechCheckKind::Cut => 'Takes out ' . CountFormatter::withNoun(count($check->removedLines), 'line', 'lines') . ' of a scene the video lacks.',
            SpeechCheckKind::Parts => self::inParts($check),
            SpeechCheckKind::InSync => 'The lines already start with the speech, so Sync changes nothing.',
            default => ucfirst(self::reason($check)) . '.',
        };
    }

    /** The line of a change in parts, such as "Moves 751 lines in 5 parts, from 0.1 seconds later to 8 minutes earlier." */
    private static function inParts(SpeechCheck $check): string
    {
        $moved = $check->lineCount - count($check->removedLines);
        $latest = PHP_INT_MIN;
        $earliest = PHP_INT_MAX;
        foreach ($check->parts as $part) {
            $latest = max($latest, $part->offsetMs);
            $earliest = min($earliest, $part->offsetMs);
        }
        $words = static fn(int $ms): string => abs($ms) < SpeechCheck::IN_SYNC_MS ? 'not moved' : self::long(abs($ms)) . ($ms < 0 ? ' earlier' : ' later');

        return 'Moves ' . CountFormatter::withNoun($moved, 'line', 'lines') . ' in ' . count($check->parts) . ' parts, from '
            . $words($latest) . ' to ' . $words($earliest) . '.';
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
