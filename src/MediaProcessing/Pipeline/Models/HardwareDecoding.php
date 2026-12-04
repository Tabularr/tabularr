<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Models;

/**
 * The ffmpeg hardware decoder a full decode pass uses.
 *
 * `Auto` lets ffmpeg pick an available decoder and fall back to software, so it works on
 * every machine. A named decoder is faster where it exists and fails the pass where it does
 * not.
 */
enum HardwareDecoding: string
{
    case Software = 'none';
    case Auto = 'auto';
    case Cuda = 'cuda';
    case QuickSync = 'qsv';
    case Vaapi = 'vaapi';
    case Direct3d11 = 'd3d11va';
    case VideoToolbox = 'videotoolbox';

    /**
     * The input options that select this decoder. CUDA keeps decoded frames on the GPU,
     * because a null-output pass never needs them in system memory.
     *
     * @return list<string>
     */
    public function ffmpegArgs(): array
    {
        return match ($this) {
            self::Software => [],
            self::Cuda => ['-hwaccel', 'cuda', '-hwaccel_output_format', 'cuda'],
            default => ['-hwaccel', $this->value],
        };
    }
}
