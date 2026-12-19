<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Waveform;

/**
 * Turns the levels FFmpeg writes for a waveform into one byte each, on a scale of decibels, so a
 * quiet film draws as much shape as a loud episode: 0 is -60 dB or quieter and 255 is full scale.
 *
 * A linear byte would lose a quiet film. Measured on a three-hour film mixed for a cinema, half of
 * its hundredths read 0 on a linear byte and the loudest read 73 of 255. The bytes arrive in pieces
 * as FFmpeg writes them, so the encoder keeps what is left of a value cut between two pieces.
 */
final class WaveformEncoder
{
    /** The quietest level the scale draws, in decibels below full scale. */
    public const float FLOOR_DB = -60.0;

    private string $rest = '';

    private string $bytes = '';

    /** Encodes the whole values in `$chunk`, with what is left of the chunk before. */
    public function add(string $chunk): void
    {
        $data = $this->rest . $chunk;
        $whole = strlen($data) - strlen($data) % WaveformCommand::BYTES_PER_VALUE;
        $this->rest = substr($data, $whole);
        if ($whole === 0) {
            return;
        }
        $values = unpack('g*', substr($data, 0, $whole));
        if ($values === false) {
            return;
        }
        $out = '';
        foreach ($values as $value) {
            $out .= chr(is_float($value) ? self::byteOf($value) : 0);
        }
        $this->bytes .= $out;
    }

    /** The bytes of every whole value added so far. */
    public function bytes(): string
    {
        return $this->bytes;
    }

    /**
     * The byte of one level, from 0 at FLOOR_DB or quieter to 255 at full scale.
     *
     * @return int<0, 255>
     */
    public static function byteOf(float $level): int
    {
        $level = abs($level);
        if (!is_finite($level) || $level <= 0.0) {
            return 0;
        }
        $db = 20 * log10($level);

        $byte = (int) round(($db - self::FLOOR_DB) / -self::FLOOR_DB * 255);

        return max(0, min(255, $byte));
    }
}
