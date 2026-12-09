<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Turns the power values FFmpeg writes for a speech profile, little-endian 32-bit floats a hundred
 * times a second, into the profile's bytes and its loudest level.
 *
 * Each power becomes decibels, rounded to the half decibel. The loudest level is the one that
 * {@see SettingsRegistry::SPEECH_PROFILE_LOUDEST_PERCENTILE} percent of the values reach or stay
 * under, rather than the single loudest value, so one click or crash does not push every other
 * value down. A value over it is held at byte 255, and one 127.5 decibels or more under it is byte
 * 0. A power of zero or less, or one that is not a number, is silence, {@see FLOOR_DB}.
 *
 * It reads the values twice, once to count each level and once to write the bytes, a block at a
 * time, so a three-hour film's million values never stand in one PHP array.
 */
final class SpeechProfileEncoder
{
    /** The level of silence, which a power of zero gets instead of minus infinity. */
    public const float FLOOR_DB = -90.0;

    /** How many values one block unpacks. */
    private const int BLOCK_VALUES = 65_536;

    /**
     * The bytes and the loudest level of these power values, or a failure when there are none.
     *
     * @return Result<array{bytes: string, topDb: float}>
     */
    public static function encode(string $f32le): Result
    {
        $count = intdiv(strlen($f32le), 4);
        if ($count === 0) {
            return Result::invalidArgumentFailure('FFmpeg wrote no audio for the speech profile.');
        }

        /** @var array<int, int> $levels how many values reach each level, in half decibels */
        $levels = [];
        for ($offset = 0; $offset < $count; $offset += self::BLOCK_VALUES) {
            foreach (self::halfDecibels($f32le, $offset, min(self::BLOCK_VALUES, $count - $offset)) as $level) {
                $levels[$level] = ($levels[$level] ?? 0) + 1;
            }
        }
        ksort($levels);
        $rank = (int) ceil($count * SettingsRegistry::SPEECH_PROFILE_LOUDEST_PERCENTILE / 100);
        $top = array_key_last($levels);
        $seen = 0;
        foreach ($levels as $level => $many) {
            $seen += $many;
            if ($seen >= $rank) {
                $top = $level;
                break;
            }
        }

        $byteOf = [];
        foreach (array_keys($levels) as $level) {
            $byteOf[$level] = max(0, min(SpeechProfile::LOUDEST, $level - $top + SpeechProfile::LOUDEST));
        }
        $bytes = '';
        for ($offset = 0; $offset < $count; $offset += self::BLOCK_VALUES) {
            $block = [];
            foreach (self::halfDecibels($f32le, $offset, min(self::BLOCK_VALUES, $count - $offset)) as $level) {
                $block[] = $byteOf[$level];
            }
            $bytes .= pack('C*', ...$block);
        }

        return Result::successWithArray(['bytes' => $bytes, 'topDb' => $top / 2.0], 'Encoded ' . $count . ' speech profile values.', LogLevel::Debug);
    }

    /**
     * The level of each of `$length` values from value `$offset`, in whole half decibels.
     *
     * @return list<int>
     */
    private static function halfDecibels(string $f32le, int $offset, int $length): array
    {
        /** @var array<int, float> $values */
        $values = unpack('g' . $length, $f32le, $offset * 4) ?: [];
        $floor = (int) round(self::FLOOR_DB * 2);
        $levels = [];
        foreach ($values as $power) {
            $levels[] = $power > 0.0 && is_finite($power)
                ? max($floor, (int) round(20 * log10($power)))
                : $floor;
        }

        return $levels;
    }
}
