<?php

declare(strict_types=1);

namespace App\Connections\Servarr\FileRecords;

use App\Core\Utils\Cast;
use App\MediaManager\FileRecords\FileRecordDetails;

/**
 * Puts together the details a renamed file is to have: what its new name states, as the media manager reads
 * it, and the file's own for everything else.
 */
final readonly class FileRecordMerge
{
    /**
     * @param FileRecordDetails $own What the media manager recorded for the file before the rename.
     * @param FileRecordDetails|null $read The record that the media manager made from the new name, or null when it has made none.
     * @param ServarrNameReading $stated What the new name states.
     * @param list<array<string, mixed>> $audio The languages of the audio tracks, which the media manager takes over the one a name states.
     * @param \Closure(string, int): (array<string, mixed>|null) $qualityOf The media manager's quality of a source and a resolution.
     */
    public static function of(FileRecordDetails $own, ?FileRecordDetails $read, ServarrNameReading $stated, array $audio, \Closure $qualityOf): FileRecordDetails
    {
        $group = $read === null ? $stated->releaseGroup : $read->releaseGroup;
        $edition = $read === null ? $stated->edition : $read->edition;
        $revision = $read === null ? $stated->revision : ($read->hasRevision() ? $read->revision() : null);

        return $own->with([
            'quality'      => ['quality' => self::quality($own, $read, $stated, $qualityOf), 'revision' => $revision ?? $own->revision()],
            'languages'    => match (true) {
                $stated->languages === null => $own->languages,
                $read !== null              => $read->languages,
                $audio !== []               => $audio,
                default                     => $stated->languages,
            },
            'releaseGroup' => $group !== '' ? $group : $own->releaseGroup,
            'edition'      => $edition !== '' ? $edition : $own->edition,
        ]);
    }

    /**
     * @param \Closure(string, int): (array<string, mixed>|null) $qualityOf
     * @return array<string, mixed>
     */
    private static function quality(FileRecordDetails $own, ?FileRecordDetails $read, ServarrNameReading $stated, \Closure $qualityOf): array
    {
        $held = $own->qualityItself();
        if ($stated->quality === null) {
            return $held;
        }
        $named = $read !== null ? $read->qualityItself() : $stated->quality;
        if ($held === [] || ($stated->hasSource && ($stated->hasResolution || $read !== null))) {
            return $named;
        }
        // A name that states a source or a resolution alone leaves the other to the file's own quality.
        $source = Cast::toString(($stated->hasSource ? $stated->quality : $held)['source'] ?? '');
        $resolution = Cast::toInt(($stated->hasResolution ? $stated->quality : $held)['resolution'] ?? 0);
        if ($source === Cast::toString($held['source'] ?? '') && $resolution === Cast::toInt($held['resolution'] ?? 0)) {
            return $held;
        }

        return $qualityOf($source, $resolution) ?? $named;
    }
}
