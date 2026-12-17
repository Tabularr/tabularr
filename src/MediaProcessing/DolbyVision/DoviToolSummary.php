<?php

declare(strict_types=1);

namespace App\MediaProcessing\DolbyVision;

/**
 * What `dovi_tool info --summary` reads from an RPU file: how many frames carry Dolby Vision
 * data, and the profile, which for profile 7 says whether the enhancement layer is full (FEL) or
 * minimal (MEL).
 *
 * dovi_tool 2.3.4 prints lines such as `  Frames: 72` and `  Profile: 7 (FEL)`. A full
 * enhancement layer holds a residual picture the player adds to the base layer, which profile 8.1
 * has no place for, and a minimal one holds none, so dropping it changes nothing on screen.
 */
final readonly class DoviToolSummary
{
    public function __construct(
        public int $frames,
        public int $profile,
        public bool $fullEnhancementLayer,
    ) {}

    /** The summary in dovi_tool's output, or null when the output holds no frame count and profile. */
    public static function parse(string $output): ?self
    {
        if (preg_match('/^\s*Frames:\s*(\d+)\s*$/m', $output, $frames) !== 1
            || preg_match('/^\s*Profile:\s*(\d+)(?:\s*\((FEL|MEL)\))?\s*$/m', $output, $profile) !== 1
        ) {
            return null;
        }

        return new self((int) $frames[1], (int) $profile[1], ($profile[2] ?? '') === 'FEL');
    }
}
