<?php

declare(strict_types=1);

namespace App\MediaProcessing\Splitting;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;

/**
 * What the row of a split or a trim on keyframes says of the frames before a cut that no copy can keep, as
 * {@see LeadingPictures} finds them, and that Exact Cuts keeps them where it can cut the file.
 */
final class LostFramesSentence
{
    private const string OF_PARTS = 'The parts %s %s, because such a frame cannot be shown without the keyframe that starts the next part.';

    private const string OF_STRETCHES = 'The trimmed file %s %s, because such a frame cannot be shown without the keyframe after it, which was cut out.';

    private const string KEPT = ' *Exact Cuts* keeps such frames.';

    private function __construct() {}

    /**
     * @param list<array{int, float}> $lost How many frames are lost before each cut, and the cut's time in seconds.
     * @param bool $isExactOff Whether the file was cut on keyframes only because Exact Cuts is off.
     */
    public static function ofParts(array $lost, bool $isExactOff, bool $isDryRun = false): ?string
    {
        return self::sentence(self::OF_PARTS, $isDryRun ? 'would leave out' : 'leave out', 'cut', $lost, $isExactOff);
    }

    /** @param list<array{int, float}> $lost As {@see ofParts()} takes it, for each mark that ends a stretch kept. */
    public static function ofStretches(array $lost, bool $isExactOff): ?string
    {
        return self::sentence(self::OF_STRETCHES, 'leaves out', 'mark', $lost, $isExactOff);
    }

    /** @param list<array{int, float}> $lost */
    private static function sentence(string $sentence, string $leaves, string $place, array $lost, bool $isExactOff): ?string
    {
        $each = array_map(
            static fn(array $cut): string => sprintf('about %s before the %s at %s', CountFormatter::withNoun($cut[0], 'frame', 'frames'), $place, DurationFormatter::cutTenths($cut[1])),
            array_values(array_filter($lost, static fn(array $cut): bool => $cut[0] > 0)),
        );

        return $each === [] ? null : sprintf($sentence, $leaves, ListWords::joined($each)) . ($isExactOff ? NameMark::fromStars(self::KEPT) : '');
    }
}
