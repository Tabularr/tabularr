<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

/**
 * Chooses the audio track a speech profile reads, because a dub lines a subtitle up clearly and
 * still wrongly: on Is This a Zombie? the English dub scores higher than the Japanese original
 * and puts the lines 360 milliseconds off. A subtitle is timed to the film's own speech, so the
 * track is chosen by language, never by how well it lines up.
 *
 * A commentary or a description is never chosen, by its container's flag or by its name. Of the
 * rest, the first rule that finds a track decides:
 *
 * 1. a track in the film's original language, from TMDB or TheTVDB;
 * 2. a track the container flags as the original;
 * 3. a track in the subtitle's language;
 * 4. the track the container marks as the default;
 * 5. the first track.
 *
 * When the original language is known and every track names another language, the file holds
 * only dubs, and no track is chosen, so the sync can refuse it, unless a person asked for one of
 * them. Among the tracks a rule finds, one flagged as the original comes first, then one whose
 * layout has a center channel, then the default, then the first.
 */
final class SpeechTrackChooser
{
    /**
     * @param list<SpeechAudioTrack> $tracks The file's audio tracks.
     * @param string|null $originalLanguage The film's original language as a two-letter code.
     * @param string|null $subtitleLanguage The subtitle's language as a two-letter code.
     * @param int|null $askedIndex The track a person asked for, by its place among the audio tracks.
     */
    public static function choose(array $tracks, ?string $originalLanguage, ?string $subtitleLanguage, ?int $askedIndex = null): SpeechTrackChoice
    {
        $original = self::code($originalLanguage);
        $spoken = array_values(array_filter($tracks, static fn(SpeechAudioTrack $track): bool => !$track->isNarration()));
        $hasOriginal = self::hasOriginalTrack($spoken, $original);
        $choice = static fn(?SpeechAudioTrack $track, SpeechTrackReason $reason): SpeechTrackChoice
            => new SpeechTrackChoice($track, $reason, $original, $hasOriginal);

        foreach ($tracks as $track) {
            if ($askedIndex !== null && $track->index === $askedIndex) {
                return $choice($track, SpeechTrackReason::Asked);
            }
        }
        if ($tracks === []) {
            return $choice(null, SpeechTrackReason::NoAudio);
        }
        if ($spoken === []) {
            return $choice(null, SpeechTrackReason::OnlyNarration);
        }
        if ($hasOriginal === false) {
            return $choice(null, SpeechTrackReason::OnlyDubs);
        }

        $inOriginal = $original === null ? [] : self::inLanguage($spoken, $original);
        if ($inOriginal !== []) {
            return $choice(self::best($inOriginal), SpeechTrackReason::OriginalLanguage);
        }
        // The original language is not known, or only tracks that name no language could be in it.
        $candidates = $original === null ? $spoken : self::inLanguage($spoken, null);
        $flagged = array_values(array_filter($candidates, static fn(SpeechAudioTrack $track): bool => $track->isOriginal));
        if ($flagged !== []) {
            return $choice(self::best($flagged), SpeechTrackReason::FlaggedOriginal);
        }
        $inSubtitle = self::code($subtitleLanguage) === null ? [] : self::inLanguage($candidates, self::code($subtitleLanguage));
        if ($inSubtitle !== []) {
            return $choice(self::best($inSubtitle), SpeechTrackReason::SubtitleLanguage);
        }
        foreach ($candidates as $track) {
            if ($track->isDefault) {
                return $choice($track, SpeechTrackReason::DefaultTrack);
            }
        }

        return $choice($candidates[0], SpeechTrackReason::FirstTrack);
    }

    /**
     * Whether one of these tracks is in the original language: false when the language is known
     * and every track names another, and null when it cannot be told.
     *
     * @param list<SpeechAudioTrack> $spoken
     */
    private static function hasOriginalTrack(array $spoken, ?string $original): ?bool
    {
        if ($original === null || $spoken === []) {
            return null;
        }
        if (self::inLanguage($spoken, $original) !== []) {
            return true;
        }

        return self::inLanguage($spoken, null) === [] ? false : null;
    }

    /**
     * The tracks in this language, or the tracks that name none when it is null.
     *
     * @param list<SpeechAudioTrack> $tracks
     * @return list<SpeechAudioTrack>
     */
    private static function inLanguage(array $tracks, ?string $language): array
    {
        return array_values(array_filter($tracks, static fn(SpeechAudioTrack $track): bool => $track->language === $language));
    }

    /**
     * The track to read among tracks one rule found: flagged original, then a center channel, then
     * the default, then the first.
     *
     * @param non-empty-list<SpeechAudioTrack> $tracks
     */
    private static function best(array $tracks): SpeechAudioTrack
    {
        usort($tracks, static fn(SpeechAudioTrack $a, SpeechAudioTrack $b): int => [
            $b->isOriginal,
            $b->channel() === SpeechChannel::Center,
            $b->isDefault,
            $a->index,
        ] <=> [
            $a->isOriginal,
            $a->channel() === SpeechChannel::Center,
            $a->isDefault,
            $b->index,
        ]);

        return $tracks[0];
    }

    private static function code(?string $language): ?string
    {
        $code = strtoupper(trim((string) $language));

        return $code === '' ? null : $code;
    }
}
