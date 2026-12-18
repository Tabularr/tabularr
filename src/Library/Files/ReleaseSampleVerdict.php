<?php

declare(strict_types=1);

namespace App\Library\Files;

/**
 * What {@see ReleaseSampleRule} decided of a video: a sample with its length, or which part of the
 * rule says it is none.
 */
final readonly class ReleaseSampleVerdict
{
    public const string SAMPLE = 'sample';

    /** The video's name does not start or end with the word sample, and it is not in a Sample folder. */
    public const string NOT_NAMED = 'not_named';

    /** A media manager or a media server lists the video as one of its files. */
    public const string LISTED = 'listed';

    /** MediaInfo has not read the video's length. */
    public const string LENGTH_UNKNOWN = 'length_unknown';

    /** The video is longer than the longest sample. */
    public const string TOO_LONG = 'too_long';

    /** @param self::SAMPLE|self::NOT_NAMED|self::LISTED|self::LENGTH_UNKNOWN|self::TOO_LONG $why */
    private function __construct(public string $why, public ?float $seconds) {}

    public static function sample(float $seconds): self
    {
        return new self(self::SAMPLE, $seconds);
    }

    public static function notNamed(): self
    {
        return new self(self::NOT_NAMED, null);
    }

    public static function listed(): self
    {
        return new self(self::LISTED, null);
    }

    public static function lengthUnknown(): self
    {
        return new self(self::LENGTH_UNKNOWN, null);
    }

    public static function tooLong(float $seconds): self
    {
        return new self(self::TOO_LONG, $seconds);
    }

    public function isSample(): bool
    {
        return $this->why === self::SAMPLE;
    }
}
