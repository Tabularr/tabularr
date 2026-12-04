<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Tasks\Plans\TrackSourceRef;
use App\Tasks\Plans\TrackSpec;

/**
 * Compares the tracks a plan was made from with the tracks a file has.
 *
 * A track with a UID on both sides is itself whatever its title says. An MP4 stores no UID,
 * so there a track is told apart by its type, codec, channels, language, and title, as planned
 * or as the plan itself leaves them, which a run that is repeated finds. A codec or a channel
 * count that one side does not know is not compared.
 */
final class TrackSourceMatcher
{
    public const string OTHER_COUNT = 'The file has other tracks than the plan was made for, so nothing is changed. Make the edit again.';
    public const string OTHER_TRACK = 'Track %d of the file is not the one the plan was made for, so nothing is changed. Make the edit again.';
    public const string NO_SOURCE = 'The plan does not list the tracks of the file it was made for, so nothing is changed. Make the edit again.';
    public const string REPEATED_TRACK = 'The plan lists track %d of the file more than once, so nothing is changed. Make the edit again.';
    public const string SHARED_POSITION = 'Two tracks of this file share one position, so it cannot be edited. Scan it and make the edit again.';

    public function __construct(private readonly TrackLanguageNormalizer $languages) {}

    /**
     * Why the file no longer is the one the plan was made for, or null when it is.
     *
     * @param list<TrackSourceRef> $planned
     * @param list<TrackSourceRef> $current
     * @param list<TrackSpec> $edits the tracks the plan keeps
     */
    public function mismatch(array $planned, array $current, array $edits = []): ?string
    {
        if (count($planned) !== count($current)) {
            return self::OTHER_COUNT;
        }
        $byOrder = [];
        foreach ($current as $track) {
            $byOrder[$track->streamOrder] = $track;
        }
        foreach ($planned as $track) {
            $found = $byOrder[$track->streamOrder] ?? null;
            if ($found === null || (!$this->isSame($track, $found) && !$this->isEdited($track, $found, $edits))) {
                return sprintf(self::OTHER_TRACK, $track->streamOrder);
            }
        }

        return null;
    }

    private function isSame(TrackSourceRef $planned, TrackSourceRef $found): bool
    {
        if ($planned->kind !== $found->kind) {
            return false;
        }
        if ($planned->uid !== '' && $found->uid !== '') {
            return $planned->uid === $found->uid;
        }

        return trim($planned->title) === trim($found->title)
            && $this->language($planned->language) === $this->language($found->language)
            && ($planned->format === '' || $found->format === '' || strcasecmp($planned->format, $found->format) === 0)
            && ($planned->channels === null || $found->channels === null || $planned->channels === $found->channels);
    }

    /**
     * Whether a track with no UID is the one the plan made of the planned one.
     *
     * @param list<TrackSpec> $edits
     */
    private function isEdited(TrackSourceRef $planned, TrackSourceRef $found, array $edits): bool
    {
        if ($planned->uid !== '' && $found->uid !== '') {
            return false;
        }
        foreach ($edits as $edit) {
            if ($edit->sourceStreamOrder === $planned->streamOrder) {
                return $this->isSame(new TrackSourceRef(
                    $planned->streamOrder,
                    '',
                    $planned->kind,
                    $edit->languageEdit ?? $planned->language,
                    TrackTitleResolver::resolve($edit->titleEdit, $planned->title),
                    $planned->format,
                    $planned->channels,
                ), $found);
            }
        }

        return false;
    }

    private function language(string $language): string
    {
        return $this->languages->isMissing($language) ? '' : ($this->languages->normalize($language) ?? strtolower(trim($language)));
    }
}
