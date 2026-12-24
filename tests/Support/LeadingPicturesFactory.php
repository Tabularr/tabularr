<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\MediaProcessing\Joining\StretchLeadingPictures;
use App\MediaProcessing\Splitting\LeadingPictures;
use PHPUnit\Framework\TestCase;

/** Supplies what finds the pictures a cut on a keyframe breaks, for tests that are not about them. */
final class LeadingPicturesFactory extends TestCase
{
    /** One that finds none, as in a file whose keyframes show no picture before themselves. */
    public static function none(): LeadingPictures
    {
        return self::finding();
    }

    /**
     * One that finds these at each cut, in cut order, and none at a cut past them.
     *
     * @param list<array{keyframe: float|null, lost: list<float>}> $atCuts
     * @param list<float> $before The pictures before any one keyframe.
     */
    public static function finding(array $atCuts = [], array $before = []): LeadingPictures
    {
        $pictures = self::createStub(LeadingPictures::class);
        $pictures->method('atCuts')->willReturnCallback(static fn(string $path, array $cuts): Result => Result::successWithArray(
            array_map(static fn(int $cut): array => $atCuts[$cut] ?? ['keyframe' => null, 'lost' => []], array_keys(array_values($cuts))),
        ));
        $pictures->method('before')->willReturn(Result::successWithArray($before));
        $pictures->method('needEarlier')->willReturnCallback(static fn(string $path, float $keyframe, array $leading): Result => Result::successWithArray(array_map(static fn(): bool => true, $leading)));

        return $pictures;
    }

    /** One that takes no picture out of a stretch. */
    public static function takingNone(): StretchLeadingPictures
    {
        $pictures = self::createStub(StretchLeadingPictures::class);
        $pictures->method('takeOut')->willReturn(Result::successWithInt(0));

        return $pictures;
    }
}
